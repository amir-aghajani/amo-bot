<?php

declare(strict_types=1);

namespace App\Modules\Store\Services;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanCategory;
use App\Modules\Catalog\Models\PlanServer;
use App\Modules\Catalog\Services\ExactPrices;
use App\Modules\Catalog\Services\PlanCategoryService;
use App\Modules\Discounts\DTO\AutomaticDiscounts;
use App\Modules\Orders\DTO\Buyer;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Orders\Services\Pricing;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Models\ServerInbound;
use App\Modules\Providers\Services\ServerReadiness;
use App\Modules\Rewards\Services\GiftPromises;
use App\Modules\Store\Presenters\PlanPresenter;
use App\Modules\Store\Presenters\ServerPresenter;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * What the website sells: exactly what the bot's «خرید اشتراک» offers now (PlanCategoryService::catalogue(), in a few
 * queries however many plans and servers), each plan with the servers it may be picked on and the prices the reader pays
 * (Pricing: a first-purchase or agent price when theirs, less their largest automatic discount) — and what that comes
 * to where the plan's price is written exactly in other currencies (ExactPrices), and the gifts that come with it on each
 * of those servers («هدیه همراه خرید», GiftPromises); and how those servers stand.
 */
final class StoreCatalog
{
    public function __construct(
        private readonly PlanCategoryService $categories,
        private readonly Pricing $pricing,
        private readonly ServerReadiness $readiness,
        private readonly ExactPrices $exact,
        private readonly GiftPromises $gifts,
    ) {}

    /**
     * Every active category in order (an empty one too, as the bot offers it), then the plans of none or of a switched-off
     * one as a last group without a category. A plan is listed only while it can be delivered now. Priced for `$customer`
     * (null: a guest), who is looked up once for the whole catalogue — as are the gifts that come with its plans.
     *
     * @return list<array{category: array{id: int, name: string}|null, plans: list<array<string, mixed>>}>
     */
    public function groups(?User $customer): array
    {
        ['groups' => $groups, 'choices' => $choices] = $this->categories->catalogue();

        return $this->offered($customer, $groups, $choices);
    }

    /**
     * One plan of the catalogue, as groups() offers it to `$customer` (null: a guest).
     *
     * @return array<string, mixed>
     * @throws ModelNotFoundException 404 for a plan not on sale now, or none at all
     */
    public function plan(int $id, ?User $customer): array
    {
        ['groups' => $groups, 'choices' => $choices] = $this->categories->catalogue();
        foreach ($groups as $group) {
            $plan = $group['plans']->first(static fn(Plan $plan): bool => $plan->id === $id);
            if ($plan !== null) {
                return $this->offered($customer, [['category' => $group['category'], 'plans' => new Collection([$plan])]], $choices)[0]['plans'][0];
            }
        }

        throw (new ModelNotFoundException())->setModel(Plan::class, [$id]);
    }

    /**
     * Groups of plans as the reader is offered them: each at what they pay for it today, with the gifts it brings them on
     * each of its servers (GiftPromises::browse()) — the reader, their discounts and the shop's gifts read once for all.
     *
     * @param list<array{category: PlanCategory|null, plans: Collection<int, Plan>}> $groups
     * @param array<int, list<array{server: Server, inbounds: Collection<int, ServerInbound>}>> $choices By plan id
     * @return list<array{category: array{id: int, name: string}|null, plans: list<array<string, mixed>>}>
     */
    private function offered(?User $customer, array $groups, array $choices): array
    {
        $plans = [];
        foreach ($groups as $group) {
            array_push($plans, ...$group['plans']->all());
        }
        $buyer = $this->pricing->buyer($customer, ...$plans);
        $automatic = $this->pricing->automatic($customer);
        $offers = [];
        foreach ($plans as $plan) {
            $offers[$plan->id] = $this->offer($buyer, $automatic, $plan);
        }
        $promises = $this->gifts->browse($customer, $plans, $offers, $choices);

        return array_map(static fn(array $group): array => [
            'category' => PlanPresenter::category($group['category']),
            'plans' => array_values($group['plans']->map(static fn(Plan $plan): array => PlanPresenter::present($plan, $group['category'], $choices[$plan->id], $buyer, $offers[$plan->id], $promises[$plan->id]))->all()),
        ], $groups);
    }

    /**
     * What the reader pays for the plan today (Pricing::offer(), the reader read once for the list), with its price as
     * written exactly in other currencies for that tier (ExactPrices::plan()): what the quote's `priced` comes to.
     */
    private function offer(Buyer $buyer, AutomaticDiscounts $automatic, Plan $plan): Quote
    {
        $offer = Pricing::offer($buyer, $automatic, $plan);

        return $offer->withExact($this->exact->plan($plan, $offer->pricing));
    }

    /**
     * The servers of the plans switched on (Plan::active(): those only renewed too — their customers use them) — but
     * those the owner keeps from an agent's shop —, in the servers' order: whether each takes a new customer now
     * (ServerReadiness) and when the shop last reached its panel. Their room is counted in the same query.
     *
     * @return list<array{id: int, name: string, available: bool, checked_at: string|null}>
     */
    public function status(): array
    {
        $plans = PlanServer::query()->select('server_id')->whereIn('plan_id', Plan::active()->reorder()->select('id'));
        // A server the owner keeps from an agent's shop sells none of its plans.
        $servers = Server::shown()->whereIn('id', $plans)->withCount(Server::activeServicesCount())->oldest('sort')->oldest('id')->get();

        return array_values($servers->map(fn(Server $server): array => ServerPresenter::status($server, $this->readiness->saleProblem($server) === null))->all());
    }
}
