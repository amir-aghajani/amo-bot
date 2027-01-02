<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use App\Core\Database\Ledger;
use App\Core\Database\OpenedRow;
use App\Core\Database\Refused;
use App\Core\Database\Sorting;
use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Contracts\GivesPlans;
use App\Modules\Catalog\DTO\Package;
use App\Modules\Catalog\Enums\PlanBadge;
use App\Modules\Catalog\Enums\PlanBilling;
use App\Modules\Catalog\Exceptions\PlanInUseException;
use App\Modules\Catalog\Forms\CurrencyChoice;
use App\Modules\Catalog\Forms\ListCurrency;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanCategory;
use App\Modules\Catalog\Models\PlanServer;
use App\Modules\Catalog\Support\Amounts;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Models\ServerInbound;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Services\ServerService;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ExtrasSettings;
use App\Modules\Subscriptions\Services\ServiceTerms;
use App\Modules\Telegram\Keyboard\KeyboardLayout;
use App\Modules\Telegram\Texts\PremiumText;
use App\Support\Input;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Text;
use App\Support\Traffic;
use App\Support\Validation;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Plans as the panels keep them: validation, create/update/duplicate, ordering, deletion (refused once orders or
 * services point at it, or a gift gives it), presentation, and changing several plans' prices at once (previewPrices(),
 * changePrices()).
 *
 * A plan is sold on one or more servers (PlanServer): the whole server or chosen inbounds — on a server that sells fixed
 * packages, exactly one of its packages, whose traffic, term and devices are the plan's (ServerSelector::matches()). The
 * admin may attach any server; what customers are not offered now says why (`unsellable_reason`, ServerSelector).
 * Beside its price a plan may have a first-purchase and an agent price (Orders\Services\Pricing decides who pays which),
 * its own extras prices, a checkout note, its button's look in the bot, the premium emoji the bot draws for its name's
 * leading emoji (PremiumText) and the badge its card wears in the mini app and on the website.
 *
 * In an agent's shop the owner may keep a plan from sale (`hidden_by_owner`) and servers from the shop: only the owner's
 * agents screen sets them (AgentRestrictions) — nothing here does, and a copy of a plan stays kept —,
 * and the form neither offers nor takes a server kept from the shop that the plan was not on already.
 *
 * A plan's prices may be written in another currency than Toman («ارز قیمت», `price_currency`; prices()): its price and
 * special prices as typed in it (`base_prices`), and its Toman — what every reader charges — what they come to at the
 * currency's pricing rate, rounded up to the owner's step, worked out at each save and kept so by PlanRepricer as the rate
 * moves; its own extras prices are in it too. Beside them, fixed prices in other currencies (`fixed_prices`), charged as
 * they are by a payment method in that currency (ExactPrices).
 *
 * A plan is by the term or by usage («پرداخت به ازای مصرف», `billing`: PlanBilling), picked when it is made and fixed
 * once an order or a service points at it; one given as a prize or a gift (GivesPlans) stays by the term, as no usage plan
 * is given. A usage plan's price is a one-time creation fee and its price per GB
 * (`gb_price`, in its currency as its prices, worked out to whole Toman) is what the wallet pays for each GB its service
 * uses: it has no term, no traffic (in an agent's shop too: the agent's traffic is drawn as it is used), no renewal and
 * no extras of its own, and is sold only on servers that switch a client off and on (Capabilities::$switches) and sell
 * no packages.
 */
final class PlanService
{
    public const NAME_MAX = 128;
    private const DESCRIPTION_MAX = 2000;
    public const CHECKOUT_NOTE_MAX = 500;

    /**
     * The prices a change of several plans' prices may move: the plan's own, the ones a customer may pay instead, and a
     * usage plan's price per GB.
     */
    private const PRICES = ['price', 'first_purchase_price', 'agent_price', 'gb_price'];
    /** The steps a changed price is rounded to (1: whole Toman). */
    private const ROUNDINGS = [1, 100, 1000, 10000];
    private const PERCENT_MAX = 1000;
    /** A change's `previewed` prices that cannot be read. */
    private const PREVIEWED_REFUSED = 'پیش‌نمایش همراه درخواست خوانده نشد؛ دوباره پیش‌نمایش بگیرید.';

    /** What a refusal calls each of PRICES. */
    private const PRICE_WORDS = ['price' => 'قیمت', 'first_purchase_price' => 'قیمت خرید اول', 'agent_price' => 'قیمت نماینده', 'gb_price' => 'قیمت هر گیگابایت'];
    public const MAX_DAYS = 3650;
    private const MAX_HOURS = self::MAX_DAYS * ServiceTerms::HOURS_A_DAY;
    public const MAX_GB = 100000;
    public const MAX_DEVICES = 1000;

    /** What a copy's name ends with (duplicate()). */
    private const COPY = ' (کپی)';

    /** A `billing` that is none of PlanBilling's, in the words the form offers. */
    private const BILLING_REFUSED = 'نوع پلن را از میان «زمانی» و «پرداخت به ازای مصرف» انتخاب کنید.';

    /** A change of `billing` once an order or a service points at the plan. */
    public const BILLING_FIXED = 'نوع این پلن دیگر عوض نمی‌شود: سفارش یا سرویسی با آن ثبت شده است. برای نوع دیگر، پلن تازه‌ای بسازید.';

    /** A plan by the term turned to usage while a prize or a gift gives it: where it is given (GivesPlans). */
    public const BILLING_GIVEN = 'نوع این پلن عوض نمی‌شود، چون هدیه داده می‌شود: %s. پلن «پرداخت به ازای مصرف» هدیه یا جایزه نمی‌شود؛ اول آنجا پلن دیگری بگذارید یا آن را حذف کنید، یا برای این نوع، پلن تازه‌ای بسازید.';

    /** A delete of a plan a gift gives and keeps: where it is given (GivesPlans). */
    public const DELETE_GIVEN = 'این پلن هدیه داده می‌شود و حذف نمی‌شود: %s. اگر نمی‌خواهید فروخته شود، آن را غیرفعال کنید؛ هدیه همچنان داده می‌شود.';

    /** What a usage plan has none of: a term, traffic, renewals, its own extras. */
    public const USAGE_NO_TERM = 'پلن «پرداخت به ازای مصرف» مدت ندارد: تا کیف پول مشتری موجودی دارد کار می‌کند. مدت را 0 بگذارید.';
    public const USAGE_NO_TRAFFIC = 'پلن «پرداخت به ازای مصرف» حجم ندارد: هر گیگابایتی که سرویس مصرف کند با «قیمت هر گیگابایت» از کیف پول برداشته می‌شود. حجم را 0 بگذارید.';
    public const USAGE_NO_RENEWAL = 'پلن «پرداخت به ازای مصرف» تمدید ندارد؛ «در تمدید» را خاموش بگذارید.';
    public const USAGE_NO_EXTRAS = 'پلن «پرداخت به ازای مصرف» حجم، زمان و کاربر اضافه نمی‌فروشد؛ قیمت‌های اضافه را به فروشگاه بسپارید.';

    /** A server a usage plan cannot be sold on: one that sells packages (and one that does not switch: ServerSelector's). */
    public const USAGE_NO_PACKAGES = 'سرور پکیجی پلن «پرداخت به ازای مصرف» نمی‌فروشد.';

    /** A badge that is none of PlanBadge's, in the labels the form offers. */
    private const BADGE_REFUSED = 'برچسب را از میان «پرفروش‌ترین»، «پیشنهاد ما» و «VIP» انتخاب کنید، یا بدون برچسب بگذارید.';

    /** A plan sold neither in the purchase lists nor in renewals (soldIn()). */
    public const SOLD_NOWHERE = 'پلن باید دست‌کم در خرید یا در تمدید باشد؛ برای کنار گذاشتن پلن، «فعال» را خاموش کنید.';

    /** A save of a plan priced in another currency that names no currency: a form made before currencies (its name). */
    public const OUT_OF_DATE = 'قیمت این پلن به %s نوشته شده است ولی این فرم ارز قیمت را نفرستاد؛ فرم قدیمی است: صفحه را دوباره باز کنید و قیمت‌ها را به همان ارز بنویسید.';

    /**
     * A price sent as the Toman a plan lists while its prices as written cannot be read (its words, the currency's name):
     * a form fallen back to the Toman.
     */
    public const TOMAN_SENT_BACK = 'قیمت‌های نوشته‌شده این پلن خوانده نشد و %s همان قیمت تومانی آن است؛ آن را به %s بنویسید.';

    /** A change of several plans' prices by a number of Toman, of a plan priced in another currency: its currency's name. */
    public const FIXED_ON_FOREIGN = 'قیمت این پلن به %s نوشته شده است و تغییر با مبلغ ثابت تومان روی آن انجام نمی‌شود؛ تغییر درصدی بزنید یا آن را از انتخاب بردارید.';

    /** A changed price that only its rounding brings to nothing: what it is called (PRICE_WORDS). */
    private const ROUNDED_AWAY = '%s با این گرد کردن صفر (رایگان) می‌شود؛ «گرد کردن به» را کوچک‌تر کنید یا این پلن را از انتخاب بردارید.';

    /** The same of a price in another currency, to the nearest of its decimals: what it is called, the currency's name. */
    private const ROUNDED_AWAY_FOREIGN = '%s با این تغییر به کمترین رقم %s هم نمی‌رسد و صفر (رایگان) می‌شود؛ تغییر را کمتر کنید یا این پلن را از انتخاب بردارید.';

    /** What the plans list and the form read along with a plan. */
    private const RELATIONS = ['category', 'servers.inbounds'];

    /** @param list<GivesPlans> $givers */
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly ServerSelector $selector,
        private readonly ConnectionInterface $db,
        private readonly SellingCurrencies $currencies,
        private readonly array $givers,
    ) {}

    /**
     * @param array<string, mixed> $input
     * @throws ValidationException
     */
    public function create(array $input): Plan
    {
        [$attributes, $entries] = $this->validate($input, null);

        return $this->db->transaction(function () use ($attributes, $entries): Plan {
            $plan = Plan::query()->create($attributes + ['sort' => Sorting::next(Plan::class)]);
            $this->storeServers($plan, $entries);

            return $plan;
        });
    }

    /**
     * Saved on the plan as its form was opened (OpenedRow), and over the row as it is now: a repricing since `$plan` was read
     * (PlanRepricer) — no save of it — would leave the columns this one finds unchanged at the new rate beside those it
     * writes at its own. Touched whatever changed: its servers alone are a save of it too.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException
     */
    public function update(Plan $plan, array $input): Plan
    {
        return OpenedRow::save($plan, $input, function () use ($plan, $input): Plan {
            [$attributes, $entries] = $this->validate($input, $plan);
            $plan->fill($attributes)->touch();
            $this->storeServers($plan, $entries);

            return $plan;
        });
    }

    public function setActive(Plan $plan, bool $active): Plan
    {
        $plan->forceFill(['is_active' => $active])->save();

        return $plan;
    }

    /** A copy to edit into a variant: same numbers and servers, switched off, placed right after the original. */
    public function duplicate(Plan $plan): Plan
    {
        return $this->db->transaction(function () use ($plan): Plan {
            if ($plan->hidden_by_owner) {
                AgentRestrictions::copied($plan->shop());
            }
            // Their places alone: no save of them (OpenedRow).
            Plan::query()->where('sort', '>', $plan->sort)->toBase()->increment('sort');

            $copy = $plan->replicate();
            $copy->name = mb_substr($plan->name, 0, self::NAME_MAX - mb_strlen(self::COPY)) . self::COPY;
            $copy->is_active = false;
            $copy->sort = $plan->sort + 1;
            $copy->save();

            foreach ($plan->servers()->with('inbounds')->get() as $entry) {
                $copied = $copy->servers()->create(['server_id' => $entry->server_id, 'all_inbounds' => $entry->all_inbounds, 'sort' => $entry->sort]);
                $copied->inbounds()->attach($entry->inbounds->pluck('id')->all());
            }

            return $copy;
        });
    }

    /**
     * Deleted while no order or service points at it — asked by the statement that deletes it, so one made since the
     * screen read its counts (an order opened that moment) keeps it, rather than losing its plan to the foreign key —,
     * and no gift that keeps its plan gives it (GivesPlans::keepsPlan()): asked under the plan's lock, which a gift being
     * saved with it waits for or is waited for. Tried again on a deadlock (Ledger::ATTEMPTS): an order being made on it
     * holds its own row and waits for the plan's.
     *
     * @throws PlanInUseException once an order or a service points at it (its `counts`, which the screen reads to offer
     *                            no delete), or a gift gives it (DELETE_GIVEN): it is switched off instead
     */
    public function delete(Plan $plan): void
    {
        try {
            $this->db->transaction(fn() => $this->deleteUnused($plan), Ledger::ATTEMPTS);
        } catch (\PDOException $e) {
            // An order made at this moment crosses it at each of its steps — made, paid, delivered —, and has it by now.
            if (Refused::crossed($e)) {
                self::refuseUsed($plan);
            }

            throw $e;
        }
    }

    /** delete()'s transaction. */
    private function deleteUnused(Plan $plan): void
    {
        Plan::query()->whereKey($plan->id)->lockForUpdate()->value('id');
        $given = $this->givenAs($plan, array_filter($this->givers, static fn(GivesPlans $giver): bool => $giver->keepsPlan()));
        if ($given === []) {
            $deleted = $plan->newModelQuery()->whereKey($plan->id)
                ->whereNotExists(static fn(QueryBuilder $orders) => $orders->from('orders')->whereColumn('orders.plan_id', 'plans.id'))
                ->whereNotExists(static fn(QueryBuilder $services) => $services->from('subscriptions')->whereColumn('subscriptions.plan_id', 'plans.id'))
                ->delete();
            if ($deleted === 1) {
                return;
            }
        }

        self::refuseUsed($plan);
        if ($given !== []) {
            throw new PlanInUseException(sprintf(self::DELETE_GIVEN, implode('، ', $given)));
        }
        // Deleted meanwhile (another tab).
    }

    /** @throws PlanInUseException while an order or a service points at the plan */
    private static function refuseUsed(Plan $plan): void
    {
        ['orders' => $orders, 'subscriptions' => $subscriptions] = self::counts([$plan->id])[$plan->id];
        if ($orders > 0 || $subscriptions > 0) {
            throw new PlanInUseException(sprintf(
                'این پلن %s سفارش و %s سرویس دارد و حذف نمی‌شود تا سابقه آن‌ها بماند؛ به جای حذف، آن را غیرفعال کنید.',
                Persian::number($orders),
                Persian::number($subscriptions),
            ));
        }
    }

    /**
     * Where `$givers` give the plan, in the owner's words (GivesPlans::givenAs()).
     *
     * @param array<GivesPlans> $givers
     * @return list<string>
     */
    private function givenAs(Plan $plan, array $givers): array
    {
        return array_merge(...array_map(static fn(GivesPlans $giver): array => $giver->givenAs($plan), array_values($givers)));
    }

    /**
     * The order the admin arranged; ids not listed keep their relative order after the listed ones.
     *
     * @param list<int> $ids
     */
    public function reorder(array $ids): void
    {
        Sorting::reorder(Plan::class, $ids);
    }

    /**
     * Every plan in display order with its figures.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->presentAll($this->withRelations(Plan::query())->oldest('sort')->oldest('id')->get());
    }

    /**
     * One plan as the screen shows it.
     *
     * @return array<string, mixed>
     */
    public function present(Plan $plan): array
    {
        if (!$plan->relationLoaded('servers')) {
            $plan = $this->withRelations(Plan::query())->findOrFail($plan->id);
        }

        return $this->presentAll(new Collection([$plan]))[0];
    }

    /**
     * Plans as the screen shows them, their figures and why each is not offered read in one go for them all.
     *
     * @param Collection<int, Plan> $plans Read with their relations (withRelations())
     * @return list<array<string, mixed>>
     */
    private function presentAll(Collection $plans): array
    {
        $counts = self::counts($plans->modelKeys());
        $reasons = $this->selector->judge($plans);

        return $plans->map(fn(Plan $plan): array => $this->row($plan, $counts[$plan->id], $reasons[$plan->id]))->values()->all();
    }

    /**
     * @param array{active_subscriptions: int, sales: int, orders: int, subscriptions: int} $counts
     * @return array<string, mixed>
     */
    private function row(Plan $plan, array $counts, ?string $unsellable): array
    {
        return [
            'id' => $plan->id,
            'category' => $plan->category === null ? null : ['id' => $plan->category->id, 'name' => $plan->category->name, 'is_active' => $plan->category->is_active],
            'name' => $plan->name,
            'emoji_id' => $plan->emoji_id,
            'description' => $plan->description,
            'checkout_note' => $plan->checkout_note,
            'price' => $plan->price,
            'duration_days' => ServiceTerms::daysOf($plan->duration_hours),
            'duration_hours' => $plan->duration_hours,
            'traffic_gb' => $plan->traffic_gb,
            'ip_limit' => $plan->ip_limit,
            'first_purchase_price' => $plan->first_purchase_price,
            'agent_price' => $plan->agent_price,
            'price_currency' => $plan->currency()->value,
            'base_prices' => $plan->basePrices(),
            'fixed_prices' => (object) $plan->fixedPrices(),
            'priced_rate' => $plan->foreignPriced() ? $plan->priced_rate : null,
            'billing' => $plan->billing->value,
            'gb_price' => $plan->gbPrice(),
            'extras' => self::presentExtras($plan),
            'button_style' => $plan->button_style,
            'button_row' => $plan->button_row,
            'badge' => $plan->badge?->value,
            'servers' => $plan->servers->map(fn(PlanServer $entry): array => $this->presentEntry($entry, $plan))->values()->all(),
            'unsellable_reason' => $unsellable,
            'is_active' => $plan->is_active,
            'for_purchase' => $plan->for_purchase,
            'for_renewal' => $plan->for_renewal,
            'hidden_by_owner' => (bool) $plan->hidden_by_owner,
            'sort' => $plan->sort,
            'counts' => $counts,
            'created_at' => $plan->created_at?->toIso8601String(),
            'updated_at' => $plan->updated_at?->toIso8601String(),
        ];
    }

    /**
     * The plan's own prices of the extras, as its form shows them (in its currency); null — it sells them at the shop's.
     *
     * @return array<string, mixed>|null
     */
    private static function presentExtras(Plan $plan): ?array
    {
        $own = $plan->extras;

        return $own === null ? null : ExtrasSettings::planForm($plan->currency())->present(static fn(Field $field): mixed => $own[$field->key] ?? null);
    }

    /**
     * What the form needs: every server with its inbounds and whether it can sell now — but the servers the owner keeps
     * from this shop —, and the categories to file the plan under. A server whose panel has no inbounds is `sold_whole`;
     * one that sells fixed packages is `sells_packages`, its inbounds those packages (each with its `package`); one whose
     * panel switches a client off and on `switches` (a usage plan is sold only there, on no package server); one whose
     * panel holds no client to a traffic limit is `no_quota` (said only then: a plan with a limit is not sold there); one
     * whose panel holds a service to its devices `limits_devices`; one whose connector this install lacks
     * `connector_missing`.
     *
     * @return array<string, mixed>
     */
    public function options(): array
    {
        $servers = Server::shown()->withCount(Server::activeServicesCount())->with(['inbounds' => static fn($q) => $q->oldest('id')])->oldest('sort')->oldest('id')->get();

        return [
            'categories' => PlanCategory::query()->oldest('sort')->oldest('id')->get()->map(static fn(PlanCategory $c): array => ['id' => $c->id, 'name' => $c->name, 'is_active' => $c->is_active])->values()->all(),
            'servers' => $servers->map(fn(Server $server): array => self::presentServer($server) + [
                'driver_label' => $this->providers->has($server->driver) ? $this->providers->label($server->driver) : $server->driver,
                'connector_missing' => !$this->providers->has($server->driver),
                'sold_whole' => $this->soldWhole($server),
                'sells_packages' => $this->sellsPackages($server),
                'limits_devices' => $this->providers->capabilities($server)->ipLimit,
                // What a usage plan's save asks of it (validateServers()): a connector this install lacks says nothing.
                'switches' => $this->providers->capabilities($server)->switches,
                'inbounds' => $server->inbounds->map(self::presentInbound(...))->values()->all(),
                'unsellable_reason' => $this->selector->problem($server),
                'move_refusal' => $this->selector->moveProblem($server),
            ] + ($this->providers->holdsQuota($server) ? [] : ['no_quota' => true]))->values()->all(),
        ];
    }

    /**
     * Replace the plan's server entries with the validated set. The old ones are deleted by their ids: a delete that finds
     * none (a new plan's) would lock the gap another plan's new entries go into.
     *
     * @param list<array{server_id: int, all_inbounds: bool, inbound_ids: list<int>}> $entries
     */
    private function storeServers(Plan $plan, array $entries): void
    {
        $old = $plan->servers()->pluck('id')->all();
        if ($old !== []) {
            PlanServer::query()->whereKey($old)->delete();
        }

        foreach ($entries as $position => $entry) {
            $row = $plan->servers()->create(['server_id' => $entry['server_id'], 'all_inbounds' => $entry['all_inbounds'], 'sort' => $position + 1]);
            if (!$entry['all_inbounds']) {
                $row->inbounds()->attach($entry['inbound_ids']);
            }
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array{0: array<string, mixed>, 1: list<array{server_id: int, all_inbounds: bool, inbound_ids: list<int>}>} The plan's columns and its server entries
     * @throws ValidationException
     */
    private function validate(array $input, ?Plan $existing): array
    {
        $errors = [];

        $name = Input::text($input, 'name');
        if (Text::blank($name)) {
            $errors['name'][] = 'نام پلن را وارد کنید.';
        } elseif (mb_strlen($name) > self::NAME_MAX) {
            $errors['name'][] = Validation::tooLong('نام پلن', self::NAME_MAX);
        }
        $emoji = PremiumText::nameEmoji($input, $name, $existing?->emoji_id, $errors);

        $description = Input::text($input, 'description');
        if (mb_strlen($description) > self::DESCRIPTION_MAX) {
            $errors['description'][] = Validation::tooLong('توضیحات', self::DESCRIPTION_MAX);
        }

        $usage = $this->billing($input, $existing, $errors) === PlanBilling::Usage;
        [$currency, $price] = self::price($input, $existing, $usage, $errors);

        $duration = $usage ? self::noTerm($input, $errors) : self::term($input, $errors);

        // An agent's bot sells from their prepaid traffic: a plan of unlimited traffic is nothing it could pay for, so
        // there 0 is no "unlimited" either — but a usage plan, which has no traffic: its service draws what it uses.
        $agentShop = !CurrentBot::isMain();
        $traffic = $usage ? self::noTraffic($input, $errors) : Input::decimal($input, 'traffic_gb');
        if ($traffic === null || (float) $traffic > self::MAX_GB) {
            $errors['traffic_gb'][] = $agentShop
                ? sprintf('حجم پلن را به گیگابایت وارد کنید؛ بیشتر از 0 و حداکثر %d.', self::MAX_GB)
                : sprintf('حجم را به گیگابایت وارد کنید؛ 0 یعنی نامحدود، حداکثر %d.', self::MAX_GB);
        } elseif ($agentShop && !$usage && (float) $traffic <= 0) {
            $errors['traffic_gb'][] = 'در فروشگاه نمایندگی حجم پلن باید مشخص باشد؛ پلن حجم نامحدود فروخته نمی‌شود.';
        }

        $devices = Input::integer($input, 'ip_limit');
        if ($devices === null || $devices > self::MAX_DEVICES) {
            $errors['ip_limit'][] = sprintf('تعداد کاربر باید عددی بین 0 (نامحدود) تا %d باشد.', self::MAX_DEVICES);
        }

        // Blank, null or 0 = no category.
        $categoryId = Input::text($input, 'category_id') === '' ? 0 : Input::integer($input, 'category_id');
        if ($categoryId === null || ($categoryId > 0 && !PlanCategory::query()->whereKey($categoryId)->exists())) {
            $errors['category_id'][] = 'دسته انتخاب‌شده وجود ندارد.';
        }

        // What a package the plan is paired with must equal: only once its own numbers are good.
        $terms = $duration === null || isset($errors['traffic_gb']) || isset($errors['ip_limit']) ? null : new Package($duration, Traffic::bytesOfGb(round((float) $traffic, 2)), (int) $devices);
        $entries = $this->validateServers($input['servers'] ?? [], $existing, $terms, $usage, $errors);
        // Left out, a plan keeps its own prices — a form made before them sends none —; a new one sells at the shop's. Its
        // own, in its currency: left out as its currency changes, they would be read in the new one. A usage plan sells
        // none.
        if ($usage) {
            if (($input['extras'] ?? null) !== null) {
                $errors['extras'][] = self::USAGE_NO_EXTRAS;
            }
            $extras = null;
        } else {
            $extras = array_key_exists('extras', $input) ? self::validateExtras($input['extras'], $this->currencies->list($currency, $existing?->currency()), $existing?->extras, $errors) : $existing?->extras;
            if (!array_key_exists('extras', $input) && $extras !== null && $existing !== null && $existing->currency() !== $currency) {
                $errors['extras'][] = 'قیمت‌های حجم، زمان و کاربر اضافه این پلن به ارز قبلی نوشته شده است؛ با تغییر ارز قیمت، آن‌ها را هم به ارز تازه بفرستید یا به قیمت‌های فروشگاه بسپارید.';
            }
        }
        $prices = $this->prices($input, $existing, $currency, $price, self::gbPrice($input, $existing, $currency, $usage, $errors), $errors);
        $note = self::checkoutNote($input, $existing, $errors);
        [$style, $row] = self::button($input, $existing, $errors);
        $badge = self::badge($input, $existing, $errors);
        [$forPurchase, $forRenewal] = self::soldIn($input, $existing, $usage, $errors);

        ValidationException::ifAny($errors);

        return [[
            'category_id' => $categoryId > 0 ? $categoryId : null,
            'name' => $name,
            'emoji_id' => $emoji,
            'description' => $description !== '' ? $description : null,
            'checkout_note' => $note,
            'duration_hours' => $duration,
            'traffic_gb' => round((float) $traffic, 2),
            'ip_limit' => $devices,
            'extras' => $extras,
            ...$prices,
            'button_style' => $style,
            'button_row' => $row,
            'badge' => $badge,
            'is_active' => Input::active($input, $existing?->is_active),
            'for_purchase' => $forPurchase,
            'for_renewal' => $forRenewal,
            'billing' => $usage ? PlanBilling::Usage : PlanBilling::Term,
        ], $entries];
    }

    /**
     * How the plan is paid for (`billing`: PlanBilling) — left out (or blank), by the term for a new one and the plan's
     * own for an existing one —; a change refused once an order or a service points at the plan (BILLING_FIXED), and to
     * usage while a prize or a gift gives it (BILLING_GIVEN), as an unknown kind is (each under `billing`, the kind kept).
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private function billing(array $input, ?Plan $existing, array &$errors): PlanBilling
    {
        $kept = $existing === null ? PlanBilling::Term : $existing->billing;
        $sent = $input['billing'] ?? null;
        if ($sent === null || $sent === '') {
            return $kept;
        }
        $billing = is_string($sent) ? PlanBilling::tryFrom(trim($sent)) : null;
        if ($billing === null) {
            $errors['billing'][] = self::BILLING_REFUSED;

            return $kept;
        }
        if ($existing !== null && $billing !== $kept && self::pointedAt($existing)) {
            $errors['billing'][] = self::BILLING_FIXED;

            return $kept;
        }
        if ($existing !== null && $billing !== $kept && $billing === PlanBilling::Usage) {
            $given = $this->givenAs($existing, $this->givers);
            if ($given !== []) {
                $errors['billing'][] = sprintf(self::BILLING_GIVEN, implode('، ', $given));

                return $kept;
            }
        }

        return $billing;
    }

    /** Whether an order or a service — of any shop, ended ones too — points at the plan. */
    private static function pointedAt(Plan $plan): bool
    {
        return Order::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('plan_id', $plan->id)->exists()
            || Subscription::acrossShops()->where('plan_id', $plan->id)->exists();
    }

    /**
     * A usage plan's term: none (0) — `duration_hours` or `duration_days` left out, blank or 0; any other refused under
     * the field sent (USAGE_NO_TERM).
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private static function noTerm(array $input, array &$errors): int
    {
        foreach (['duration_hours', 'duration_days'] as $field) {
            if (Input::text($input, $field) !== '' && Input::integer($input, $field) !== 0) {
                $errors[$field][] = self::USAGE_NO_TERM;
            }
        }

        return 0;
    }

    /**
     * A usage plan's traffic: none ("0") — `traffic_gb` left out, blank or 0; any other refused (USAGE_NO_TRAFFIC).
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private static function noTraffic(array $input, array &$errors): string
    {
        if (Input::text($input, 'traffic_gb') !== '' && bccomp(Input::decimal($input, 'traffic_gb') ?? '1', '0', 2) !== 0) {
            $errors['traffic_gb'][] = self::USAGE_NO_TRAFFIC;
        }

        return '0';
    }

    /**
     * «قیمت هر گیگابایت»: a usage plan's price per GB as typed in its currency (`$currency`; whole Toman, or up to
     * Amounts::perGbScale() decimals — 0.025 dollars), above zero and at most PlanRepricer::GB_PRICE_MAX in Toman — left
     * out, the plan's own, but one written in the currency the save leaves behind or by a plan that was by the term (to be
     * typed). Each refusal under `gb_price`. Null for a plan by the term, whatever was sent.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private static function gbPrice(array $input, ?Plan $existing, Currency $currency, bool $usage, array &$errors): ?string
    {
        if (!$usage) {
            return null;
        }
        $words = self::PRICE_WORDS['gb_price'];
        $sent = Input::text($input, 'gb_price');
        if ($sent === '') {
            $kept = $existing !== null && $existing->isUsage() && $existing->currency() === $currency ? self::keptPrice($existing, 'gb_price') : null;
            $kept = $kept === null ? null : Amounts::kept($kept);
            if ($kept === null) {
                $errors['gb_price'][] = $existing !== null && $existing->isUsage() && $existing->currency() !== $currency
                    ? "{$words} این پلن به ارز قبلی است؛ با تغییر ارز قیمت، آن را هم به ارز تازه بنویسید."
                    : "{$words} را وارد کنید: آنچه کیف پول مشتری برای هر گیگابایت مصرف می‌پردازد.";
            }

            return $kept;
        }
        $amount = Amounts::typedPerGb($input['gb_price'], $currency);
        if ($amount === null) {
            $errors['gb_price'][] = $currency->isBase()
                ? "{$words} را به تومان و بدون اعشار وارد کنید؛ بیشتر از 0."
                : sprintf('%s را به %s وارد کنید، بیشتر از 0 و حداکثر با %s رقم اعشار.', $words, $currency->title(), Persian::digits(Amounts::perGbScale($currency)));
        } elseif ($currency->isBase() && Money::compare($amount, PlanRepricer::GB_PRICE_MAX) > 0) {
            $errors['gb_price'][] = self::gbPriceTooHigh();
        } elseif ($existing !== null && self::written($existing, $currency)->sameAsBefore($amount, self::keptPrice($existing, 'gb_price'))) {
            $errors['gb_price'][] = self::written($existing, $currency)->refusal($words);
        } elseif ($existing !== null && self::tomanSentBack($existing, $currency, 'gb_price', $amount)) {
            $errors['gb_price'][] = sprintf(self::TOMAN_SENT_BACK, $words, $currency->title());
        }

        return $amount;
    }

    /** A price per GB past PlanRepricer::GB_PRICE_MAX in Toman. */
    private static function gbPriceTooHigh(): string
    {
        return sprintf('قیمت هر گیگابایت به تومان حداکثر %s است؛ آن را کمتر کنید.', Money::format(PlanRepricer::GB_PRICE_MAX));
    }

    /**
     * «ارز قیمت» (`price_currency`: left out, Toman for a new one and the plan's own for a Toman plan — but a plan priced
     * in another currency is refused without it (OUT_OF_DATE): a form made before currencies sends its Toman, which would
     * be read in that currency —; anything but a currency of the catalog refused) and the price typed in it (0: free;
     * null when refused) — a usage plan's is its creation fee, none when left blank. A change of currency that sends the
     * price as it was kept in the old one is refused too (ListCurrency::sameAsBefore()).
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     * @return array{Currency, string|null}
     */
    private static function price(array $input, ?Plan $existing, bool $usage, array &$errors): array
    {
        $currency = $existing?->currency() ?? Currency::IRT;
        if (($input['price_currency'] ?? null) !== null) {
            $sent = is_string($input['price_currency']) ? Currency::listed(strtoupper(trim($input['price_currency']))) : null;
            if ($sent === null) {
                $errors['price_currency'][] = CurrencyChoice::REFUSED;
            }
            $currency = $sent ?? $currency;
        } elseif ($existing !== null && $existing->foreignPriced()) {
            $errors['price_currency'][] = sprintf(self::OUT_OF_DATE, $existing->currency()->title());
        }

        $price = $usage && Input::text($input, 'price') === '' ? Amounts::typed('0', $currency, zero: true) : Amounts::typed($input['price'] ?? null, $currency, zero: true);
        if ($price === null) {
            [$name, $free] = $usage ? ['هزینه ساخت', 'ساخت رایگان'] : ['قیمت', 'پلن رایگان'];
            $errors['price'][] = $currency->isBase()
                ? "{$name} را به تومان و بدون اعشار وارد کنید؛ برای {$free} 0 بگذارید."
                : sprintf('%s را به %s وارد کنید، حداکثر با %s رقم اعشار؛ برای %s 0 بگذارید.', $name, $currency->title(), Persian::digits($currency->scale()), $free);
        } elseif ($existing !== null && self::written($existing, $currency)->sameAsBefore($price, self::keptPrice($existing, 'price'))) {
            $errors['price'][] = self::written($existing, $currency)->refusal('قیمت');
        } elseif ($existing !== null && self::tomanSentBack($existing, $currency, 'price', $price)) {
            $errors['price'][] = sprintf(self::TOMAN_SENT_BACK, 'قیمت', $currency->title());
        }

        return [$currency, $price];
    }

    /**
     * Whether `$sent` for `$field` is `$existing`'s Toman column sent back as a price in `$currency` (not Toman): a plan
     * priced in another currency whose prices as written cannot be read, its form fallen back to the Toman it lists.
     */
    private static function tomanSentBack(Plan $existing, Currency $currency, string $field, ?string $sent): bool
    {
        if ($sent === null || $currency->isBase() || !$existing->foreignPriced() || $existing->basePrices() !== null) {
            return false;
        }
        $toman = Amounts::kept($existing->getAttribute($field));

        return $toman !== null && bccomp($sent, $toman, 8) === 0;
    }

    /** How the save reads `$existing`'s prices: in `$currency`, written before in the plan's own. */
    private static function written(Plan $existing, Currency $currency): ListCurrency
    {
        return new ListCurrency($currency, $existing->currency());
    }

    /** `$existing`'s `$field` as it was written in its own currency: its Toman column for a Toman plan, else as typed. */
    private static function keptPrice(Plan $existing, string $field): ?string
    {
        $kept = $existing->foreignPriced() ? ($existing->basePrices()[$field] ?? null) : $existing->getAttribute($field);

        return $kept === null ? null : (string) $kept;
    }

    /**
     * The plan's prices, as columns: its currency and price (price()), the first-purchase and agent prices typed in it
     * (specialPrice()), and its fixed prices in other currencies (fixedPrices()). In Toman they are the columns
     * themselves. In another currency they are kept as typed (`base_prices`), and the Toman columns are what they come to
     * at its pricing rate now, rounded up to the owner's step, the rate and step stamped (PlanRepricer::inToman()) — a
     * special price counting only while below the price once rounded too (refused otherwise), the Toman within
     * PlanRepricer::PRICE_MAX. While the currency is not usable a plan's prices cannot come to Toman: a new plan, a change
     * of currency or of the prices is refused under `price_currency`, saying why; a save that leaves them as they are keeps
     * the Toman it had. A usage plan's price per GB (`$gbPrice`, as typed in the currency; null for a plan by the term) goes
     * with them, worked out to whole Toman.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     * @return array{price_currency: Currency, price: string, first_purchase_price: string|null, agent_price: string|null, gb_price: string|null, base_prices: array<string, string|null>|null, fixed_prices: array<string, string>|null, priced_rate: string|null, priced_step: int|null}
     */
    private function prices(array $input, ?Plan $existing, Currency $currency, ?string $price, ?string $gbPrice, array &$errors): array
    {
        $changed = $existing !== null && $existing->currency() !== $currency;
        $kept = static fn(string $field): ?string => match (true) {
            $existing === null || $changed => null,
            $currency->isBase() => $existing->getAttribute($field) === null ? null : Money::normalize($existing->getAttribute($field)),
            default => $existing->basePrices()[$field] ?? null,
        };
        $special = static function (string $field, string $free) use ($input, $currency, $kept, $changed, $existing, $price, &$errors): ?string {
            $words = self::PRICE_WORDS[$field];
            $amount = self::specialPrice($input, $field, $currency, $kept($field), $changed && $existing?->getAttribute($field) !== null, $price, $errors, $words, $free);
            if ($existing !== null && !isset($errors[$field]) && self::written($existing, $currency)->sameAsBefore($amount, self::keptPrice($existing, $field))) {
                $errors[$field][] = self::written($existing, $currency)->refusal($words);
            } elseif ($existing !== null && !isset($errors[$field]) && self::tomanSentBack($existing, $currency, $field, $amount)) {
                $errors[$field][] = sprintf(self::TOMAN_SENT_BACK, $words, $currency->title());
            }

            return $amount;
        };
        $base = [
            'price' => $price ?? Amounts::zero($currency),
            'first_purchase_price' => $special('first_purchase_price', 'خرید اول رایگان'),
            'agent_price' => $special('agent_price', 'پلن رایگان نماینده‌ها'),
            'gb_price' => $gbPrice,
        ];
        $fixed = self::fixedPrices($input, $existing, $currency, $errors);

        if ($currency->isBase()) {
            return ['price_currency' => $currency, ...$base, 'base_prices' => null, 'fixed_prices' => $fixed, 'priced_rate' => null, 'priced_step' => null];
        }

        $now = $this->currencies->now($currency);
        if ($now === null) {
            if ($existing === null || $changed || $existing->basePrices() !== $base) {
                $errors['price_currency'][] = (string) $this->currencies->reason($currency);
            }

            return ['price_currency' => $currency, 'price' => (string) $existing?->price, 'first_purchase_price' => $existing?->first_purchase_price, 'agent_price' => $existing?->agent_price, 'gb_price' => $existing?->gb_price, 'base_prices' => $base, 'fixed_prices' => $fixed, 'priced_rate' => $existing?->priced_rate, 'priced_step' => $existing?->priced_step];
        }
        $toman = PlanRepricer::inToman($base, $currency, ...$now);
        if (!PlanRepricer::fits(['gb_price' => null] + $toman)) {
            $errors['price'][] = 'قیمت‌های این پلن به تومان بیشتر از حد مجاز می‌شود؛ آن‌ها را کمتر کنید.';
        }
        if (!isset($errors['gb_price']) && !PlanRepricer::fits(['gb_price' => $toman['gb_price']])) {
            $errors['gb_price'][] = self::gbPriceTooHigh();
        }
        foreach (['first_purchase_price', 'agent_price'] as $field) {
            if (!isset($errors[$field]) && $price !== null && $toman[$field] !== null && Money::compare($toman[$field], $toman['price']) >= 0) {
                $errors[$field][] = self::PRICE_WORDS[$field] . ' بعد از گرد شدن به تومان، دیگر کمتر از قیمت پلن نمی‌ماند؛ آن را کمتر کنید یا خالی بگذارید.';
            }
        }

        return ['price_currency' => $currency, ...$toman, 'base_prices' => $base, 'fixed_prices' => $fixed, 'priced_rate' => $now[0], 'priced_step' => $now[1]];
    }

    /**
     * A first-purchase or agent price in the plan's currency below the price (0: free), blank or null for none; left out,
     * the plan keeps its own (`$kept`; a new one has none) — but not one written in the currency the save leaves behind
     * (`$stale`): it is to be typed again.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private static function specialPrice(array $input, string $field, Currency $currency, ?string $kept, bool $stale, ?string $price, array &$errors, string $words, string $free): ?string
    {
        $amount = $kept;
        if (!array_key_exists($field, $input)) {
            if ($stale) {
                $errors[$field][] = "{$words} این پلن به ارز قبلی است؛ با تغییر ارز قیمت، آن را هم به ارز تازه بنویسید یا خالی بگذارید.";

                return null;
            }
        } else {
            $amount = null;
            if (Input::text($input, $field) !== '') {
                $amount = Amounts::typed($input[$field], $currency, zero: true);
                if ($amount === null) {
                    $errors[$field][] = $currency->isBase()
                        ? "{$words} را به تومان و بدون اعشار وارد کنید؛ برای {$free} 0 بنویسید و اگر این قیمت را نمی‌خواهید، خالی بگذارید."
                        : sprintf('%s را به %s وارد کنید، حداکثر با %s رقم اعشار؛ برای %s 0 بنویسید و اگر این قیمت را نمی‌خواهید، خالی بگذارید.', $words, $currency->title(), Persian::digits($currency->scale()), $free);

                    return null;
                }
            }
        }
        if ($amount !== null && $price !== null && Amounts::compare($amount, $price, $currency) >= 0) {
            $errors[$field][] = "{$words} باید کمتر از قیمت پلن باشد.";
        }

        return $amount;
    }

    /**
     * «قیمت ثابت ارزی»: the plan's regular price in other currencies, by code — each a currency of the catalog, neither
     * Toman nor the plan's own (`$currency`), above zero at most its decimals; one whose rate is not usable now is kept
     * (it is passed by while so: ExactPrices). Null, {} or blank amounts for none; left out, the plan's own (none for a new
     * one). Each refused under `fixed_prices.<CODE>`.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     * @return array<string, string>|null
     */
    private static function fixedPrices(array $input, ?Plan $existing, Currency $currency, array &$errors): ?array
    {
        $sent = array_key_exists('fixed_prices', $input) ? $input['fixed_prices'] : $existing?->fixed_prices;
        if ($sent === null || $sent === []) {
            return null;
        }
        if (!is_array($sent) || array_is_list($sent)) {
            $errors['fixed_prices'][] = 'قیمت‌های ثابت ارزی باید فهرستی از ارز و مبلغ باشد.';

            return null;
        }

        $fixed = [];
        foreach ($sent as $code => $amount) {
            $field = 'fixed_prices.' . $code;
            $fixedIn = Currency::listed(strtoupper((string) $code));
            if ($fixedIn === null || $fixedIn->isBase()) {
                $errors[$field][] = 'قیمت ثابت فقط به ارزهای «نرخ ارز» نوشته می‌شود، نه به تومان.';

                continue;
            }
            if ($fixedIn === $currency) {
                $errors[$field][] = 'ارز قیمت پلن قیمت ثابت جدا نمی‌گیرد؛ آن را از قیمت‌های ثابت بردارید.';

                continue;
            }
            if ($amount === null || (is_string($amount) && trim($amount) === '')) {
                continue;
            }
            $typed = Amounts::typed($amount, $fixedIn);
            if ($typed === null) {
                $errors[$field][] = sprintf('قیمت ثابت به %s باید بیشتر از صفر باشد، با حداکثر %s رقم اعشار.', $fixedIn->title(), Persian::digits($fixedIn->scale()));

                continue;
            }
            $fixed[$fixedIn->value] = $typed;
        }

        return $fixed === [] ? null : Amounts::inOrder($fixed);
    }

    /**
     * The checkout note («یادداشت پیش‌فاکتور»), line breaks kept, blank for none; left out, the plan keeps its own.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private static function checkoutNote(array $input, ?Plan $existing, array &$errors): ?string
    {
        if (!array_key_exists('checkout_note', $input)) {
            return $existing?->checkout_note;
        }
        $note = Input::lines($input, 'checkout_note');
        if (mb_strlen($note) > self::CHECKOUT_NOTE_MAX) {
            $errors['checkout_note'][] = Validation::tooLong('یادداشت پیش‌فاکتور', self::CHECKOUT_NOTE_MAX);
        }

        return $note === '' ? null : $note;
    }

    /**
     * The plan's button in the bot: its colour (KeyboardLayout::STYLES, blank for the client's default) and how many
     * buttons share its row; each left out keeps the plan's own.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     * @return array{string|null, int}
     */
    private static function button(array $input, ?Plan $existing, array &$errors): array
    {
        $style = $existing?->button_style;
        if (array_key_exists('button_style', $input)) {
            $style = Input::text($input, 'button_style');
            if ($style === '') {
                $style = null;
            } elseif (!in_array($style, KeyboardLayout::STYLES, true)) {
                $errors['button_style'][] = KeyboardLayout::STYLE_REFUSED;
            }
        }

        $row = $existing !== null ? $existing->button_row : 1;
        if (array_key_exists('button_row', $input)) {
            $row = Input::integerOf($input['button_row']) ?? 0;
            if ($row < 1 || $row > KeyboardLayout::ROW_MOST) {
                $errors['button_row'][] = KeyboardLayout::ROW_REFUSED;
            }
        }

        return [$style, $row];
    }

    /**
     * Where the plan is sold: in the purchase lists («در خرید», `for_purchase`) and in renewals («در تمدید»,
     * `for_renewal`) — each left out (or null, as `is_active`), on for a new plan and the plan's own for an existing one;
     * anything but a switch is refused under its name, never read as off. One of them at least: a plan sold in neither
     * is refused under `for_purchase` (it is switched off with «فعال» instead). A usage plan (`$usage`) is never renewed:
     * «در تمدید» left out is off, on is refused (USAGE_NO_RENEWAL).
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     * @return array{bool, bool}
     */
    private static function soldIn(array $input, ?Plan $existing, bool $usage, array &$errors): array
    {
        $switch = static function (string $field, ?bool $kept) use ($input, &$errors): bool {
            $sent = $input[$field] ?? null;
            if ($sent === null) {
                return $kept ?? true;
            }
            if (!Input::isBoolean($sent)) {
                $errors[$field][] = Validation::NOT_A_SWITCH;

                return $kept ?? true;
            }

            return Input::truthy($sent);
        };
        $purchase = $switch('for_purchase', $existing?->for_purchase);
        $renewal = $switch('for_renewal', $usage ? false : $existing?->for_renewal);
        if ($usage && $renewal) {
            $errors['for_renewal'][] = self::USAGE_NO_RENEWAL;
            $renewal = false;
        }
        if (!$purchase && !$renewal) {
            $errors['for_purchase'][] = self::SOLD_NOWHERE;
        }

        return [$purchase, $renewal];
    }

    /**
     * The label the plan's card wears in the mini app and on the website (PlanBadge), blank or null for none; left out,
     * the plan keeps its own (a new one has none).
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private static function badge(array $input, ?Plan $existing, array &$errors): ?PlanBadge
    {
        if (!array_key_exists('badge', $input)) {
            return $existing?->badge;
        }
        $typed = Input::text($input, 'badge');
        $badge = PlanBadge::tryFrom($typed);
        if ($typed !== '' && $badge === null) {
            $errors['badge'][] = self::BADGE_REFUSED;
        }

        return $badge;
    }

    /**
     * Previews a change of several plans' prices as the screen shows it, saving nothing: each plan with its prices before
     * and after, and the problem that keeps it from the change.
     *
     * @param array<string, mixed> $input
     * @return list<array{id: int, name: string, before: array<string, string|null>, after: array<string, string|null>, problem: string|null}>
     * @throws ValidationException every refusal of the change at once
     */
    public function previewPrices(array $input): array
    {
        return array_map(static fn(array $change): array => [
            'id' => $change['plan']->id,
            'name' => $change['plan']->name,
            'before' => $change['before'],
            'after' => $change['after'],
            'problem' => $change['problem'],
        ], $this->priceChanges($input));
    }

    /**
     * Applies priceChanges() to every plan in one transaction — or to none while any plan has a problem (each refused
     * under `plan_ids`). With `previewed` — each plan's prices as the preview showed them ({id, before}) — it is the
     * previewed change or none: a plan whose prices moved since (another change meanwhile, this one sent again) is
     * refused the same way. The plans are read locked, so two changes at once go one after the other.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException
     */
    public function changePrices(array $input): void
    {
        $this->db->transaction(function () use ($input): void {
            $changes = $this->priceChanges($input, lock: true);
            $seen = self::previewed($input);
            $problems = [];
            foreach ($changes as $change) {
                $problem = match (true) {
                    $seen !== null && !isset($seen[$change['plan']->id]) => 'در پیش‌نمایش نبود؛ دوباره پیش‌نمایش بگیرید.',
                    $seen !== null && $seen[$change['plan']->id] !== $change['before'] => 'قیمتش بعد از پیش‌نمایش تغییر کرده است؛ دوباره پیش‌نمایش بگیرید.',
                    default => $change['problem'],
                };
                if ($problem !== null) {
                    $problems[] = "پلن «{$change['plan']->name}»: {$problem}";
                }
            }
            ValidationException::ifAny($problems === [] ? [] : ['plan_ids' => $problems]);

            foreach ($changes as $change) {
                $change['plan']->forceFill($change['after'] + $change['written'])->save();
            }
        });
    }

    /**
     * The prices a change's preview showed, by plan id, each in priceChanges()' form of `before`; null when the request
     * sent none (a client made before it did).
     *
     * @param array<string, mixed> $input
     * @return array<int, array<string, string|null>>|null
     * @throws ValidationException 422 on `previewed`: not a list of {id, before} with the prices
     */
    private static function previewed(array $input): ?array
    {
        if (!isset($input['previewed'])) {
            return null;
        }
        if (!is_array($input['previewed']) || !array_is_list($input['previewed']) || count($input['previewed']) > Sorting::MAX_IDS) {
            throw ValidationException::on('previewed', self::PREVIEWED_REFUSED);
        }
        $seen = [];
        foreach ($input['previewed'] as $entry) {
            $id = is_array($entry) ? Input::integerOf($entry['id'] ?? null) : null;
            $before = is_array($entry) ? ($entry['before'] ?? null) : null;
            if ($id === null || !is_array($before)) {
                throw ValidationException::on('previewed', self::PREVIEWED_REFUSED);
            }
            foreach (self::PRICES as $field) {
                $amount = $before[$field] ?? null;
                $number = $amount === null ? null : Input::decimalOf($amount);
                if (($field === 'price' || $amount !== null) && $number === null) {
                    throw ValidationException::on('previewed', self::PREVIEWED_REFUSED);
                }
                $seen[$id][$field] = $number === null ? null : Money::normalize($number);
            }
        }

        return $seen;
    }

    /**
     * A change of several plans' prices, saving nothing: each plan's prices before and after — in Toman —, the problem
     * that keeps it from the change (a price below zero or too large, one only its rounding makes free, a special price no
     * longer below the price, a price per GB down to nothing), and what else its row takes (`written`). The change is
     * `direction` by `mode` (percent or whole Toman) of `value`, rounded to `round_to`, on the `prices` named — a plan by
     * the term has no price per GB to move —; the plans read locked for the change made (`$lock`, inside its transaction).
     * A plan priced in another currency takes a percent on its prices as written, its Toman worked out again at the rate
     * now (foreignChange()); its fixed prices stay as they are.
     *
     * @param array<string, mixed> $input
     * @return list<array{plan: Plan, before: array<string, string|null>, after: array<string, string|null>, written: array<string, mixed>, problem: string|null}>
     * @throws ValidationException every refusal of the change at once
     */
    private function priceChanges(array $input, bool $lock = false): array
    {
        ['plans' => $plans, 'moved' => $moved, 'percent' => $percent, 'step' => $step, 'prices' => $prices] = self::priceChange($input, $lock);

        $changes = [];
        foreach ($plans as $plan) {
            $before = [];
            foreach (self::PRICES as $field) {
                $kept = $plan->getAttribute($field);
                $before[$field] = $kept === null ? null : Money::normalize($kept);
            }
            $after = $before;
            $written = [];
            $problem = null;
            if ($plan->foreignPriced()) {
                [$after, $written, $problem] = $this->foreignChange($plan, $before, $prices, $percent ? $moved : null);
            } else {
                foreach ($prices as $field) {
                    if ($before[$field] !== null) {
                        $exact = $moved($before[$field]);
                        $after[$field] = self::rounded($exact, $step);
                        // Judged before the rounding, which may bring a price below zero back to nothing: free.
                        $problem ??= match (true) {
                            bccomp($exact, '0', 12) < 0 => self::PRICE_WORDS[$field] . ' کمتر از صفر می‌شود.',
                            self::roundedAway($exact, $after[$field]) => sprintf(self::ROUNDED_AWAY, self::PRICE_WORDS[$field]),
                            default => null,
                        };
                    }
                }
            }
            $changes[] = ['plan' => $plan, 'before' => $before, 'after' => $after, 'written' => $written, 'problem' => $problem ?? self::priceProblem($after)];
        }

        return $changes;
    }

    /**
     * A changed price in Toman to the nearest `$step`, a half going away from zero.
     *
     * @return numeric-string
     */
    private static function rounded(string $exact, int $step): string
    {
        $units = bcdiv($exact, (string) $step, 12);
        $whole = bccomp($units, '0', 12) >= 0 ? bcadd($units, '0.5', 0) : bcsub($units, '0.5', 0);

        return Money::normalize(bcmul($whole, (string) $step, 0));
    }

    /** Whether a changed price is free only because it was rounded: more than nothing before (all of it taken off is meant). */
    private static function roundedAway(string $exact, string $rounded): bool
    {
        return bccomp($rounded, '0', 8) === 0 && bccomp($exact, '0', 12) > 0;
    }

    /**
     * A change of a plan priced in another currency: by a percent (`$moved`, a price as the change leaves it; null for a
     * number of Toman, refused — FIXED_ON_FOREIGN), on its prices as written named in `$prices`, each to the nearest of
     * the currency's decimals — a price per GB, of the places it may have (Amounts::perGbScale()) —, its Toman worked out
     * again at the currency's pricing rate now — refused while it is not usable. Its prices after in Toman, what else its
     * row takes, and the problem.
     *
     * @param array<string, string|null> $before
     * @param list<string> $prices
     * @param (\Closure(string): string)|null $moved
     * @return array{array<string, string|null>, array<string, mixed>, string|null}
     */
    private function foreignChange(Plan $plan, array $before, array $prices, ?\Closure $moved): array
    {
        $currency = $plan->currency();
        if ($moved === null) {
            return [$before, [], sprintf(self::FIXED_ON_FOREIGN, $currency->title())];
        }
        $base = $plan->basePrices();
        $now = $this->currencies->now($currency);
        if ($base === null || $now === null) {
            return [$before, [], $this->currencies->reason($currency) ?? sprintf(SellingCurrencies::WRITE_AGAIN, $currency->title())];
        }
        $problem = null;
        foreach ($prices as $field) {
            if ($base[$field] !== null) {
                $exact = $moved($base[$field]);
                $base[$field] = $field === 'gb_price' ? Amounts::nearestPerGb($exact, $currency) : Amounts::nearest($exact, $currency);
                $problem ??= self::roundedAway($exact, $base[$field]) ? sprintf(self::ROUNDED_AWAY_FOREIGN, self::PRICE_WORDS[$field], $currency->title()) : null;
            }
        }

        // Every price worked out again at the rate now, the ones the change does not move too.
        return [PlanRepricer::inToman($base, $currency, ...$now), ['base_prices' => $base, 'priced_rate' => $now[0], 'priced_step' => $now[1]], $problem];
    }

    /**
     * Reads a price change, every refusal at once: the plans named, what the change leaves of a price (`moved`, not
     * rounded yet), whether it is by a percent, the step of Toman it rounds to, and the prices it moves.
     *
     * @param array<string, mixed> $input
     * @return array{plans: list<Plan>, moved: \Closure(string): string, percent: bool, step: int, prices: list<string>}
     * @throws ValidationException
     */
    private static function priceChange(array $input, bool $lock): array
    {
        $errors = [];

        $ids = is_array($input['plan_ids'] ?? null) ? array_values(array_unique(array_map(static fn(mixed $id): int => Input::integerOf($id) ?? 0, $input['plan_ids']))) : [];
        $plans = [];
        if ($ids === []) {
            $errors['plan_ids'][] = 'دست‌کم یک پلن انتخاب کنید.';
        } elseif (count($ids) > Sorting::MAX_IDS || in_array(0, $ids, true)) {
            $errors['plan_ids'][] = 'یکی از پلن‌ها پیدا نشد؛ صفحه را دوباره باز کنید.';
        } else {
            $plans = Plan::query()->whereIn('id', $ids)->oldest('sort')->oldest('id')->when($lock, static fn(Builder $query): Builder => $query->lockForUpdate())->get()->all();
            if (count($plans) !== count($ids)) {
                $errors['plan_ids'][] = 'یکی از پلن‌ها پیدا نشد؛ صفحه را دوباره باز کنید.';
            }
        }

        $direction = Input::text($input, 'direction');
        if (!in_array($direction, ['increase', 'decrease'], true)) {
            $errors['direction'][] = 'افزایش یا کاهش قیمت را انتخاب کنید.';
        }

        $mode = Input::text($input, 'mode');
        $value = null;
        if ($mode === 'percent') {
            $value = Input::decimal($input, 'value');
            $most = $direction === 'decrease' ? 100 : self::PERCENT_MAX;
            if ($value === null || bccomp($value, '0', 4) <= 0 || bccomp($value, (string) $most, 4) > 0) {
                $errors['value'][] = sprintf('درصد تغییر را عددی بیشتر از 0 و حداکثر %d وارد کنید.', $most);
                $value = null;
            }
        } elseif ($mode === 'amount') {
            $amount = Input::amount($input, 'value');
            if ($amount === null || $amount <= 0) {
                $errors['value'][] = 'مبلغ تغییر را به تومان و بدون اعشار، بیشتر از 0 وارد کنید.';
            } else {
                $value = (string) $amount;
            }
        } else {
            $errors['mode'][] = 'تغییر درصدی یا مبلغ ثابت را انتخاب کنید.';
        }

        $step = Input::integerOf($input['round_to'] ?? null);
        if (!in_array($step, self::ROUNDINGS, true)) {
            $errors['round_to'][] = 'گرد کردن را انتخاب کنید.';
        }

        $prices = is_array($input['prices'] ?? null) ? array_values(array_unique(array_filter($input['prices'], 'is_string'))) : [];
        if ($prices === [] || array_diff($prices, self::PRICES) !== []) {
            $errors['prices'][] = 'دست‌کم یکی از قیمت‌ها را برای تغییر انتخاب کنید.';
        }

        ValidationException::ifAny($errors);
        if ($value === null || $step === null) {
            throw new \LogicException('A change of prices without its value or its rounding passed its checks.');
        }

        $moved = static function (string $amount) use ($direction, $mode, $value): string {
            $delta = $mode === 'percent' ? bcdiv(bcmul($amount, $value, 12), '100', 12) : $value;

            return $direction === 'increase' ? bcadd($amount, $delta, 12) : bcsub($amount, $delta, 12);
        };

        return ['plans' => $plans, 'moved' => $moved, 'percent' => $mode === 'percent', 'step' => $step, 'prices' => array_values(array_intersect(self::PRICES, $prices))];
    }

    /**
     * Why a plan cannot take its prices as a change leaves them, none below zero (priceChanges()); null when it can.
     *
     * @param array<string, string|null> $prices
     */
    private static function priceProblem(array $prices): ?string
    {
        foreach (self::PRICES as $field) {
            $amount = $prices[$field];
            if ($amount === null) {
                continue;
            }
            if (Money::compare($amount, $field === 'gb_price' ? PlanRepricer::GB_PRICE_MAX : PlanRepricer::PRICE_MAX) > 0) {
                return self::PRICE_WORDS[$field] . ' بیشتر از حد مجاز می‌شود.';
            }
            // A price per GB is no price instead of the plan's: above nothing, whatever its creation fee.
            if ($field === 'gb_price') {
                if (Money::compare($amount, 0) <= 0) {
                    return self::PRICE_WORDS[$field] . ' باید بیشتر از صفر بماند.';
                }

                continue;
            }
            if ($field !== 'price' && Money::compare($amount, (string) $prices['price']) >= 0) {
                return self::PRICE_WORDS[$field] . ' دیگر کمتر از قیمت پلن نمی‌ماند؛ آن را هم تغییر دهید یا خالی کنید.';
            }
        }

        return null;
    }

    /**
     * The plan's term in hours (0: never ends), from `duration_hours`, else `duration_days` × 24 (older clients send
     * days); each refused under its own name.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private static function term(array $input, array &$errors): ?int
    {
        if (!array_key_exists('duration_hours', $input) && array_key_exists('duration_days', $input)) {
            $days = Input::integer($input, 'duration_days');
            if ($days === null || $days > self::MAX_DAYS) {
                $errors['duration_days'][] = sprintf('مدت اعتبار باید عددی بین 0 (بدون محدودیت) تا %d روز باشد.', self::MAX_DAYS);

                return null;
            }

            return $days * ServiceTerms::HOURS_A_DAY;
        }

        $hours = Input::integer($input, 'duration_hours');
        if ($hours === null || $hours > self::MAX_HOURS) {
            $errors['duration_hours'][] = sprintf('مدت اعتبار باید عددی بین 0 (بدون محدودیت) تا %d ساعت (%d روز) باشد.', self::MAX_HOURS, self::MAX_DAYS);

            return null;
        }

        return $hours;
    }

    /**
     * The plan's own extras price list (ExtrasSettings::planForm()), its prices read as `$currency` says — the plan's
     * currency, the one it had, what they come to in Toman — against the list it kept (`$kept`), refused under
     * `extras.<field>`; null: the shop's. A list sent as 0.3.0 sent it — no `devices_*` field — sells no devices, at the
     * default bounds.
     *
     * @param array<string, mixed>|null $kept
     * @param array<string, list<string>> $errors
     * @return array<string, mixed>|null
     */
    private static function validateExtras(mixed $input, ListCurrency $currency, ?array $kept, array &$errors): ?array
    {
        if ($input === null) {
            return null;
        }
        if (!is_array($input)) {
            $errors['extras'][] = 'قیمت‌های حجم، زمان و کاربر اضافه این پلن خوانده نشد.';

            return null;
        }

        $form = ExtrasSettings::planForm($currency);
        foreach ($form->fields as $field) {
            if (str_starts_with($field->name, ExtraKind::Devices->value . '_') && !array_key_exists($field->name, $input)) {
                $input[$field->name] = $field->default;
            }
        }

        try {
            return $form->check($input, static fn(Field $field): mixed => $kept[$field->key] ?? null);
        } catch (ValidationException $refused) {
            foreach ($refused->errors() as $field => $messages) {
                $errors["extras.{$field}"] = $messages;
            }

            return null;
        }
    }

    /**
     * `servers`: [{server_id, all_inbounds, inbound_ids: []}, …] — at least one, each server once, pinned inbounds of
     * their own server and enabled. A server the owner keeps from this shop is not added; one the plan was on already
     * stays (nothing is sold on it). On a server that sells fixed packages the entry picks exactly one package, on sale,
     * whose traffic, term and devices are the plan's `$terms` (ServerSelector::matches(); not judged while those are
     * refused themselves). A usage plan (`$usage`) is on no package server, nor on one whose panel does not switch a
     * client off and on (Capabilities::$switches: a connector this install lacks says nothing); one with a traffic limit
     * (`$terms`) on none whose panel holds no client to it (Capabilities::$quota).
     *
     * @param array<string, list<string>> $errors
     * @return list<array{server_id: int, all_inbounds: bool, inbound_ids: list<int>}>
     */
    private function validateServers(mixed $input, ?Plan $existing, ?Package $terms, bool $usage, array &$errors): array
    {
        if (!is_array($input) || $input === []) {
            $errors['servers'][] = 'دست‌کم یک سرور برای این پلن انتخاب کنید.';

            return [];
        }

        $hidden = CurrentBot::get()->hiddenServerIds();
        $had = $hidden === [] || $existing === null ? [] : $existing->servers()->pluck('server_id')->map(intval(...))->all();
        $entries = [];
        $seen = [];
        foreach (array_values($input) as $index => $item) {
            $item = is_array($item) ? $item : [];
            $server = Server::query()->find(Input::integer($item, 'server_id') ?? 0);
            if ($server === null) {
                $errors['servers'][] = sprintf('ردیف %s: سرور انتخاب‌شده وجود ندارد.', Persian::digits($index + 1));
                continue;
            }
            if (in_array($server->id, $hidden, true) && !in_array($server->id, $had, true)) {
                $errors['servers'][] = sprintf('«%s»: %s', $server->name, ServerSelector::HIDDEN_SERVER);
                continue;
            }
            if (isset($seen[$server->id])) {
                $errors['servers'][] = "«{$server->name}» بیش از یک بار اضافه شده است؛ اینباندهایش را در یک ردیف جمع کنید.";
                continue;
            }
            $seen[$server->id] = true;

            $all = Input::truthy($item['all_inbounds'] ?? false);
            $packages = $this->providers->sellsPackages($server);
            if ($usage && ($packages || !$this->providers->capabilities($server)->switches)) {
                $errors['servers'][] = sprintf('«%s»: %s', $server->name, $packages ? self::USAGE_NO_PACKAGES : ServerSelector::USAGE_NO_SWITCH);
                continue;
            }
            if ($terms !== null && $terms->bytes > 0 && !$this->providers->holdsQuota($server)) {
                $errors['servers'][] = "«{$server->name}»: " . ServerSelector::NO_QUOTA;
                continue;
            }
            if ($packages && $all) {
                $errors['servers'][] = "«{$server->name}»: " . ServerSelector::PACKAGE_ONE;
                continue;
            }
            $inboundIds = [];
            if (!$all) {
                // Each an id as integerOf() reads one: «2abc» or `true` is none, never inbound 2 or 1.
                $requested = [];
                foreach (is_array($item['inbound_ids'] ?? null) ? $item['inbound_ids'] : [] as $sent) {
                    $id = Input::integerOf($sent);
                    if ($id === null) {
                        $errors['servers'][] = "«{$server->name}»: شناسه اینباند انتخاب‌شده درست نیست.";
                        continue 2;
                    }
                    $requested[$id] = $id;
                }
                $requested = array_values($requested);
                if ($packages && count($requested) !== 1) {
                    $errors['servers'][] = "«{$server->name}»: " . ServerSelector::PACKAGE_ONE;
                    continue;
                }
                if ($requested === []) {
                    $errors['servers'][] = "برای «{$server->name}» یا کل سرور را انتخاب کنید یا دست‌کم یک اینباند.";
                    continue;
                }
                $inbounds = ServerInbound::query()->where('server_id', $server->id)->whereIn('id', $requested)->get()->keyBy('id');
                foreach ($requested as $id) {
                    $inbound = $inbounds->get($id);
                    if ($inbound === null) {
                        $errors['servers'][] = "یکی از اینباندهای انتخاب‌شده روی «{$server->name}» نیست.";
                        continue 2;
                    }
                    $problem = match (true) {
                        !$packages => $inbound->enabled ? null : "اینباند «{$inbound->remark}» روی «{$server->name}» غیرفعال است و قابل فروش نیست.",
                        !$inbound->enabled => sprintf(ServerSelector::PACKAGE_GONE, $inbound->remark, $server->name),
                        !$inbound->is_selectable => sprintf(ServerSelector::PACKAGE_UNSELECTED, $inbound->remark, $server->name),
                        $terms !== null && !ServerSelector::matches($terms, $inbound) => sprintf(ServerSelector::PACKAGE_MISMATCH, $inbound->remark, $server->name),
                        default => null,
                    };
                    if ($problem !== null) {
                        $errors['servers'][] = $problem;
                        continue 2;
                    }
                    $inboundIds[] = $id;
                }
            }

            $entries[] = ['server_id' => $server->id, 'all_inbounds' => $all, 'inbound_ids' => $inboundIds];
        }

        return $entries;
    }

    /**
     * Plans read with what their presentation needs: the category, and the entries with their servers (active services
     * counted, inbounds loaded) and pinned inbounds.
     *
     * @param Builder<Plan> $query
     * @return Builder<Plan>
     */
    private function withRelations(Builder $query): Builder
    {
        return $query->with([...self::RELATIONS, 'servers.server' => static fn(Relation $server) => $server->withCount(Server::activeServicesCount())->with('inbounds')]);
    }

    /**
     * Each plan's figures in one grouped query per table: its services (all, in force) and orders (all, sold). The shop
     * scope is left off — the plans are the shop's already — so each count is read off the (plan_id, status) index alone.
     *
     * @param array<int> $planIds
     * @return array<int, array{active_subscriptions: int, sales: int, orders: int, subscriptions: int}>
     */
    private static function counts(array $planIds): array
    {
        $services = self::tally(Subscription::acrossShops(), $planIds, SubscriptionStatus::IN_FORCE);
        $orders = self::tally(Order::query()->withoutGlobalScope(CurrentBot::SCOPE), $planIds, Order::SOLD);

        $counts = [];
        foreach ($planIds as $id) {
            $counts[$id] = [
                'active_subscriptions' => $services[$id]['some'] ?? 0,
                'sales' => $orders[$id]['some'] ?? 0,
                'orders' => $orders[$id]['all'] ?? 0,
                'subscriptions' => $services[$id]['all'] ?? 0,
            ];
        }

        return $counts;
    }

    /**
     * The rows of `$query` each plan has — all of them, and those in one of `$statuses` —, in one grouped read.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     * @param Builder<TModel> $query
     * @param array<int> $planIds
     * @param list<string> $statuses
     * @return array<int, array{all: int, some: int}>
     */
    private static function tally(Builder $query, array $planIds, array $statuses): array
    {
        $marks = implode(', ', array_fill(0, count($statuses), '?'));
        $rows = $query->toBase()
            ->whereIn('plan_id', $planIds)
            ->selectRaw("plan_id, count(*) as total, sum(case when status in ({$marks}) then 1 else 0 end) as in_status", $statuses)
            ->groupBy('plan_id')
            ->get();

        $tally = [];
        foreach ($rows as $row) {
            $tally[(int) $row->plan_id] = ['all' => (int) $row->total, 'some' => (int) $row->in_status];
        }

        return $tally;
    }

    /**
     * One server entry of `$plan` as the screen shows it: the inbounds a purchase gets today (none on a panel without
     * them, `sold_whole`; the one package on a server that sells them, `sells_packages`), whether its panel holds a
     * service to its devices, whether this install lacks its connector (then no gift reaches a service on it:
     * Rewards\Services\GiftWarnings), and why customers are not offered it.
     *
     * @return array<string, mixed>
     */
    private function presentEntry(PlanServer $entry, Plan $plan): array
    {
        $inbounds = $entry->all_inbounds ? $entry->sellableInbounds() : $entry->inbounds->sortBy('id');

        return [
            'server' => self::presentServer($entry->server),
            'all_inbounds' => $entry->all_inbounds,
            'connector_missing' => !$this->providers->has($entry->server->driver),
            'sold_whole' => $this->soldWhole($entry->server),
            'sells_packages' => $this->sellsPackages($entry->server),
            'limits_devices' => $this->providers->capabilities($entry->server)->ipLimit,
            'inbounds' => $inbounds->map(self::presentInbound(...))->values()->all(),
            'unsellable_reason' => $this->selector->problem($entry->server, $entry, $plan),
        ];
    }

    /**
     * Whether the server is sold whole: its connector's panels have no inbounds, nor packages. One whose connector this
     * install lacks is not — what its entry picked stands as picked.
     */
    private function soldWhole(Server $server): bool
    {
        return $this->providers->has($server->driver) && !$this->providers->capabilities($server)->inbounds && !$this->sellsPackages($server);
    }

    /** Whether the server's panel sells fixed packages: its entry picks one of them (ProviderRegistry::sellsPackages()). */
    private function sellsPackages(Server $server): bool
    {
        return $this->providers->has($server->driver) && $this->providers->sellsPackages($server);
    }

    /**
     * A server as the plan form shows it (`serves_subscriptions`: null never checked, false no links).
     *
     * @return array{id: int, name: string, is_active: bool, serves_subscriptions: bool|null}
     */
    private static function presentServer(Server $server): array
    {
        return ['id' => $server->id, 'name' => $server->name, 'is_active' => $server->is_active, 'serves_subscriptions' => $server->serves_subscriptions];
    }

    /** @return array{id: int, remark: string|null, protocol: string|null, port: int|null, enabled: bool, is_selectable: bool, package: array{title: string, total_bytes: int, days: int, ip_limit: int, price: string|null}|null} */
    private static function presentInbound(ServerInbound $inbound): array
    {
        return [
            'id' => $inbound->id,
            'remark' => $inbound->remark,
            'protocol' => $inbound->protocol,
            'port' => $inbound->port,
            'enabled' => $inbound->enabled,
            'is_selectable' => $inbound->is_selectable,
            'package' => ServerService::presentPackage($inbound->packageTerms()),
        ];
    }
}
