<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Exceptions\SellingSuspendedException;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\DTO\Package;
use App\Modules\Catalog\Enums\PlanBilling;
use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanServer;
use App\Modules\Metering\Services\MeteringSettings;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Models\ServerInbound;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Services\ServerReadiness;
use App\Support\Traffic;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * What of the catalogue can be sold right now — one judgement for the bot, the website, moving a service and the panels'
 * explanations. A customer only sees servers that can deliver today (ServerReadiness, plus something sellable where the
 * panel deals in inbounds) and, in an agent's shop, plans the agent's prepaid traffic covers, on servers the owner does
 * not keep from that shop (Bot::hiddenServerIds()), while its selling is not suspended (Bot::sells()). A list's
 * plans and servers are read in one go, never a few queries per plan.
 *
 * On a server that sells fixed packages (ProviderRegistry::sellsPackages()) a plan is sold through its entry's one
 * package, while that package is still on sale and its traffic, term and devices are still the plan's (matches()); the
 * server is never sold whole, nor moved to.
 *
 * On a server whose panel holds no client to a traffic limit (ProviderRegistry::holdsQuota()) only a plan of unlimited
 * traffic is sold or renews a service, and only a service of unlimited traffic is built or moved there.
 *
 * A plan priced in a currency whose rate is not usable now — or whose Toman were not yet worked out at the rate now
 * (SellingCurrencies::sells()) — is not sold: left out of the lists (offers()), the owner told why (judge()), and a sale
 * of it refused at its server (resolve(), in the customer's words) — but what was paid is still delivered (resolve()
 * `$paid`), a staff order that sets its own price is not held by it (resolve() `$priced`), and it may still be given
 * (choices(), covers(): a gift or a prize asks no price).
 *
 * A «پرداخت به ازای مصرف» plan (Plan::isUsage()) is sold the same way, while its shop sells them (MeteringSettings:
 * their sale switched on, and the wallet that pays for them; usageStop()) — left out of the lists, the owner told why,
 * a sale at its price refused; what was paid is delivered —, on servers that switch a client off and on (Capabilities::
 * $switches); in an agent's shop while the agent has traffic left at all (its service draws what it uses).
 */
final class ServerSelector
{
    private const NO_INBOUND = 'اینباند قابل فروشی ندارد؛ در صفحه سرور اینباندی را برای فروش علامت بزنید.';
    private const NO_SERVER = 'این پلن روی هیچ سروری نیست؛ از فرم پلن یک سرور به آن اضافه کنید.';
    private const NO_CHOICE = 'هیچ‌کدام از سرورهای این پلن الان قابل فروش نیست؛ دلیل هر کدام کنار نام همان سرور آمده است.';
    private const NOT_COVERED = 'حجم باقی‌مانده نمایندگی کمتر از حجم این پلن است؛ با خرید حجم، پلن دوباره در ربات دیده می‌شود.';

    /** A usage plan of a shop that does not sell them now (MeteringSettings), in the owner's words and the customer's. */
    private const USAGE_OFF = '«پرداخت به ازای مصرف» در تنظیمات ربات خاموش است؛ تا روشن نشود، این پلن به مشتری‌ها فروخته نمی‌شود.';
    private const USAGE_PAUSED = 'پلن «%s» الان فروخته نمی‌شود.';

    /** … and one whose shop has its wallet, which pays for the use, switched off as a way to pay. */
    public const USAGE_WALLET_OFF = 'روش پرداخت «کیف پول» خاموش است و هزینه مصرف از کیف پول برداشته می‌شود؛ تا در «روش‌های پرداخت» روشن نشود، پلن «پرداخت به ازای مصرف» به مشتری‌ها فروخته نمی‌شود.';

    /** A usage plan of an agent's shop whose traffic is used up: its service would draw from nothing. */
    private const USAGE_NOT_COVERED = 'حجم نمایندگی تمام شده است؛ پلن «پرداخت به ازای مصرف» با خرید حجم دوباره در ربات دیده می‌شود.';

    /**
     * A usage plan's server whose panel does not switch a client off and on as the meter needs (Capabilities::$switches):
     * not at all, or — wg-easy — with its count of what was used starting again at every switch. The panels' copy
     * (lib/plans.ts) is held to it.
     */
    public const USAGE_NO_SWITCH = 'پنل این سرور سرویس را آن‌طور که «پرداخت به ازای مصرف» نیاز دارد خاموش و روشن نمی‌کند؛ این پلن روی آن فروخته نمی‌شود.';

    /** An agent's plan the owner keeps from sale (Plan::$hidden_by_owner). */
    public const HIDDEN_PLAN = 'پشتیبانی فروشگاه اصلی این پلن را پنهان کرده است؛ تا آن را آزاد نکند، به مشتری‌ها فروخته نمی‌شود.';

    /** A server the owner keeps from an agent's shop (Bot::hiddenServerIds()). */
    public const HIDDEN_SERVER = 'پشتیبانی فروشگاه اصلی این سرور را برای این فروشگاه پنهان کرده است؛ سرویس تازه‌ای روی آن ساخته نمی‌شود.';

    /** An entry on a package server that picks the whole server, or not exactly one package (PlanService refuses it). */
    public const PACKAGE_ONE = 'این سرور پکیجی است؛ دقیقا یکی از پکیج‌هایش را برای پلن انتخاب کنید.';

    /** A package whose traffic, term or devices are not the plan's (matches()): the package's title, the server's name. */
    public const PACKAGE_MISMATCH = 'پکیج «%s» روی سرور «%s» با حجم، زمان یا تعداد کاربر این پلن یکی نیست.';

    /** A package the panel no longer sells, and one the owner has not opted in for sale. */
    public const PACKAGE_GONE = 'پکیج «%s» دیگر روی پنل سرور «%s» نیست؛ پکیج دیگری برای این پلن انتخاب کنید.';
    public const PACKAGE_UNSELECTED = 'پکیج «%s» روی سرور «%s» برای فروش علامت نخورده است؛ در صفحه سرور آن را علامت بزنید.';

    /** What a package server is not: sold whole (a free test, a service the customer built), or a move's target. */
    public const PACKAGES_ONLY = 'این سرور پکیجی است؛ فقط پلنی که به یکی از پکیج‌هایش وصل است روی آن فروخته می‌شود.';
    public const NO_MOVE_TO_PACKAGES = 'این سرور پکیجی است؛ سرویسی به آن منتقل نمی‌شود.';

    /**
     * A plan with a traffic limit on a server whose panel holds no client to one (Capabilities::$quota), told to an agent
     * too: it never says to make the plan unlimited, which their shop may not sell. The panels' copies of it and of
     * NO_QUOTA_MOVE (lib/quota.ts) are held to these.
     */
    public const NO_QUOTA = 'پنل این سرور حجم را محدود نمی‌کند و فقط پلن حجم نامحدود روی آن فروخته می‌شود؛ برای این پلن سرور دیگری انتخاب کنید.';

    /** … a renewal there by such a plan, a service built with a limit there, and one that has a limit moved there. */
    public const NO_QUOTA_RENEWAL = 'پنل این سرور حجم را محدود نمی‌کند؛ سرویس‌های آن فقط با پلن حجم نامحدود تمدید می‌شوند.';
    public const NO_QUOTA_BUILT = 'پنل این سرور حجم را محدود نمی‌کند؛ فقط سرویس با حجم نامحدود روی آن ساخته می‌شود.';
    public const NO_QUOTA_MOVE = 'پنل این سرور حجم را محدود نمی‌کند؛ سرویس حجم‌دار به آن منتقل نمی‌شود.';

    /** A renewal on a server whose renewals the owner closed (Server::renews()), and on one whose services are frozen. */
    public const RENEWALS_CLOSED = 'تمدید سرویس‌های این سرور بسته است.';
    public const RENEWALS_FROZEN = 'سرویس‌های این سرور متوقف‌اند و تا دوباره راه نیفتند تمدید نمی‌شوند.';

    /** A move to a server deleted since it was chosen (serverGone()). */
    private const SERVER_GONE = 'این سرور دیگر نیست؛ سرور دیگری انتخاب کنید.';

    /** A renewal on a package server by a plan with no entry there: the plan's name, the server's. */
    public const NO_PACKAGE = 'پلن «%s» روی سرور «%s» پکیجی ندارد؛ با پلنی که روی همین سرور است تمدید کنید.';

    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly ServerReadiness $readiness,
        private readonly SellingCurrencies $currencies,
        private readonly MeteringSettings $metering,
    ) {}

    /**
     * The servers a customer can pick for the plan now, in the plan's order, each with the inbounds a purchase gets
     * (empty on a panel without inbounds). Its entries are read afresh.
     *
     * @return list<array{server: Server, inbounds: Collection<int, ServerInbound>}>
     */
    public function choices(Plan $plan): array
    {
        return $this->choicesAmong($plan, self::entriesOf(new Collection([$plan]))[$plan->id], $plan->shop()->hiddenServerIds());
    }

    /**
     * The servers a free service of the plan promised with an order already paid may be given on now: choices() — or,
     * with none, those that would be but for their new purchases closed since: what was paid is delivered.
     *
     * @return list<array{server: Server, inbounds: Collection<int, ServerInbound>}>
     */
    public function promised(Plan $plan): array
    {
        $entries = self::entriesOf(new Collection([$plan]))[$plan->id];
        $hidden = $plan->shop()->hiddenServerIds();

        return $this->choicesAmong($plan, $entries, $hidden) ?: $this->choicesAmong($plan, $entries, $hidden, paid: true);
    }

    /**
     * Whether a server of the plan whose services are frozen is one promised() will find once they run again: a free
     * service promised with an order already paid waits for it.
     */
    public function awaited(Plan $plan): bool
    {
        $frozen = self::entriesOf(new Collection([$plan]))[$plan->id]->filter(static fn(PlanServer $entry): bool => $entry->server->isFrozen());
        foreach ($frozen as $entry) {
            // Judged as it will be: on the row read here, never saved.
            $entry->server->frozen_at = null;
        }

        return $this->choicesAmong($plan, $frozen, $plan->shop()->hiddenServerIds(), paid: true) !== [];
    }

    /**
     * Those of one shop's plans choices() finds a server for now, by id, read once for them all.
     *
     * @param Collection<int, Plan> $plans
     * @return array<int, true>
     */
    public function delivered(Collection $plans): array
    {
        if ($plans->isEmpty()) {
            return [];
        }
        $entries = self::entriesOf($plans);
        $hidden = $plans->firstOrFail()->shop()->hiddenServerIds();

        return array_fill_keys($plans->filter(fn(Plan $plan): bool => $this->choicesAmong($plan, $entries[$plan->id], $hidden) !== [])->modelKeys(), true);
    }

    /**
     * Why customers of the current shop are not sold on the server (for `$plan`'s `$entry`, when given) right now — the
     * owner keeping it from this shop first —; null when they are. An entry on a package server, or on one whose panel
     * holds no traffic limit, is judged against its plan: `$plan`, read when not given.
     */
    public function problem(Server $server, ?PlanServer $entry = null, ?Plan $plan = null): ?string
    {
        if (CurrentBot::get()->hidesServer($server->id)) {
            return self::HIDDEN_SERVER;
        }
        $problem = $this->readiness->saleProblem($server);
        if ($problem !== null || $entry === null) {
            return $problem;
        }
        $offered = $this->sold($server, $entry, $plan);

        return is_string($offered) ? $offered : null;
    }

    /**
     * Whether the plan may be offered: always in the main shop; in an agent's, while their traffic covers its quota and
     * their selling is not suspended — both read afresh (Bot::sellsNow()), as a gift or a prize of the plan reads the
     * shop (Rewards\Services\Eligibility, Rewards::give()), so a shop just suspended or let sell again is the same shop to
     * each. Delivery does not ask — it draws the traffic itself (TrafficPool::draw()).
     */
    public function covers(Plan $plan): bool
    {
        $bot = $plan->shop();

        return $bot->isMain() || ($bot->sellsNow() && self::coveredBy($plan, $bot->trafficBalance()));
    }

    /**
     * covers() of several plans at once, by id, each shop's traffic read once (its suspension as the shop's row has it:
     * covered()).
     *
     * @param iterable<Plan> $plans
     * @return array<int, bool>
     */
    public function coverage(iterable $plans): array
    {
        $balances = [];
        $covered = [];
        foreach ($plans as $plan) {
            $covered[$plan->id] = self::covered($plan, $balances);
        }

        return $covered;
    }

    /**
     * For an agent's panel warning: the shop's traffic balance and its smallest plan's quota when it cannot sell anything
     * for want of traffic (not even the smallest plan on sale — one customers buy: Plan::purchasable(), a plan only
     * renewed sells no new service —, or none left at all); null while it can — any traffic left sells a usage plan on
     * sale while the shop sells them —, and in the main shop.
     *
     * @return array{balance: int, smallest_plan: int|null}|null
     */
    public function shortage(): ?array
    {
        $bot = CurrentBot::get();
        if ($bot->isMain()) {
            return null;
        }
        $balance = $bot->trafficBalance();
        if ($balance > 0 && $this->metering->sells() && Plan::purchasable()->where('billing', PlanBilling::Usage->value)->exists()) {
            return null;
        }
        $smallest = Plan::purchasable()->where('traffic_gb', '>', 0)->where('billing', PlanBilling::Term->value)->reorder('traffic_gb')->first();
        // The traffic alone: a suspended shop sells nothing whatever it holds, which its own notice says.
        if ($balance > 0 && ($smallest === null || self::coveredBy($smallest, $balance))) {
            return null;
        }

        return ['balance' => $balance, 'smallest_plan' => $smallest?->trafficBytes()];
    }

    /**
     * The inbounds a service of `$plan` gets when moved to `$server`: the plan's entry there if it has one, else every
     * inbound the server sells. A server the owner keeps from an agent's shop is no matter here — the owner's moves of a
     * server's services carry theirs too; a move by hand asks it itself (SubscriptionActions::move()). A `$metered`
     * service, whose plan may be gone, goes only where the panel switches a client off and on; one that has a traffic limit
     * (`$limited`: the service's own, whatever its plan's is now) only where the panel holds it to it.
     *
     * @return Collection<int, ServerInbound>
     * @throws NoServerAvailableException saying why the server cannot take it
     */
    public function moveTarget(?Plan $plan, Server $server, bool $metered = false, bool $limited = false): Collection
    {
        // A package is bought on the panel, never carried over with what is left of a service.
        $problem = $this->moveProblem($server) ?? match (true) {
            $this->providers->sellsPackages($server) => self::NO_MOVE_TO_PACKAGES,
            $metered && !$this->providers->capabilities($server)->switches => self::USAGE_NO_SWITCH,
            $limited && !$this->providers->holdsQuota($server) => self::NO_QUOTA_MOVE,
            default => null,
        };
        $offered = $problem ?? $this->offered($server, $plan?->servers()->where('server_id', $server->id)->first(), $plan);

        if (is_string($offered)) {
            throw Server::query()->whereKey($server->id)->exists() ? new NoServerAvailableException(sprintf('«%s»: %s', $server->name, $offered)) : self::serverGone($server);
        }

        return $offered;
    }

    /**
     * Why no service can be moved to the server now, in words (the API's `move_refusal`); null when one can — new
     * purchases closed or not.
     */
    public function moveProblem(Server $server): ?string
    {
        return $this->readiness->problem($server);
    }

    /** The refusal of a move to a server deleted since it was chosen. */
    public static function serverGone(Server $server): NoServerAvailableException
    {
        return new NoServerAvailableException(sprintf('«%s»: %s', $server->name, self::SERVER_GONE));
    }

    /**
     * What a service sold on the server as a whole gets — a free test, one the customer built —: every inbound the server
     * sells, or an empty list on a panel without inbounds, while it is sold on now; null while it is not.
     *
     * @return Collection<int, ServerInbound>|null
     */
    public function wholeServer(Server $server): ?Collection
    {
        $offered = $this->readiness->saleProblem($server) === null ? $this->offered($server, null) : null;

        return $offered instanceof Collection ? $offered : null;
    }

    /**
     * Where a service the customer built goes: the server they picked, whole (wholeServer()) — with a traffic limit
     * (`$bytes`, 0 for none) only where the panel holds it to it. For a paid order's delivery (`$paid`) a server whose new
     * purchases were closed since is one too.
     *
     * @return array{server: Server, inbounds: Collection<int, ServerInbound>}
     * @throws NoServerAvailableException saying why it cannot take one now
     */
    public function builtOn(Server $server, int $bytes, bool $paid = false): array
    {
        $offered = ($paid ? $this->readiness->problem($server) : $this->readiness->saleProblem($server))
            ?? ($bytes > 0 && !$this->providers->holdsQuota($server) ? self::NO_QUOTA_BUILT : $this->offered($server, null));

        return is_string($offered) ? throw new NoServerAvailableException(sprintf('«%s»: %s', $server->name, $offered)) : ['server' => $server, 'inbounds' => $offered];
    }

    /**
     * The package a service on the package server `$server` is renewed by with `$plan`: the plan's entry's one there,
     * while the panel still sells it and it is still the plan's (packageOf()) — whether or not the owner still offers it
     * to new customers, and whatever else keeps the server from new sales: a renewal makes no new client.
     *
     * @throws NoServerAvailableException saying why the plan cannot renew there
     */
    public function package(Plan $plan, Server $server): ServerInbound
    {
        $renewed = $this->renewedBy($plan, $server);

        return is_string($renewed) ? throw new NoServerAvailableException($renewed) : $renewed->firstOrFail();
    }

    /**
     * Why `$plan` cannot renew a service on `$server`; null when it can — never while the owner has its renewals closed, or
     * its services frozen —: on a server that sells packages by its package there (package()), on one whose panel holds no
     * traffic limit when it has none, on any other always. What a renewal's checkout, its plans to pick and «تمدید خودکار»
     * ask before anything is paid. `$entry`, the plan's on that server with its inbounds, when the caller read it already.
     */
    public function renewalProblem(Plan $plan, Server $server, ?PlanServer $entry = null): ?string
    {
        if (!$server->renews()) {
            return $server->isFrozen() ? self::RENEWALS_FROZEN : self::RENEWALS_CLOSED;
        }
        if (!$this->providers->sellsPackages($server)) {
            return $plan->trafficBytes() > 0 && !$this->providers->holdsQuota($server) ? self::NO_QUOTA_RENEWAL : null;
        }
        $renewed = $this->renewedBy($plan, $server, $entry);

        return is_string($renewed) ? $renewed : null;
    }

    /**
     * The one package `$plan` renews by on the package server — its entry there (`$entry`, read when not given) —, or why
     * none.
     *
     * @return Collection<int, ServerInbound>|string
     */
    private function renewedBy(Plan $plan, Server $server, ?PlanServer $entry = null): Collection|string
    {
        $entry ??= $plan->servers()->where('server_id', $server->id)->with('inbounds')->first();

        return $entry === null ? sprintf(self::NO_PACKAGE, $plan->name, $server->name) : self::packageOf($server, $entry, $plan, forSale: false);
    }

    /**
     * Whether a plan of these terms sells the package: its traffic — as a plan keeps it, in hundredths of a gigabyte, so
     * a package of 500 MB is a plan of 0.49 GB —, its term — the package's whole days in hours, so a term in hours that
     * is no whole number of days never is — and its devices are the package's own, as last synced.
     */
    public static function matches(Package $terms, ServerInbound $package): bool
    {
        $sold = $package->packageTerms();

        return $sold !== null
            && Traffic::bytesOfGb(round($terms->bytes / Traffic::GIGABYTE, 2)) === Traffic::bytesOfGb(round($sold->totalBytes / Traffic::GIGABYTE, 2))
            && $terms->hours === $sold->days * Package::HOURS_A_DAY
            && $terms->ipLimit === $sold->ipLimit;
    }

    /**
     * Why customers are not shown each plan now (its switch aside), by id — its currency's rate not usable first —; null
     * for one they are shown.
     *
     * @param Collection<int, Plan> $plans
     * @return array<int, string|null>
     */
    public function judge(Collection $plans): array
    {
        return array_map(static fn(array $weighed): ?string => $weighed['reason'], $this->weigh($plans));
    }

    /**
     * The plans customers are offered now, by id, each with its choices. A plan that cannot be sold is left out rather
     * than shown as unbuyable.
     *
     * @param Collection<int, Plan> $plans
     * @return array<int, list<array{server: Server, inbounds: Collection<int, ServerInbound>}>>
     */
    public function offers(Collection $plans): array
    {
        $offers = [];
        foreach ($this->weigh($plans) as $id => ['reason' => $reason, 'choices' => $choices]) {
            if ($reason === null) {
                $offers[$id] = $choices;
            }
        }

        return $offers;
    }

    /**
     * The customer's choice of server: with no id, the plan's only choice (several require a pick). For a paid order's
     * delivery (`$paid`) the server it names is one even when the owner has kept it from the shop since, or closed its new
     * purchases: what was paid is delivered. A sale at the plan's price (`$priced`) of a plan that does not sell now as
     * far as its currency goes (SellingCurrencies::sells()) — or of a usage plan while its shop sells none
     * (MeteringSettings) — is refused (in the words, on `server_id`) — not a paid order's delivery, nor a staff order
     * that names its own price: no customer reads what these are refused with, so it names the server and says why it
     * cannot take the plan, in the owner's words (offer()).
     *
     * @return array{server: Server, inbounds: Collection<int, ServerInbound>}
     * @throws NoServerAvailableException
     */
    public function resolve(Plan $plan, ?int $serverId, bool $paid = false, bool $priced = true): array
    {
        $paused = $paid || !$priced ? null : $this->currencies->planRefusal($plan);
        if ($paused !== null) {
            throw new NoServerAvailableException($paused->getMessage());
        }
        if (!$paid && $priced && $this->usageStop($plan) !== null) {
            throw new NoServerAvailableException(sprintf(self::USAGE_PAUSED, $plan->name));
        }
        $entries = self::entriesOf(new Collection([$plan]))[$plan->id];
        $choices = $this->choicesAmong($plan, $entries, $paid && $serverId !== null ? [] : $plan->shop()->hiddenServerIds(), $paid);
        foreach ($serverId === null ? [] : $choices as $choice) {
            if ($choice['server']->id === $serverId) {
                return $choice;
            }
        }
        $named = $serverId !== null && ($paid || !$priced) ? $entries->firstWhere('server_id', $serverId) : null;
        $problem = $named === null ? null : $this->offer($plan, $named, $paid);
        if ($named !== null && is_string($problem)) {
            throw new NoServerAvailableException(sprintf('«%s»: %s', $named->server->name, $problem));
        }
        if ($choices === []) {
            throw new NoServerAvailableException("هیچ‌کدام از سرورهای پلن «{$plan->name}» الان در دسترس نیست.");
        }
        if ($serverId === null) {
            if (count($choices) > 1) {
                throw new NoServerAvailableException("پلن «{$plan->name}» روی چند سرور فروخته می‌شود؛ یکی را انتخاب کنید.");
            }

            return $choices[0];
        }

        // A left-to-right mark before the number: a failed delivery's report says it in Telegram, where «#12» reads «12#».
        throw new NoServerAvailableException("سرور \u{200E}#{$serverId} برای پلن «{$plan->name}» در دسترس نیست.");
    }

    /**
     * judge() and choices() of the plans together, their entries read once and each shop's traffic once.
     *
     * @param Collection<int, Plan> $plans
     * @return array<int, array{reason: string|null, choices: list<array{server: Server, inbounds: Collection<int, ServerInbound>}>}>
     */
    private function weigh(Collection $plans): array
    {
        $entries = self::entriesOf($plans);
        $balances = [];
        $stops = [];
        $weighed = [];
        foreach ($plans as $plan) {
            $shop = $plan->shop();
            $choices = $this->choicesAmong($plan, $entries[$plan->id], $shop->hiddenServerIds());
            $weighed[$plan->id] = [
                'reason' => match (true) {
                    !$this->currencies->sells($plan) => $this->currencies->planReason($plan),
                    $this->usageStop($plan, $stops) !== null => $this->usageStop($plan, $stops),
                    $entries[$plan->id]->isEmpty() => self::NO_SERVER,
                    $plan->hidden_by_owner => self::HIDDEN_PLAN,
                    !$shop->sells() => SellingSuspendedException::STAFF,
                    $choices === [] => self::NO_CHOICE,
                    !self::covered($plan, $balances) => $plan->isUsage() ? self::USAGE_NOT_COVERED : self::NOT_COVERED,
                    default => null,
                },
                'choices' => $choices,
            ];
        }

        return $weighed;
    }

    /**
     * Why a usage plan is not sold now whatever its servers, in the owner's words: its shop's sale of them switched off, or
     * the wallet that pays for them; null while it is, and for a plan by the term. Asked once a shop over a list, kept in
     * `$stops` (by bot id; '' while it sells them).
     *
     * @param array<int, string> $stops
     */
    private function usageStop(Plan $plan, array &$stops = []): ?string
    {
        if (!$plan->isUsage()) {
            return null;
        }
        $shop = $plan->shop()->id;
        $stop = $stops[$shop] ??= match (true) {
            !$this->metering->enabled($shop) => self::USAGE_OFF,
            !$this->metering->walletOn($shop) => self::USAGE_WALLET_OFF,
            default => '',
        };

        return $stop === '' ? null : $stop;
    }

    /**
     * covers() over a list, caching each shop's traffic in `$balances` (by bot id). A shop whose selling is suspended
     * covers nothing — as its row was read (Bot::sells()), not asked again for each plan of the list.
     *
     * @param array<int, int> $balances
     */
    private static function covered(Plan $plan, array &$balances): bool
    {
        $bot = $plan->shop();

        return $bot->isMain() || ($bot->sells() && self::coveredBy($plan, $balances[$bot->id] ??= $bot->trafficBalance()));
    }

    /**
     * Whether `$balance` bytes of an agent's pool pay for the plan's quota, as its delivery asks (Bot::trafficRefusal()) —
     * a usage plan's, while any is left: its service draws what it uses.
     */
    private static function coveredBy(Plan $plan, int $balance): bool
    {
        return $plan->isUsage() ? $balance > 0 : Bot::trafficRefusal($plan->trafficBytes(), $balance) === null;
    }

    /**
     * The plans' entries, by plan id, read afresh in one query (never trusted from the plan model, which a long-lived
     * process may have read long ago), with their servers' active services counted and their inbounds.
     *
     * @param Collection<int, Plan> $plans
     * @return array<int, Collection<int, PlanServer>>
     */
    private static function entriesOf(Collection $plans): array
    {
        $entries = PlanServer::query()
            ->whereIn('plan_id', $plans->modelKeys())
            ->with(['server' => static fn(Relation $server) => $server->withCount(Server::activeServicesCount())->with('inbounds'), 'inbounds'])
            ->orderBy('sort')
            ->orderBy('id')
            ->get();

        $byPlan = [];
        foreach ($plans as $plan) {
            $byPlan[$plan->id] = $entries->filter(static fn(PlanServer $entry): bool => (int) $entry->plan_id === $plan->id)->values();
        }

        return $byPlan;
    }

    /**
     * The plan's entries a customer may pick, as choices() hands them out: none on a server of `$hidden` (those the owner
     * keeps from the shop, Bot::hiddenServerIds()), nor — but for an order paid before, or its gift (`$paid`) — on one
     * whose new purchases are closed.
     *
     * @param Collection<int, PlanServer> $entries
     * @param list<int> $hidden
     * @return list<array{server: Server, inbounds: Collection<int, ServerInbound>}>
     */
    private function choicesAmong(Plan $plan, Collection $entries, array $hidden, bool $paid = false): array
    {
        $choices = [];
        foreach ($entries as $entry) {
            if (in_array((int) $entry->server_id, $hidden, true)) {
                continue;
            }
            $offered = $this->offer($plan, $entry, $paid);
            if ($offered instanceof Collection) {
                $choices[] = ['server' => $entry->server, 'inbounds' => $offered];
            }
        }

        return $choices;
    }

    /**
     * What a sale of the plan by its entry gets now (sold()), or why there is none, in the owner's words: what keeps its
     * server from being sold on or — for an order paid before, or its gift (`$paid`) — from taking a client at all.
     *
     * @return Collection<int, ServerInbound>|string
     */
    private function offer(Plan $plan, PlanServer $entry, bool $paid): Collection|string
    {
        return ($paid ? $this->readiness->problem($entry->server) : $this->readiness->saleProblem($entry->server))
            ?? $this->sold($entry->server, $entry, $plan);
    }

    /**
     * What a sale of `$plan` (read when not given) by its entry on the server gets (offered()), or why there is none —
     * first, that it has a traffic limit the server's panel would not hold a client to.
     *
     * @return Collection<int, ServerInbound>|string
     */
    private function sold(Server $server, PlanServer $entry, ?Plan $plan): Collection|string
    {
        if (!$this->providers->holdsQuota($server)) {
            $plan ??= Plan::query()->withoutGlobalScope(CurrentBot::SCOPE)->findOrFail($entry->plan_id);
            if ($plan->trafficBytes() > 0) {
                return self::NO_QUOTA;
            }
        }

        return $this->offered($server, $entry, $plan);
    }

    /**
     * What a sale on the server gets — the entry's inbounds, else every inbound the server sells, or an empty list on a
     * panel without inbounds —, or why there is nothing to sell. On a package server, the entry's one package while it
     * is on sale and still `$plan`'s (read when not given): never the whole server. A usage plan's (`$plan`, as given)
     * only where the panel switches a client off and on.
     *
     * @return Collection<int, ServerInbound>|string
     */
    private function offered(Server $server, ?PlanServer $entry, ?Plan $plan = null): Collection|string
    {
        if ($this->providers->sellsPackages($server)) {
            return $entry === null ? self::PACKAGES_ONLY : self::packageOf($server, $entry, $plan ?? Plan::query()->withoutGlobalScope(CurrentBot::SCOPE)->findOrFail($entry->plan_id));
        }
        $capabilities = $this->providers->capabilities($server);
        if ($plan !== null && $plan->isUsage() && !$capabilities->switches) {
            return self::USAGE_NO_SWITCH;
        }
        if (!$capabilities->inbounds) {
            return new Collection();
        }
        // The entry's server is this one, never read again: deleted meanwhile, it would be none.
        $inbounds = $entry?->setRelation('server', $server)->sellableInbounds() ?? $server->sellableInbounds();

        return $inbounds->isNotEmpty() ? $inbounds : self::NO_INBOUND;
    }

    /**
     * The package server's entry's one package, while the panel still sells it, the owner has it on sale (`$forSale`: a
     * renewal does not ask) and it is still the plan's (matches()); else why not.
     *
     * @return Collection<int, ServerInbound>|string
     */
    private static function packageOf(Server $server, PlanServer $entry, Plan $plan, bool $forSale = true): Collection|string
    {
        $picked = $entry->all_inbounds ? new Collection() : ($entry->relationLoaded('inbounds') ? $entry->inbounds : $entry->inbounds()->get());
        $package = $picked->count() === 1 ? $picked->firstOrFail() : null;

        return match (true) {
            $package === null => self::PACKAGE_ONE,
            (int) $package->server_id !== $server->id || !$package->enabled => sprintf(self::PACKAGE_GONE, $package->remark, $server->name),
            $forSale && !$package->is_selectable => sprintf(self::PACKAGE_UNSELECTED, $package->remark, $server->name),
            !self::matches($plan->package(), $package) => sprintf(self::PACKAGE_MISMATCH, $package->remark, $server->name),
            default => new Collection([$package]),
        };
    }
}
