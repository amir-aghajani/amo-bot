<?php

declare(strict_types=1);

namespace App\Modules\Imports\Writers;

use App\Core\Database\Sorting;
use App\Core\Exceptions\ValidationException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanCategory;
use App\Modules\Catalog\Services\PlanCategoryService;
use App\Modules\Catalog\Services\PlanRepricer;
use App\Modules\Catalog\Services\PlanService;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Imports\Enums\ProblemReason;
use App\Modules\Imports\Links;
use App\Modules\Imports\Records\ImportedPlan;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Subscriptions\Services\ServiceTerms;
use App\Support\Money;
use App\Support\Text;
use Illuminate\Database\ConnectionInterface;

/**
 * The plans stage: each plan of the other bot made through the plans' own form (PlanService), sold on every inbound of
 * the servers its panels map to, in the category of its name — the shop's of that name as it is, or one made for it —,
 * switched on only when the owner says so and it has a server to sell on, never a plan only the other bot's agents saw
 * nor one it had stopped selling.
 * A category an import made is switched on once a plan of it comes in switched on — while the other bot asked for a
 * category first (ImportedPlan::$categoryShown); else it stays off, its plans listed with the rest. A plan sells the
 * extras at the shop's prices, as one the owner makes. A plan none of whose panels came over is made all the same,
 * without a server, its own fields held to the form's bounds; the report names it. One with a traffic limit is left off
 * the servers whose panel holds none (Capabilities::$quota), each named in the report. The plan, its category and their
 * links are written together, the category only once the plan's form took it.
 */
final class PlanWriter
{
    private const KIND = 'plans';
    private const CATEGORIES = 'categories';

    public function __construct(
        private readonly PlanService $plans,
        private readonly PlanCategoryService $categories,
        private readonly Links $links,
        private readonly ConnectionInterface $db,
        private readonly ProviderRegistry $providers,
    ) {}

    public function write(Run $run, ImportedPlan $plan): void
    {
        if ($run->broughtBefore(Links::PLAN, self::KIND, $plan->key, Plan::class)) {
            return;
        }

        $name = Text::fit(trim($plan->name) !== '' ? trim($plan->name) : $plan->key, PlanService::NAME_MAX);
        if (!$plan->readable) {
            $run->skipped(self::KIND, $plan->key, ProblemReason::Unreadable, $name);

            return;
        }
        $traffic = is_numeric($plan->trafficGb) ? round(max(0.0, min((float) PlanService::MAX_GB, (float) $plan->trafficGb)), 2) : 0.0;
        $mapped = $run->servers($plan->panelKeys);
        // The plans' form would refuse the whole plan for one of them.
        $unheld = $traffic > 0 ? array_filter($mapped, fn(Server $server): bool => !$this->providers->holdsQuota($server)) : [];
        $servers = array_values(array_map(static fn(Server $server): array => ['server_id' => $server->id, 'all_inbounds' => true], array_diff_key($mapped, $unheld)));
        $price = self::price($plan->price);
        $agentPrice = $plan->agentPrice === null ? null : self::price($plan->agentPrice);
        $note = trim((string) $plan->note);
        $active = $run->choices->on('plans_on') && !$plan->agentsOnly && $plan->selling && $servers !== [];
        // Each held to the plan form's bounds.
        $values = [
            'name' => $name,
            'price' => $price,
            // An agent price is one below the price, or none.
            'agent_price' => $agentPrice !== null && Money::compare($agentPrice, $price) < 0 ? $agentPrice : null,
            'duration_days' => max(0, min(PlanService::MAX_DAYS, $plan->durationDays)),
            'traffic_gb' => $traffic,
            'ip_limit' => max(0, min(PlanService::MAX_DEVICES, $plan->ipLimit)),
            'checkout_note' => $note === '' ? null : Text::fit($note, PlanService::CHECKOUT_NOTE_MAX),
            'is_active' => $active,
        ];
        $category = $plan->category === null || trim($plan->category) === '' ? null : trim($plan->category);

        try {
            $category = $this->db->transaction(function () use ($run, $plan, $servers, $values, $category, $active): array {
                $made = $servers === [] ? self::withoutServers($values) : $this->plans->create(['servers' => $servers] + array_map(static fn(mixed $value): mixed => is_float($value) ? (string) $value : $value ?? '', $values));
                $filed = $category === null ? ['id' => null, 'outcome' => null, 'refusal' => null] : $this->category($run, $category, $active && $plan->categoryShown);
                if ($filed['id'] !== null) {
                    $made->forceFill(['category_id' => $filed['id']])->save();
                }
                $this->links->add($run->import, Links::PLAN, $plan->key, $made->id);

                return $filed;
            });
        } catch (ValidationException $e) {
            $run->skipped(self::KIND, $plan->key, ProblemReason::Refused, $name . ': ' . Run::words($e));

            return;
        }
        $run->created(self::KIND);
        match ($category['outcome']) {
            'created' => $run->created(self::CATEGORIES),
            'linked' => $run->linked(self::CATEGORIES),
            default => null,
        };
        if ($category['refusal'] !== null) {
            $run->problem(self::CATEGORIES, (string) $plan->category, ProblemReason::Refused, $category['refusal']);
        }
        foreach ($unheld as $server) {
            $run->problem(self::KIND, $plan->key, ProblemReason::Refused, sprintf('%s — «%s»: %s', $name, $server->name, ServerSelector::NO_QUOTA));
        }
        if ($mapped === []) {
            $run->problem(self::KIND, $plan->key, ProblemReason::PlanWithoutServer, $name);
        }
        if ($plan->agentsOnly) {
            $run->problem(self::KIND, $plan->key, ProblemReason::AgentsOnlyPlan, $name);
        }
    }

    /**
     * The plan's category by its name, inside the plan's transaction: the one an import made or found before (linked
     * already; one it made switched on now when its plan comes in switched on), the shop's of that name as the owner
     * keeps it (linked), or a new one, switched on with its plan. A name the category form refuses files the plan under
     * none.
     *
     * @return array{id: int|null, outcome: 'created'|'linked'|null, refusal: string|null}
     */
    private function category(Run $run, string $name, bool $active): array
    {
        $linked = $this->links->alive($run->import, Links::CATEGORY, $name, PlanCategory::class);
        if ($linked !== null) {
            if ($active && $this->links->alive($run->import, Links::MADE_CATEGORY, $name, PlanCategory::class) !== null) {
                PlanCategory::query()->whereKey($linked)->where('is_active', false)->update(['is_active' => true]);
            }

            return ['id' => $linked, 'outcome' => null, 'refusal' => null];
        }

        // What a category made before and deleted since was is forgotten with it.
        $this->links->drop($run->import, Links::MADE_CATEGORY, $name);
        // Compared exactly: a collation may take names apart by an emoji or a letter's case alone for one.
        $fit = Text::fit($name, PlanCategoryService::NAME_MAX);
        $existing = PlanCategory::query()->where('name', $fit)->get()->first(static fn(PlanCategory $category): bool => $category->name === $fit);
        if ($existing !== null) {
            $this->links->add($run->import, Links::CATEGORY, $name, $existing->id);

            return ['id' => $existing->id, 'outcome' => 'linked', 'refusal' => null];
        }
        try {
            $made = $this->db->transaction(fn(): PlanCategory => $this->categories->create(['name' => $fit, 'is_active' => $active]));
        } catch (ValidationException $e) {
            return ['id' => null, 'outcome' => null, 'refusal' => Run::words($e)];
        }
        $this->links->add($run->import, Links::CATEGORY, $name, $made->id);
        $this->links->add($run->import, Links::MADE_CATEGORY, $name, $made->id);

        return ['id' => $made->id, 'outcome' => 'created', 'refusal' => null];
    }

    /**
     * A plan with no server to sell on, which the plans' form does not take: written as the form would have written it
     * (its values held to the form's bounds above), last in the owner's order.
     *
     * @param array<string, mixed> $values
     */
    private static function withoutServers(array $values): Plan
    {
        $days = $values['duration_days'];
        unset($values['duration_days']);

        return Plan::query()->create($values + [
            'duration_hours' => (is_int($days) ? $days : 0) * ServiceTerms::HOURS_A_DAY,
            'sort' => Sorting::next(Plan::class),
        ]);
    }

    /** A price in whole Toman, from 0 to the most a price column keeps. */
    private static function price(string $amount): string
    {
        $whole = Run::whole($amount);

        return Money::compare($whole, PlanRepricer::PRICE_MAX) > 0 ? PlanRepricer::PRICE_MAX : $whole;
    }
}
