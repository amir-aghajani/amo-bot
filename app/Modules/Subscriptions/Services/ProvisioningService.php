<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Core\Database\ChangeFeed;
use App\Core\Database\Lease;
use App\Core\Database\Ledger;
use App\Core\Database\Refused;
use App\Core\Database\Transitions;
use App\Core\Database\Unreachable;
use App\Core\Exceptions\DomainRuleException;
use App\Core\Exceptions\ValidationException;
use App\Core\Scheduling\Budget;
use App\Core\Support\Sleeper;
use App\Modules\Agency\Exceptions\TrafficShortException;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Metering\MeteredGates;
use App\Modules\Metering\Services\Meter;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Exceptions\DeliveryTakenOverException;
use App\Modules\Orders\Exceptions\ServiceChangedHandsException;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Exceptions\RefundRefusedException;
use App\Modules\Providers\Contracts\PackagePanel;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\PanelApiException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Models\ServerInbound;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Providers\Services\ServerHealth;
use App\Modules\Providers\Services\ServerReadiness;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Subscriptions\DTO\GiftFor;
use App\Modules\Subscriptions\DTO\KeptClient;
use App\Modules\Subscriptions\DTO\KeptGift;
use App\Modules\Subscriptions\DTO\KeptMove;
use App\Modules\Subscriptions\DTO\RenewalReplaces;
use App\Modules\Subscriptions\DTO\TestTerms;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ChangeUnsureException;
use App\Modules\Subscriptions\Exceptions\ExtraUnavailableException;
use App\Modules\Subscriptions\Exceptions\GiftUnsureException;
use App\Modules\Subscriptions\Exceptions\MoveException;
use App\Modules\Subscriptions\Exceptions\RenewalAheadUnseenException;
use App\Modules\Subscriptions\Exceptions\RenewalUnavailableException;
use App\Modules\Subscriptions\Exceptions\SaleUnsureException;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Exceptions\ServiceNotReadException;
use App\Modules\Subscriptions\Exceptions\TermTooLongException;
use App\Modules\Subscriptions\Models\MigrationFailure;
use App\Modules\Subscriptions\Models\MigrationLeftover;
use App\Modules\Subscriptions\Models\ServerMigration;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Models\TestAccount;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Users\Models\User;
use App\Support\LocalTime;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Every change of a service on its panel — created for a purchase or as a free test, claimed by its link, renewed, given
 * days and traffic, sold extras, started on a queued period, re-linked, switched, moved, deleted — and every read back.
 *
 * The panel is the truth about a client: its answers reach the row through one mapping (values()), stamped with when
 * the panel was asked. Three rules keep concurrent work safe:
 * - A change holds the service with a lease on its row (holding()), renewed before every panel call for as long as the
 *   call may take (holdSeconds()), so two changes never interleave; the second waits, then works on what the first left —
 *   nothing it decides rests on a row read before the hold: the service's is read again with it, its order's keptNow().
 * - A read that is not a change only writes over the row as it read it (apply()), so a sync that read the panel before
 *   a renewal never puts older numbers back, nor marks deleted a service that moved meanwhile.
 * - A change the panel took is always recorded, even when its lease was lost meanwhile (record()): undoing or retrying
 *   it would apply it twice — unless the service was moved, and that client is no longer its own. What can be asked again
 *   (a switch, a delete) or is finished by whoever has the service (a move) is written under the hold alone.
 * What an order changes is kept on it before its panel is asked (keep()), so a delivery tried again gives it once: a
 * change the panel holds is recorded as kept, one it holds with the client left off is sent again as kept, switched on
 * (landKept()), and only one it does not hold is worked out afresh.
 * Every contact is recorded on the server (ServerHealth), so a panel that stops answering is left alone a while.
 *
 * On a panel that sells fixed packages (ProviderRegistry::sellsPackages(), Contracts\PackagePanel) the shop never sets a
 * client's traffic or end: a sale makes the client on the plan's package, a renewal buys a package again, days are added
 * by the panel, and each row takes what the panel answers. Each of these costs the owner's credit there, so one whose
 * answer was lost is never sent again: it goes to support (PACKAGE_MAYBE_BOUGHT).
 *
 * A service the wallet pays as it is used («پرداخت به ازای مصرف», Subscription::isMetered()) is metered here, where its
 * usage is learnt: every read of its client moves its meter on (Meter::advance()) in the write that keeps the answer —
 * a read of no holder's over the cursor and the bytes unbilled as it read them, a change's under the row's lock (meterOn())
 * —, so a charge made meanwhile (Meter::settle(), which holds nothing) is never written over; a change's write that lost
 * its hold leaves the meter alone, for the next read to go on from. Its client is switched as runs() says wherever a
 * switch is sent; its delete reads it and charges what it used first (lastUsage()).
 *
 * A service frozen with its server (ServerFreezes, Subscription::isFrozen()) is switched off here (freeze()) and runs
 * again with what was left of it (thaw()). In between, its panel goes on counting down to the end it was last sent, so a
 * read takes its numbers and never its dates (mirrorFrozen()); a change that sends it terms — a renewal or an extra paid
 * before, a gift, a refund's take-back — works on what is left of it now, leaves its client off, and writes the moment it
 * is frozen from with them (`frozen_at`: frozenFrom()).
 */
final class ProvisioningService
{
    /**
     * The HTTP requests one call to a panel is given time for: a 3x-ui update reads the client, writes it, reads it back
     * with its counters and link, and may sign in again on the way. A connector whose call may need more — a change
     * written inbound by inbound, a new link made file by file — stops itself within that time (W-UI's and VPN-UI's).
     */
    private const REQUESTS_A_CALL = 8;

    /** Seconds a hold keeps on top of the panel call it covers, for the shop's reads and writes around it. */
    private const HOLD_MARGIN = 30;

    /**
     * The longest one call to a panel may take, with the margin: holdSeconds() of a server whose panel has the longest
     * timeout a server may give it (PanelConnection::MAX_TIMEOUT).
     */
    private const LONGEST_CALL = PanelConnection::MAX_TIMEOUT * self::REQUESTS_A_CALL + self::HOLD_MARGIN;

    /** Seconds a delivery's order goes untouched before a call to a panel touches it (beat()). */
    private const BEAT_EVERY = 60;

    /**
     * The longest a delivery at work leaves its order untouched: BEAT_EVERY, then one call as long as LONGEST_CALL. One
     * whose order went untouched longer belongs to a process that died (OrderService::STALE_PROCESSING_MINUTES).
     */
    public const LONGEST_SILENCE = self::BEAT_EVERY + self::LONGEST_CALL;

    /** How long a change waits for another change of the same service: tries, and the pause between them (5 s in all). */
    private const WAIT_TRIES = 20;
    private const WAIT_MICROSECONDS = 250_000;

    /**
     * Seconds whoever moved a service has to send its customer the new link before the next to come to the service does
     * (settleMove()): past the few messages it is sent in, a slow Telegram's too.
     */
    private const TOLD_WITHIN = 300;

    /** A panel that says it switched a client, and has it as it was. */
    private const STAYS_ON = 'the panel took the switch, but the client reads back on';
    private const STAYS_OFF = 'the panel took the switch, but the client reads back off';

    /** What a frozen service's row is written with as it runs again, its dates with it (values()). */
    private const THAWED = ['status' => SubscriptionStatus::Active, 'frozen_at' => null, 'frozen_off' => false, 'freeze_tried_at' => null];

    /** Names a new client is tried under while its panel has a client by each already (named()). */
    private const NAME_TRIES = 10;

    /** The HTTP status a panel refuses a name it has with (named()). */
    private const CONFLICT = 409;

    /** How far a panel's clock may be from the shop's when a term it set itself is read back (tookTerm()). */
    private const TERM_SLACK = 300;

    /** What a write without the lease finds as its copy read it, or leaves alone (apply()): every change writes one. */
    private const UNCHANGED = ['last_synced_at', 'expires_at', 'starts_at', 'period_ends_at'];

    /** A metered service's meter as a read of its client moves it (Meter::advance()). */
    private const METER = ['meter_counter_bytes', 'meter_unbilled_bytes'];

    /**
     * What a read of a client writes that moves with its use alone: a meter's read that changes nothing else is kept
     * quietly (ChangeFeed::quietly()), every minute as it comes.
     */
    private const COUNTERS = ['upload_bytes', 'download_bytes', 'last_synced_at', ...self::METER];

    /**
     * Up to this many metered services on a server, the meter asks its panel for each (meterServer()); more, and one list
     * of the panel's clients is cheaper.
     */
    private const FEW_TO_LIST = 3;

    /** How many services one statement writes to alike (stamp(), syncFrozen()). */
    private const STAMPED = 500;

    /**
     * How long after its panel said it no longer has a metered service's client one that is there again is taken back
     * (comesBack()): three days — a panel restored from an old backup, then from a newer one.
     */
    public const BACK_WITHIN_SECONDS = 3 * 24 * 3600;

    /** The most a panel's counter is kept as (counter()): an exabyte, past anything a client uses. */
    private const COUNTER_MAX = 2 ** 60;

    /** Why rotateLink() refuses: the service does not run, or its panel cannot rotate. */
    public const ROTATE_INACTIVE = 'لینک فقط برای سرویس فعال عوض می‌شود.';
    public const ROTATE_UNSUPPORTED = 'سرور این سرویس از تغییر لینک پشتیبانی نمی‌کند.';

    /** Why a client made on a server delivering configs alone is taken back: its panel failed to give them, or gave none. */
    public const NO_CONFIGS = 'برای کلاینت کانفیگی نداد؛ سرور را دوباره بررسی کنید.';

    /**
     * The owner's word on a sale on a server delivering the link and configs whose panel failed to give them, or gave
     * none: delivered with the link alone (create()).
     */
    public const NO_CONFIGS_YET = 'برای کلاینت کانفیگی نداد؛ لینک اشتراک تحویل شد و کانفیگ‌ها وقتی مشتری سرویس را باز کند دوباره خوانده می‌شوند.';

    /**
     * The owner's diagnosis of a purchase on a panel that sells packages — a sale, a renewal, days added — whose answer
     * was lost: it may have been made (and paid there), so it is never sent again before someone looks.
     */
    public const PACKAGE_MAYBE_BOUGHT = 'ممکن است پکیج روی پنل خریده شده باشد؛ پیش از تلاش دوباره، پنل را بررسی کنید.';

    /**
     * The first retry of a renewal or an extra sent to a panel its service was then moved off unasked (askFirst()): it may
     * have come along with the service.
     */
    public const RESCUED_MAYBE_GIVEN = 'این سفارش وقتی سرویس روی سرور قبلی بود به پنل آن فرستاده شد و شاید همان‌جا انجام شده باشد. حجم، پایان و تعداد کاربر سرویس را با این سفارش مقایسه کنید و فقط اگر هنوز اضافه نشده است، «تلاش دوباره برای تحویل» را بزنید.';

    /** A renewal on a package server by an order with no plan to take the package from (a service the customer built). */
    public const PACKAGE_NO_PLAN = 'سرور این سرویس پکیجی است و فقط با پلنی که روی همین سرور است تمدید می‌شود.';

    /** Why a sale on a server delivering the username and password is taken back: its panel gave none. */
    public const NO_CREDENTIALS = 'برای کلاینت نام کاربری و رمز نداد؛ دستورهای پنل را بررسی کنید.';

    /** The order whose delivery the calls to panels under way are for (delivering()); null outside one. */
    private ?Order $delivering = null;

    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly ServerHealth $health,
        private readonly ServerSelector $selector,
        private readonly ClientNaming $naming,
        private readonly RenewalSettings $renewal,
        private readonly CustomerExtras $extras,
        private readonly ServiceConfigs $configs,
        private readonly KeptGifts $gifts,
        private readonly KeptClients $clients,
        private readonly ShopReports $reports,
        private readonly Sleeper $sleeper,
        private readonly ConnectionInterface $db,
        private readonly ChangeFeed $feed,
        private readonly LoggerInterface $logger,
        /**
         * OrderService is resolved when needed (settle()), and so are the meter (meter()) and the customer's notices
         * (settleMove()): each works through this service, so injecting it would be a constructor loop.
         */
        private readonly ContainerInterface $container,
    ) {}

    /**
     * How long a change holds a service at a time: the panel's timeout for each request one call may make, plus a margin
     * — the slowest of the servers involved (a move's two). A holder that died lets go this long after its last call.
     * Grants hold their part on a server as long: a service's turn there is one call between two steps.
     */
    public static function holdSeconds(Server $server, Server ...$others): int
    {
        $timeout = max(array_map(static fn(Server $panel): int => PanelConnection::of($panel)->timeout, [$server, ...$others]));

        return $timeout * self::REQUESTS_A_CALL + self::HOLD_MARGIN;
    }

    /**
     * Create the client for a paid purchase and its service row — of its plan, on every inbound the plan sells on the
     * server chosen, or one the customer built (Order::package()), on every inbound its server sells —, named as
     * ClientNaming::forPurchase() says, or the pattern's next while its panel has a client by that name (named()). It is
     * made with the days, traffic and devices the order's gifts add (Order::givenPackage()), in the same call; what the
     * order keeps as delivered is what was paid for. `$complete` (the order's completion) runs in the transaction that
     * writes the row, with the owner's words for what the service was handed over without, if anything (handOver()); if that
     * transaction fails, the client is deleted from the panel again so a retry leaves nothing behind. A plan the wallet
     * pays as it is used («پرداخت به ازای مصرف») makes a metered service — no quota, no end, its price per GB kept —, its
     * client made switched off while its buyer's balance is at or below the line their shop stops at.
     *
     * The client is written down on the order before its panel is asked (KeptClients): a try after a process that died, or
     * whose panel never said what it did, looks there first (before()) and hands over the one it finds, else makes it under
     * the same name.
     *
     * @param \Closure(Subscription, string|null): void $complete
     * @throws NoServerAvailableException when it cannot be delivered now, or the panel gave no link its server delivers,
     *                                    or no configs where they are all it delivers (handOver())
     * @throws SaleUnsureException when a process died on it and a package may have been bought
     * @throws TermTooLongException when its term would end past the last day the shop keeps: no panel asked
     * @throws DeliveryTakenOverException when another process has the order: it is that one's to fulfil or fail
     * @throws ProviderException
     */
    public function provision(Order $order, \Closure $complete): Subscription
    {
        $buyer = (int) $order->user_id;
        self::keptNow($order);
        $made = $this->delivering($order, function () use ($order, $complete): Subscription {
            $kept = $this->clients->of($order);
            $on = $kept === null ? null : Server::query()->find($kept->server);
            $observed = now();
            $before = $kept === null || $on === null ? null : $this->before($order, $on, $kept);
            if ($kept !== null && $on !== null && $before instanceof ClientInfo) {
                $subscription = $this->handOver($on, $kept, $before, $observed, $order, $complete);
                $this->logger->info('Order {order}: its client {name} was on {server} already; handed over as subscription {id}', ['order' => $order->id, 'name' => $kept->name, 'server' => $on->name, 'id' => $subscription->id]);

                return $subscription;
            }

            $package = $order->package() ?? throw new \LogicException("Order #{$order->id} has nothing to provision.");
            $given = $order->givenPackage() ?? $package;
            // Its term starts at the first connection.
            $term = ServiceTerms::newTerm($given->hours);
            $plan = $order->plan;
            $user = $order->user;
            ['server' => $server, 'inbounds' => $inbounds] = $plan !== null
                ? $this->selector->resolve($plan, $order->server_id, paid: true)
                : $this->selector->builtOn($order->server ?? throw new \LogicException("Built order #{$order->id} has no server."), $given->bytes, paid: true);

            // «پرداخت به ازای مصرف»: metered from the start, its meter from the new client's reading (create()) — made
            // switched off, and why, while its buyer's balance is at the line their shop stops at, or the shop's agent's
            // traffic is used up (Meter::startsOff()), until it can pay.
            $metered = $plan?->isUsage() === true;
            $offFor = $metered ? $this->meter()->startsOff($user) : null;
            $off = $offFor !== null;
            if ($kept !== null && $before === false) {
                // The other client by the last try's name is the owner's to know on the order too.
                $complete = static fn(Subscription $subscription, ?string $shortfall) => $complete($subscription, trim(ProviderErrorPresenter::leftClient($kept->name) . ' ' . $shortfall));
            }
            $create = fn(string $name): Subscription => $this->create($server, $inbounds, $this->spec($user, $name, $given->bytes, $term, $given->ipLimit, !$off), [
                'user_id' => $user->id,
                'plan_id' => $plan?->id,
                'duration_hours' => $given->hours,
                // «تمدید خودکار» starts as the admin set it for new services, on a plan that can renew itself at all.
                'auto_renew' => !$metered && $plan !== null && $this->renewal->autoRenewByDefault() && $this->renewal->autoRenews($plan),
            ] + ($metered ? ['metered' => true, 'meter_gb_price' => $plan?->gbPrice(), 'meter_off_at' => $off ? Carbon::now() : null, 'meter_off_reason' => $offFor, 'meter_panel_off' => $off] : []), $order, $complete, [
                // What it delivers is kept: a prorated refund counts what is left of it, whatever its plan says later.
                'delivered_bytes' => $package->bytes,
                'delivered_hours' => $package->hours,
            ]);
            $onPanel = $this->hasClient($server);
            // The last try's name while it may still be made there: one more under another name could be a second.
            $name = $kept !== null && $before === null && $kept->server === $server->id && !self::keptAs($server, $kept->name)
                ? $kept->name
                : $this->naming->forPurchase($order, $server, $onPanel);
            $subscription = $this->named($name, $create, $onPanel, fn(): string => $this->naming->next($user, $server, takenOnPanel: true));

            $this->logger->info('Provisioned subscription {id} for user {user} on {server}', ['id' => $subscription->id, 'user' => $subscription->user_id, 'server' => $server->name]);

            return $subscription;
        });
        $this->namedFor($made, $buyer);

        return $made;
    }

    /**
     * A client made for `$buyer` whose account was merged into another meanwhile names who has it now: the merge relabels
     * the services it finds (AccountMerger), and this one was not there yet.
     */
    private function namedFor(Subscription $made, int $buyer): void
    {
        if ((int) $made->user_id !== $buyer) {
            $this->relabel($made);
        }
    }

    /**
     * What `$server`'s panel has of the client the last try of `$order` was making (`$kept`): the client, for this try to
     * hand over; null for none, or false for another client by its name, which the owner is told of. One made but switched
     * otherwise than asked is taken back, and counts as none, as makeOn() does. A panel that cannot be asked fails this try
     * too: the order waits, and what is kept with it. A package a process died on may have been bought: that is said to
     * support first, and only the next try — someone looked — asks the panel for it.
     *
     * @throws SaleUnsureException|NoServerAvailableException|ProviderException
     */
    private function before(Order $order, Server $server, KeptClient $kept): ClientInfo|false|null
    {
        if ($kept->package && !$kept->said) {
            $this->logger->warning('Order {order} was sent to {server} as client {name} by a process that died before it recorded the answer; it is not sent again', ['order' => $order->id, 'server' => $server->name, 'name' => $kept->name]);
            $this->tellLeft($server, $kept->name, $order);

            throw new SaleUnsureException(self::PACKAGE_MAYBE_BOUGHT, ProviderErrorPresenter::leftClient($kept->name, retried: true));
        }
        try {
            $client = $this->lookForKept($server, $kept);
        } catch (ProviderException $e) {
            $e->maybeLeft($kept->name, retried: true);
            if (!$kept->said) {
                $this->tellLeft($server, $kept->name, $order);
            }

            throw $kept->package ? new NoServerAvailableException(self::PACKAGE_MAYBE_BOUGHT, 0, $e) : $e;
        }
        if ($client === false) {
            $this->logger->warning('{server} has a client {name} other than the one order {order} was making; delete it there by hand if nobody uses it', ['server' => $server->name, 'name' => $kept->name, 'order' => $order->id]);
            $this->reports->clientMaybeLeft($server, $kept->name);

            return false;
        }
        if ($client !== null && $client->enabled !== $kept->enabled) {
            $failure = $this->withdraw($server, $kept->name, $order);

            return $failure === null ? null : throw $failure;
        }

        return $client;
    }

    /**
     * The client `$kept` says was about to be made, as its panel has it now: as it was asked for, nothing used. Null for
     * none, or one a service of the shop is by already; false for another client by that name.
     *
     * @throws ProviderException when the panel cannot say
     */
    private function lookForKept(Server $server, KeptClient $kept): ClientInfo|false|null
    {
        if (self::keptAs($server, $kept->name)) {
            return null;
        }
        try {
            $client = $this->clientBy($server, $kept->name);
        } catch (PanelApiException $e) {
            // Another admin's: not the shop's own. Said by a panel that takes one name once; one selling packages may not.
            if (!$kept->package && $e->hidesAnothersClient()) {
                return false;
            }

            throw $e;
        }
        if ($client === null) {
            return null;
        }
        $spec = self::sentSpec($kept->name, $kept->terms, $kept->enabled);

        return $client->usedBytes() === 0 && $this->asAsked($server, $client, $spec, Carbon::createFromTimestamp($kept->sentAt)) ? $client : false;
    }

    /** Whether a service of any shop is by that name on the server's panel. */
    private static function keptAs(Server $server, string $name): bool
    {
        return Subscription::acrossShops()->whereIn('server_id', $server->ofItsPanel())->where('remote_name', $name)->exists();
    }

    /**
     * Whether a client is the one asked for as `$spec` at `$sentAt`, its switch aside: its quota (tookQuota()), its term
     * (tookTerm()), nothing used. A panel that sells packages sets a client's terms itself: one by the name is the one.
     */
    private function asAsked(Server $server, ClientInfo $client, ClientSpec $spec, Carbon $sentAt): bool
    {
        $panel = $this->providers->capabilities($server);

        return $panel->packages || (self::tookQuota($client->totalBytes, $spec->totalBytes, $panel) && $client->usedBytes() === 0 && self::tookTerm($client->expiry, $spec->expiry, $sentAt, $panel));
    }

    /** The owner told of a client a sale's or a test's panel may have been left with, and that written down with it. */
    private function tellLeft(Server $server, string $name, Order|TestAccount $for): void
    {
        $this->reports->clientMaybeLeft($server, $name, retried: $for instanceof Order);
        $this->clients->said($for);
    }

    /**
     * Take off its panel a client made for a free test whose process died, or whose panel never said that it made it
     * (KeptGifts::keepTest()): no service came of it. Nothing while the panel is left alone or does not answer — a later
     * run asks again, the owner told once. A client by its name that is another's stays, and the owner is told.
     */
    public function dropUnmadeTest(KeptGift $test): void
    {
        $kept = KeptClient::of($test->values);
        $server = Server::query()->find($kept->server);
        if ($server?->isBackingOff() === true) {
            return;
        }
        if ($server !== null) {
            try {
                $client = $this->lookForKept($server, $kept);
                if ($client === false) {
                    $this->reports->clientMaybeLeft($server, $kept->name);
                } elseif ($client !== null) {
                    if ($this->gifts->test($test->id) === null) {
                        // Another run settled it while the panel was asked: a client by the name now is somebody else's.
                        return;
                    }
                    if ($this->removeLeftover($server, $kept->name, null)) {
                        $this->logger->info('Removed client {name} of a test account that was never recorded from {server}', ['name' => $kept->name, 'server' => $server->name]);
                    }
                }
            } catch (ProviderException $e) {
                $this->logger->warning('Client {name} of a test account that was never recorded is still to be looked for on {server}: {message}', ['name' => $kept->name, 'server' => $server->name, 'message' => $e->getMessage()]);
                if (!$kept->said) {
                    $this->reports->clientMaybeLeft($server, $kept->name);
                    $this->gifts->note($test, ['said' => true]);
                }

                return;
            }
        }
        $this->gifts->forget($test);
    }

    /**
     * Make a new client named `$name` through `$create` — and, while its panel refuses it for a client there by that name
     * already (`$onPanel`, asked only then), under `$next`'s name instead, NAME_TRIES names in all: the shop knows the
     * names of the services it keeps (ClientNaming skips those), not of a client made on the panel by hand, nor of
     * another order's asking the same name delivered at the same moment. A buyer's own name, and the name a moved
     * service keeps, give way to the pattern so. `$next` tells the naming that the panel said so (ClientNaming::next()'s
     * `$takenOnPanel`), so many sales at once of names cut alike get a number each, never one name in step. A conflict
     * (HTTP 409, "User already exists": the Marzban family's) is a taken name without a look — which could not say more,
     * and on PasarGuard 5 finds nothing: an admin limited to its own users gets a 404 for another admin's.
     *
     * @template T
     * @param \Closure(string): T $create
     * @param \Closure(string): bool $onPanel
     * @param \Closure(): string $next The name to try after one the panel refused as taken
     * @return T
     * @throws PanelApiException when the panel refuses it for another reason, or the names run out
     * @throws NoServerAvailableException|ProviderException|ServiceBusyException
     */
    private function named(string $name, \Closure $create, \Closure $onPanel, \Closure $next): mixed
    {
        for ($try = 1; ; $try++) {
            try {
                return $create($name);
            } catch (PanelApiException $e) {
                // One that failed after the panel took it (the read of it after) refused no name: the client is there.
                if ($try >= self::NAME_TRIES || $e->mayHaveBeenDone() || !($e->httpStatus === self::CONFLICT || $onPanel($name))) {
                    throw $e;
                }
                $this->logger->info('Client name {name} is taken on its panel by a client the shop does not keep; the next is tried', ['name' => $name]);
                $name = $next();
            }
        }
    }

    /** @return \Closure(string): bool Whether the server's panel has a client by that name (taken()). */
    private function hasClient(Server $server): \Closure
    {
        return fn(string $name): bool => $this->onPanel($server, static fn(ProviderInterface $panel): bool => self::taken($panel, $name));
    }

    /**
     * Whether the panel has a client named `$name` (one findClient()) — one it refuses to show as another admin's user, on
     * a panel where the shop's admin sees only its own (PanelApiException::hidesAnothersClient()), is there too: the name
     * is taken all the same. A refusal for a permission the admin lacks is no answer: it fails the call.
     *
     * @throws ProviderException
     */
    private static function taken(ProviderInterface $panel, string $name): bool
    {
        try {
            return $panel->findClient($name) !== null;
        } catch (PanelApiException $e) {
            if ($e->hidesAnothersClient()) {
                return true;
            }

            throw $e;
        }
    }

    /**
     * Create a free test account's client — on every inbound the server sells, named by the test pattern (named()) — and
     * its row: no plan, marked a test, its term as the server's test terms say (from the first connection, or from now).
     * `$issued` runs in the transaction that writes the row, `$claim` read afresh when that is tried again; if that
     * transaction fails, the client is deleted from the panel again. One a process died on is taken off its panel by the
     * clean-up (dropUnmadeTest()).
     *
     * @param Collection<int, ServerInbound> $inbounds
     * @param \Closure(Subscription): void $issued
     * @throws NoServerAvailableException when the panel serves no subscription links, or gave no link its server
     *                                    delivers, or no configs where they are all it delivers (handOver())
     * @throws ProviderException
     */
    public function provisionTest(User $user, Server $server, Collection $inbounds, TestTerms $terms, TestAccount $claim, \Closure $issued): Subscription
    {
        $next = fn(bool $taken): string => $this->naming->next($user, $server, test: true, takenOnPanel: $taken);
        $create = fn(string $name): Subscription => $this->create($server, $inbounds, $this->spec($user, $name, $terms->bytes, $terms->expiry(), 0), ['user_id' => $user->id, 'is_test' => true, 'duration_hours' => $terms->hours], $claim, $issued);
        $subscription = $this->named($next(false), $create, $this->hasClient($server), static fn(): string => $next(true));

        $this->logger->info('Made test account {id} for user {user} on {server}', ['id' => $subscription->id, 'user' => $subscription->user_id, 'server' => $server->name]);
        $this->namedFor($subscription, $user->id);

        return $subscription;
    }

    /**
     * The client a link the customer sent is for on the server's panel (ProviderInterface::findClientByLink()), the
     * contact recorded on the server; null when the panel has none.
     *
     * @throws ProviderException
     */
    public function findByLink(Server $server, ClientLink $link): ?ClientInfo
    {
        return $this->onPanel($server, static fn(ProviderInterface $panel): ?ClientInfo => $panel->findClientByLink($link));
    }

    /**
     * Delete a client a move left behind on the server's panel (move()'s leave(), ServerMigrations) — unless a service of
     * any shop is by that name on a server of that panel now (moved back there, or made under the name since): it is that
     * service's then, and stays. The service the client was (`$of`, while it lasts) is held meanwhile, so a move of it back
     * there cannot come between the look and the delete; while another change holds it, or took it from a call that
     * stalled, nothing is done (ServiceBusyException, at once: a client left behind can wait). A move of it cut short is
     * finished first (settleMove()): the client it was making is the service's, no longer one left behind. True when the
     * panel no longer has the client (gone already counts); false when a service keeps it.
     *
     * @throws ProviderException|ServiceBusyException
     */
    public function removeLeftover(Server $server, string $name, ?Subscription $of): bool
    {
        $lease = $of !== null ? Lease::take($of, self::holdSeconds($of->server, $server, ...self::movingTo($of))) : null;
        if ($of !== null && $lease === null) {
            throw new ServiceBusyException();
        }

        try {
            if ($of !== null && $lease !== null) {
                $this->settleMove($of, $lease);
            }
            if (Subscription::acrossShops()->whereIn('server_id', $server->ofItsPanel())->where('remote_name', $name)->where('status', '!=', SubscriptionStatus::Deleted->value)->exists()) {
                return false;
            }
            if ($lease !== null) {
                // After the look: the service of a hold lost meanwhile may be back there by now.
                $this->stillHeld($lease);
            }
            try {
                $this->onPanel($server, static fn(ProviderInterface $panel) => $panel->deleteClient($name));
            } catch (NotFoundException) {
                // Gone from the panel already.
            }

            return true;
        } finally {
            $lease?->release();
        }
    }

    /**
     * Keep a client the shop did not make as the customer's service — one they claimed by its link (ServiceClaims): its
     * row as the panel answered (`$client`, asked at `$observedAt`) through values() — its link the panel's, none from a
     * panel that serves none (whether its server may do without is the caller's: a server delivering configs) —, its
     * configs not read here (ServiceClaims reads them once it is claimed; an import leaves them to the customer's first
     * look) but its username and password kept as read (ServiceCredentials), marked claimed, the customer's as any new
     * owner's (newOwner()), its IP limit the panel's, and no plan unless `$carried` brings one (a stale record of the
     * customer's: its plan and «تمدید خودکار»; an import of another bot's service: its plan, with `claimed_at` null — one
     * sold from that plan, no claim).
     * - Ended by time or traffic, it comes ended, to renew — whether or not the panel switched it off (3x-ui switches a
     *   client off by itself once it is used up) —, and its removal (ServiceCleanup) counts from the claim, not from an
     *   end long past.
     * - Switched off on the panel while it still runs, it is kept switched off, as support's switch says.
     * - A deadline still ahead is its term, counted from now: the hours left to it. When its clock started the panel
     *   does not say: `starts_at` stays unknown (null), never the claim.
     * `$claimed` runs in the transaction that writes the row; a client the shop keeps already fails on the row's unique key.
     *
     * @param \Closure(Subscription): void $claimed
     * @param array{plan_id?: int|null, auto_renew?: bool, is_test?: bool, label?: string|null, claimed_at?: null} $carried
     * @throws UniqueConstraintViolationException when the shop keeps the client already
     */
    public function adopt(User $user, Server $server, ClientInfo $client, Carbon $observedAt, \Closure $claimed, array $carried = []): Subscription
    {
        $link = $client->subscriptionUrl;
        $deadline = $client->expiry->deadline();
        $hoursLeft = $deadline !== null && $deadline->getTimestamp() > $observedAt->getTimestamp() ? (int) ceil(($deadline->getTimestamp() - $observedAt->getTimestamp()) / ServiceTerms::HOUR) : 0;

        $subscription = $this->db->transaction(function () use ($user, $server, $client, $link, $observedAt, $claimed, $carried, $hoursLeft): Subscription {
            $subscription = new Subscription($carried + self::newOwner($user) + [
                'server_id' => $server->id,
                'remote_name' => $client->name,
                'subscription_url' => $link,
                'status' => SubscriptionStatus::Active,
                'ip_limit' => $client->ipLimit ?? 0,
                'duration_hours' => $hoursLeft,
                'claimed_at' => $observedAt,
                // What endedAt() keeps for one that comes ended.
                'ended_at' => $observedAt,
            ]);
            $values = ['starts_at' => null] + $this->values($subscription, $client, $observedAt);
            if (!$client->enabled && $values['status'] === SubscriptionStatus::Active) {
                $values = ['status' => SubscriptionStatus::Disabled, 'disabled_at' => $observedAt] + $values;
            }
            $subscription->fill($values);
            ServiceCredentials::keep($subscription, $client->credentials);
            $subscription->save();
            $claimed($subscription);

            return $subscription;
        });

        $this->logger->info('User {user} claimed client {name} on {server} as subscription {id}', ['user' => $user->id, 'name' => $client->name, 'server' => $server->name, 'id' => $subscription->id]);

        return $subscription;
    }

    /**
     * Apply the renewal order's package — its plan's with the days, traffic and devices its gifts add
     * (Order::givenPackage()), or the one it was built with — to its service by the order's method
     * (ServiceTerms::renewal()), from what the panel says right now — the traffic left and the deadline are the panel's.
     * A renewal counts the period in use and the one it buys: the renewals ahead of it — delivered, their period not
     * begun (CustomerRenewal::ahead()) — are replaced first, as TakeBacks::renewed() works them out, in the same change: one panel
     * write, and in its transaction each marked taken back and replaced by this order (`replaced_by`; their money stays
     * the shop's), with what they hand on. Only those its checkout showed (`replaces_seen`): with another one ahead
     * (delivered after the checkout was drawn) nothing is renewed — RenewalAheadUnseenException, no panel written, for
     * OrderService to put its payment in the wallet. What it gives is kept on the order (ServiceTerms::given()) in the
     * transaction that writes the row, with `$complete` — and, for a prorated refund, what it delivered, what the traffic
     * count it ended (a reset) had used, the plan it replaced (`plan_was`, a renewal onto another plan) and on the row a
     * service that had ended brought back (revived()); `$complete` is told what each order replaced gives back to an agent's
     * pool (TakeBacks::dropped()). The whole change is kept on the order before its panel is asked (`sending`): a delivery resumed
     * after the panel took it — the transaction that would record it never committed (a crash, a database gone) — finds
     * the panel holding it (took()) and records it as kept, never working it out again from what the panel answers; one
     * whose panel has its terms but left the client off sends those same terms again, switched on, and records them so
     * (landKept()) — worked out on top of themselves, they would be given twice —; one whose panel does not hold it works
     * it out afresh — from the counters a try that only reset them had (uncounted()).
     * One the panel refused is marked so (`refused`): not looked for, its gifts judged again (Rewards\Services\OrderGifts).
     * Its own read never moves the queued period with a deadline the panel moved (the change it is resuming, maybe). In
     * an agent's shop it is refused before the panel is asked when the pool would end below nothing (poolHolds()). A
     * service handed to another customer since the order was claimed for delivery gets nothing: a transfer holds the
     * service as this does (ServiceTransfers::transfer()), so the owner read under the hold stands. One support
     * switched off since fails with the reason, as an extra does (addExtra()) — renewed, it would run again —, no panel
     * asked: support refunds it, or retries once it is on — one the panel has already is delivered as the service is
     * switched on, and only then refunded (RefundedDeliveries::HELD_OFF); so does a metered one (MeteredGates::RENEWAL:
     * no term nor quota to renew), and a package with a traffic limit on a panel that holds no client to one
     * (ServerSelector::NO_QUOTA_RENEWAL) — there the panel is asked first only for what a try before this one may have
     * left on it, which is recorded whatever could be sold there now. One a rescue took off a panel that may have had it
     * asks a person first (askFirst()). One frozen with its server gets what was paid for and stays off (frozenFrom()). On a
     * panel that sells packages the package is bought again instead (renewPackage()).
     *
     * @param \Closure(Subscription, array<int, int>): void $complete
     * @throws NotFoundException when the panel no longer has the client: there is nothing to renew
     * @throws RenewalUnavailableException|ServiceChangedHandsException|TermTooLongException|NoServerAvailableException
     * @throws RenewalAheadUnseenException|TrafficShortException
     * @throws ProviderException|ServiceBusyException
     */
    public function renew(Order $order, \Closure $complete): Subscription
    {
        $subscription = $order->subscription ?? throw new \LogicException("Renewal order #{$order->id} has no subscription.");

        return $this->delivering($order, fn(): Subscription => $this->holding($subscription, function (Lease $lease) use ($order, $subscription, $complete): Subscription {
            self::keptNow($order);
            self::stillTheirs($order, $subscription);
            if ($subscription->status === SubscriptionStatus::Disabled) {
                throw new RenewalUnavailableException(CustomerExtras::NOT_RUNNING);
            }
            // A service the wallet pays as it is used has no term nor quota to renew: its doors refuse it, and so does this.
            if ($subscription->isMetered()) {
                throw new RenewalUnavailableException(MeteredGates::RENEWAL);
            }
            if ($this->providers->sellsPackages($subscription->server)) {
                return $this->renewPackage($order, $subscription, $lease, $complete);
            }
            self::askFirst($order, RenewalUnavailableException::class);
            $package = $order->package() ?? $subscription->plan?->package() ?? throw new \LogicException("Renewal order #{$order->id} has nothing to give.");
            // With its gifts: what the service gets, and what its refund takes back; what was paid for is the package alone.
            $gives = $order->givenPackage() ?? $package;
            // Its doors offer no such plan (ServerSelector::renewalProblem()): one paid for before is refused — no panel asked,
            // but for what a try before this one may have there.
            $unheld = $gives->bytes > 0 && !$this->providers->holdsQuota($subscription->server);
            if ($unheld && !self::maybeSent($order->sending)) {
                throw new RenewalUnavailableException(ServerSelector::NO_QUOTA_RENEWAL);
            }
            // Ended as the row knew it before the panel is read: a retry after a half-applied try reads counters reset.
            $over = $subscription->hasEnded();
            $client = $this->readClient($subscription, $lease, queueStays: true);
            $at = now();
            $kept = $order->sending;
            if ($kept !== null) {
                if ($this->landKept($order, $subscription, $client, $lease, $kept, $complete)) {
                    return $subscription;
                }
                if ($unheld) {
                    throw new RenewalUnavailableException(ServerSelector::NO_QUOTA_RENEWAL);
                }
                self::uncounted($subscription, $client, $kept);
            }
            // What is ahead as the hold finds it: never one its customer was not shown.
            $ahead = CustomerRenewal::ahead($subscription);
            if (array_diff($ahead->modelKeys(), $order->replaces_seen ?? []) !== []) {
                throw new RenewalAheadUnseenException();
            }

            [$terms, $base, $dropped, $handed, $unused] = TakeBacks::renewed($subscription, $ahead, $gives, $this->renewal->carriesTraffic(), $order->renewal_method ?? RenewalMethod::Extend);
            self::poolHolds($order, $unused);
            // What it gives — less than nothing for a reset that replaced more — is kept on the order with its completion,
            // and what a package without a term or a quota replaced: its refund undoes exactly that. What it delivered, too
            // (its package as it is now): a prorated refund counts what is left of it; and what the traffic count it
            // ends afresh had used, which its refund puts back. All of it from the row as the replaced renewals leave it.
            $given = $terms->given($base) + [
                'gave_plan' => $base->plan_id === null && $order->plan_id !== null,
                'plan_was' => TakeBacks::planReplaced($base, $order->plan_id),
                'delivered_bytes' => $package->bytes,
                'delivered_hours' => $package->hours,
                'used_before_bytes' => $terms->restartsTraffic && $terms->resetCounters ? self::countUsed($base) : null,
            ];
            // What the replaced renewals change besides — but the plan, when this one sets it (auto-renewal follows it).
            $own = ($order->plan_id !== null ? ['plan_id' => $order->plan_id] : []) + (self::frozenFrom($subscription, $at) ?: ['status' => SubscriptionStatus::Active, 'disabled_at' => null])
                + self::priorUsed($base, $terms, $gives->bytes) + self::revived($base, $terms->restartsTraffic, $over)
                + ($order->plan_id !== null ? array_diff_key($dropped, ['plan_id' => true, 'auto_renew' => true]) : $dropped);
            // When the limit last went back to a package's, as they leave it — unless this one puts it back now.
            $columns = $terms->columns() + ($ahead->isEmpty() ? [] : ['ip_limit_reset_at' => $base->ip_limit_reset_at]);
            // Renewed, it runs: its client switched on — but for one frozen, which runs once its server's services do.
            $this->sendKept($order, $subscription, $terms, $lease, $own + $columns, $given, enabled: !$subscription->isFrozen(), complete: $complete, besides: [
                'replaces' => $ahead->modelKeys(),
                'handed' => TakeBacks::handed($handed),
                'unused' => $unused,
            ]);

            return $subscription;
        }));
    }

    /**
     * Refuse the renewal `$order` before its panel is asked when, in an agent's shop, its pool would end below nothing:
     * its draw counted on what the renewals it replaces give back as the row last had them (TakeBacks::freed(),
     * OrderService), and what they give back by the panel's numbers just read (`$unused`) is less.
     *
     * @param array<int, int> $unused
     * @throws TrafficShortException
     */
    private static function poolHolds(Order $order, array $unused): void
    {
        $bot = $order->shop();
        $balance = $bot->isMain() ? 0 : $bot->trafficBalance() + array_sum($unused);
        if ($balance < 0) {
            $bytes = TrafficPool::bytesFor($order);
            throw new TrafficShortException(Bot::trafficRefusal($bytes, $balance + $bytes) ?? TrafficShortException::UNLIMITED);
        }
    }

    /**
     * A try before this one that reset the panel's counters for a reset of the traffic and stopped before its terms were
     * sent (`$kept` says what the counters were then): the row goes back to the count it had then — the counters as kept,
     * and what it had used before them —, so the renewal is worked out on the traffic the customer truly had left, not
     * on a count the half-made try emptied. Nothing when that try reset nothing, or the counters are no lower now.
     *
     * @param array<string, mixed> $kept
     */
    private static function uncounted(Subscription $subscription, ClientInfo $client, array $kept): void
    {
        if (!self::countedAfresh($client, $kept)) {
            return;
        }
        $was = $kept['counters'];
        $subscription->forceFill(['upload_bytes' => $was['upload_bytes'], 'download_bytes' => $was['download_bytes'], 'prior_used_bytes' => $was['prior_used_bytes']]);
    }

    /**
     * Whether the counters the kept change (`$kept`) was to reset were: the client's at nothing, or below what they were as
     * it was worked out.
     *
     * @param array<string, mixed> $kept
     */
    private static function countedAfresh(ClientInfo $client, array $kept): bool
    {
        $was = $kept['counters'] ?? null;

        return is_array($was) && ($kept['terms']['reset'] ?? false)
            && ($client->usedBytes() === 0 || $client->usedBytes() < $was['upload_bytes'] + $was['download_bytes']);
    }

    /**
     * Send the change `$order` makes of its held service — a renewal, an extra, a refund's take-back —, kept on the order
     * first (keep()), and record the panel's answer with what the change writes on the order (landed()). A delivery that
     * certainly changed nothing — refused, or stopped before its call — is marked so (`refused`), written with the order's
     * failure by the process that still has it (OrderService::failed()): never looked for on the panel (maybeSent()).
     *
     * @param array<string, mixed> $row What the change decides itself on the service's row
     * @param array<string, mixed> $given What it writes on its order
     * @param (\Closure(Subscription, array<int, int>): void)|null $complete
     * @param array{replaces?: list<int>, handed?: array<int, array<string, mixed>>, unused?: array<int, int>} $besides
     * @throws ProviderException|ServiceBusyException
     */
    private function sendKept(Order $order, Subscription $subscription, ServiceTerms $terms, Lease $lease, array $row, array $given, bool $enabled, ?\Closure $complete = null, array $besides = []): void
    {
        $sending = $this->keep($order, $subscription, $terms, $lease, $row, $given, $besides);
        try {
            $this->applyTerms($subscription, $terms, $lease, $row, $enabled, order: $order, complete: static function (Subscription $changed) use ($order, $sending, $complete): void {
                self::landed($order, $sending, $changed, $complete);
            });
        } catch (ProviderException|ServiceBusyException $e) {
            if ($this->delivering?->id === $order->id && ($e instanceof ServiceBusyException || !$e->mayHaveBeenDone())) {
                $order->forceFill(['sending' => $sending + ['refused' => true]]);
            }
            throw $e;
        }
    }

    /**
     * Keep on the order the change about to be sent for it (`sending`), committed before the panel is asked: the terms,
     * what it writes on the service and on the order, the orders it replaces, what it hands on to others and gives back to
     * an agent's pool (`$besides`), and the counters it was worked out on — as kept() writes them. What is recorded once
     * the panel answers (sendKept()), what a try after the panel took it records as it was (recordKept()), and what one
     * after a try that only reset the counters goes back to (uncounted()).
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $given
     * @param array{replaces?: list<int>, handed?: array<int, array<string, mixed>>, unused?: array<int, int>} $besides
     * @return array<string, mixed>
     * @throws DeliveryTakenOverException|ServiceBusyException
     */
    private function keep(Order $order, Subscription $subscription, ServiceTerms $terms, Lease $lease, array $row, array $given, array $besides): array
    {
        $sending = $this->sending($subscription, $terms, $row) + ['given' => self::kept($given)] + $besides + ['replaces' => [], 'handed' => [], 'unused' => []];
        $this->mark($order, $sending, $lease);

        return $sending;
    }

    /**
     * Keep on `$order` what is about to be sent for it (`sending`), while it is this process's to send: a delivery's as
     * markDelivery() says, a refund's while its service is still held.
     *
     * @param array<string, mixed> $sending
     * @throws DeliveryTakenOverException|ServiceBusyException
     */
    private function mark(Order $order, array $sending, Lease $lease): void
    {
        if ($this->delivering?->id !== $order->id) {
            $this->stillHeld($lease);
            $this->feed->quietly(static fn(): bool => $order->forceFill(['sending' => $sending])->save());

            return;
        }
        $this->markDelivery($order, $sending);
    }

    /**
     * Keep on the order this process delivers what is about to be sent for it, in the one statement that asks whether it is
     * still as this delivery last wrote it (touch()): one asleep past its time would write over what the process that took
     * its order is sending, and one that took it from a process only slow would send again what that one just delivered.
     *
     * @param array<string, mixed> $sending
     * @throws DeliveryTakenOverException
     */
    private function markDelivery(Order $order, array $sending): void
    {
        $written = $order->getRawOriginal($order->getUpdatedAtColumn());
        if (!$this->touch($order, $written, ['sending' => $order->forceFill(['sending' => $sending])->getAttributes()['sending']])) {
            throw new DeliveryTakenOverException($order->id);
        }
    }

    /**
     * A change about to be sent, as it is kept before its panel is asked — on its order (keep()), or as a gift
     * (KeptGifts) —: the terms, what it writes on the service, the counters it was worked out on, and whether the panel
     * would show the client no otherwise for them (`same`, holds()).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function sending(Subscription $subscription, ServiceTerms $terms, array $row): array
    {
        $panel = $this->providers->capabilities($subscription->server);

        return [
            'same' => self::tookQuota($subscription->traffic_limit_bytes, $terms->totalBytes, $panel)
                && (!$panel->ipLimit || $panel->devicesHeld($terms->ipLimit) === $panel->devicesHeld($subscription->ip_limit))
                && self::tookTerm(ServiceTerms::expiryOf($subscription), $terms->expiry, Carbon::now(), $panel),
            'sent_at' => Carbon::now()->getTimestamp(),
            'terms' => self::keptTerms($terms->totalBytes, $terms->expiry, $terms->ipLimit) + ['reset' => $terms->resetCounters],
            'counters' => ['upload_bytes' => $subscription->upload_bytes, 'download_bytes' => $subscription->download_bytes, 'prior_used_bytes' => $subscription->prior_used_bytes],
            'row' => self::kept($row),
        ];
    }

    /**
     * Whether what an order kept (`sending`) may be on the panel without the shop knowing: a change's terms — not the mark
     * of a package's purchase, which cannot be looked for (bought()) —, neither certainly not made (sendKept()) nor passed
     * by a later change (passOver()): the same amount found there would be the later one's.
     *
     * @param array<string, mixed>|null $kept
     */
    private static function maybeSent(?array $kept): bool
    {
        return isset($kept['terms']) && !isset($kept['refused']) && !isset($kept['passed']);
    }

    /**
     * What `$order` keeps (`sending`) as it is now that its delivery has it, and its service: while this process waited for
     * either, another change may have passed over what it kept, a move let go of it, or another try kept something else.
     */
    private static function keptNow(Order $order): void
    {
        $sending = $order->newModelQuery()->whereKey($order->id)->toBase()->value('sending');
        $order->setRawAttributes(['sending' => $sending] + $order->getAttributes())->syncOriginalAttribute('sending');
    }

    /**
     * Whether the panel holds the change the order kept before it was sent (keep()): its terms (hasTerms()), and for a
     * renewal, which sets the service running, its client on — or off by itself, used up since (usedUp()), or frozen with
     * its server. Whether an extra's or a take-back's is on is no part of what is looked for: support may have switched it
     * since, and its terms alone tell. A renewal's terms there with the client off are not held, nor to be worked out
     * again: leftOff(), which is asked first.
     *
     * @param array<string, mixed> $kept
     */
    private function holds(Subscription $subscription, ClientInfo $client, array $kept): bool
    {
        return $this->hasTerms($subscription, $client, $kept)
            && (!isset($kept['row']['status']) || $client->enabled || $subscription->isFrozen() || self::usedUp($client, Carbon::now()));
    }

    /**
     * Whether the panel took the terms of a renewal, an extra or a gift kept before it was sent (hasTerms()) but not the
     * switch sent with them: its client is off, though the service is to run (Subscription::runs()) and nothing of it is
     * used up (usedUp(): one the panel switched off by itself since is as it was to be) — or its term went by unused
     * (lapsedUnused()).
     *
     * @param array<string, mixed> $kept
     */
    private function leftOff(Subscription $subscription, ClientInfo $client, array $kept): bool
    {
        return !$client->enabled && $subscription->runs() && (!self::usedUp($client, Carbon::now()) || self::lapsedUnused($client, $kept))
            && $this->hasTerms($subscription, $client, $kept);
    }

    /**
     * Whether the kept term was to start with its use, and went by — on a panel that starts one as it is given — with not
     * a byte moved since the change was worked out: a client left off, whose customer never had it. A client that was on
     * and whose customer never connected in all of that term looks the same, and gets it once more. A term kept as an end
     * date (a running service's) is never taken for one left off once it is past: sent again it would give nothing.
     *
     * @param array<string, mixed> $kept
     */
    private static function lapsedUnused(ClientInfo $client, array $kept): bool
    {
        $was = $kept['counters'] ?? null;
        if (!is_array($was) || ($kept['terms']['pending'] ?? null) === null || self::outOfTraffic($client)) {
            return false;
        }

        return $client->usedBytes() === (($kept['terms']['reset'] ?? false) ? 0 : $was['upload_bytes'] + $was['download_bytes']);
    }

    /**
     * Whether the client has the terms of a change kept before it was sent (keep()), on or off: as sent then (took()).
     * Terms the client had before the change (`same`: the traffic reset of a service that never ends, its quota the same
     * again) tell nothing: then only counters started afresh do, and a change that resets none counts as not there — sent
     * again, it adds nothing.
     *
     * @param array<string, mixed>|null $kept
     */
    private function hasTerms(Subscription $subscription, ClientInfo $client, ?array $kept): bool
    {
        if ($kept === null || !self::maybeSent($kept) || (($kept['same'] ?? false) && !self::countedAfresh($client, $kept))) {
            return false;
        }
        $spec = self::sentSpec($subscription->remote_name, $kept['terms'], $client->enabled);

        return self::took($client, $spec, Carbon::createFromTimestamp($kept['sent_at']), $this->providers->capabilities($subscription->server));
    }

    /**
     * Whether the panel has what `$order`, whose delivery is under way, buys — sent by a try before this one and never
     * recorded: the terms of a renewal or an extra of its service, its client on or left off (hasTerms()), a purchase's
     * client (before(), which tells the owner of one it cannot be sure of). Its look alone: the delivery records it, or
     * switches the client on first (landKept()).
     *
     * @throws SaleUnsureException|NoServerAvailableException|ProviderException|ServiceBusyException nobody can say now
     * @throws ModelNotFoundException when the service is gone
     */
    public function hasAlready(Order $order): bool
    {
        self::keptNow($order);
        $made = $this->clients->of($order);
        $server = $made === null ? null : Server::query()->find($made->server);
        if ($made !== null && $server !== null) {
            return $this->delivering($order, fn(): bool => $this->before($order, $server, $made) instanceof ClientInfo);
        }
        $subscription = $order->subscription;
        if ($subscription === null || !self::maybeSent($order->sending)) {
            return false;
        }

        return $this->delivering($order, fn(): bool => $this->holding($subscription, function (Lease $lease) use ($order, $subscription): bool {
            self::keptNow($order);
            $client = $this->read($subscription, $lease, queueStays: true);

            return $client !== null && $this->hasTerms($subscription, $client, $order->sending);
        }));
    }

    /**
     * Whether the panel has the terms of a renewal or an extra whose delivery failed (hasTerms(), its client on or left
     * off), for whoever is about to give its money back: asked now, nothing delivered nor sent. False for an order that
     * kept nothing its panel may have, for a service gone, and for one another customer has: its retry delivers nothing.
     *
     * @throws ProviderException|ServiceBusyException nobody can say now
     */
    public function hasUndelivered(Order $order): bool
    {
        self::keptNow($order);
        $subscription = $order->subscription;
        if ($subscription === null || !self::maybeSent($order->sending)) {
            return false;
        }
        try {
            // Settling what is kept would deliver this very order.
            return $this->holding($subscription, function (Lease $lease) use ($order, $subscription): bool {
                self::keptNow($order);
                self::stillTheirs($order, $subscription);
                $client = $this->read($subscription, $lease, queueStays: true);

                return $client !== null && $this->hasTerms($subscription, $client, $order->sending);
            }, asks: false);
        } catch (ModelNotFoundException|ServiceChangedHandsException) {
            return false;
        }
    }

    /**
     * Whether `$order` is a renewal or an extra whose service a rescue took off a panel that may have had it, and that no
     * person was asked about yet (forgetPending(), askFirst()): what it buys may have come along with the service.
     */
    public static function maybeCameAlong(Order $order): bool
    {
        return isset($order->sending['rescued']);
    }

    /**
     * What a client is sent, as it is kept beforehand: a change's (sending()), or a new client's (KeptClient).
     *
     * @return array{total_bytes: int, deadline: int|null, pending: int|null, ip_limit: int}
     */
    private static function keptTerms(int $bytes, Expiry $expiry, int $ipLimit): array
    {
        return ['total_bytes' => $bytes, 'deadline' => $expiry->deadline()?->getTimestamp(), 'pending' => $expiry->pendingSeconds(), 'ip_limit' => $ipLimit];
    }

    /**
     * The client keptTerms() says was sent, to weigh what its panel has against: whose it is aside, which is not compared.
     *
     * @param array<string, mixed> $terms
     */
    private static function sentSpec(string $name, array $terms, bool $enabled): ClientSpec
    {
        $expiry = match (true) {
            $terms['deadline'] !== null => Expiry::at(new \DateTimeImmutable('@' . $terms['deadline'])),
            $terms['pending'] !== null => Expiry::afterFirstUse($terms['pending']),
            default => Expiry::never(),
        };

        return new ClientSpec($name, $terms['total_bytes'], $expiry, $terms['ip_limit'], enabled: $enabled);
    }

    /**
     * Finish the renewal or the extra `$order` kept (keep()) when its panel has it from a try before this one: recorded as
     * kept (recordKept()) — one whose terms are there with the client left off (leftOff()) once they were sent again
     * (sendAgain()). False, nothing sent or recorded, when the panel does not have it: it is to be worked out afresh.
     *
     * @param array<string, mixed> $kept
     * @param \Closure(Subscription, array<int, int>): void $complete
     * @throws ProviderException|ServiceBusyException
     */
    private function landKept(Order $order, Subscription $subscription, ClientInfo $client, Lease $lease, array $kept, \Closure $complete): bool
    {
        // Asked first: of an extra, holds() says yes with its client off too.
        if ($this->leftOff($subscription, $client, $kept)) {
            $client = $this->sendAgain($order, $subscription, $lease, $kept);
        } elseif ($this->holds($subscription, $client, $kept)) {
            $this->foundMade($order, $subscription);
        } else {
            return false;
        }
        $this->recordKept($order, $subscription, $client, $lease, $kept, $complete);

        return true;
    }

    /**
     * Send the terms an order or a gift (`$for`) kept once more, just as they were kept, the client switched on: the
     * panel's answer. Its counters are left alone — a reset came before the terms the panel has. What others kept of the
     * service is passed over first, as before any terms sent (passOver()): with the client on, a change never sent could
     * look made. What is kept stays whatever becomes of this, a refusal too: marked refused (sendKept()), an order's next
     * try would work the change out on top of the terms the panel has.
     *
     * @param array<string, mixed> $kept
     * @throws ProviderException|ServiceBusyException
     */
    private function sendAgain(Order|KeptGift $for, Subscription $subscription, Lease $lease, array $kept): ClientInfo
    {
        $this->passOver($subscription, $lease, $for instanceof Order ? $for : null, $for instanceof KeptGift ? $for : null);
        $sent = self::sentSpec($subscription->remote_name, $kept['terms'], true);
        $client = $this->update($subscription->server, $this->specOf($subscription, $sent->name, $sent->totalBytes, $sent->expiry, $sent->ipLimit, true), $lease);
        $this->logger->info('Subscription {id}: its panel had the change of {for} with the client off; it was sent again as kept, switched on', ['id' => $subscription->id, 'for' => self::whose($for)]);

        return $client;
    }

    /** The log's line of a kept change found on its panel: it is recorded as it was kept, nothing sent. */
    private function foundMade(Order|KeptGift $for, Subscription $subscription): void
    {
        $this->logger->info('Subscription {id}: its panel has the change of {for} already; it is recorded as kept, nothing sent', ['id' => $subscription->id, 'for' => self::whose($for)]);
    }

    /** What kept a change, in the log's words. */
    private static function whose(Order|KeptGift $for): string
    {
        return $for instanceof Order ? "order {$for->id}" : "gift {$for->kind} {$for->id}";
    }

    /**
     * Stop, once, the retry of a renewal or an extra whose service a rescue took off a panel that may have had it
     * (forgetPending()): the panel was not asked, and the numbers the service came with may hold it already, which only a
     * person who compares them can say. Failed with that as `$refusal`, nothing sent; the mark goes with it, so the next
     * try delivers.
     *
     * @param class-string<RenewalUnavailableException|ExtraUnavailableException> $refusal
     * @throws RenewalUnavailableException|ExtraUnavailableException
     */
    private static function askFirst(Order $order, string $refusal): void
    {
        if (self::maybeCameAlong($order)) {
            // Written with the order's failure (OrderService::failed()).
            $order->forceFill(['sending' => null]);

            throw new $refusal(self::RESCUED_MAYBE_GIVEN);
        }
    }

    /**
     * Record the change the order kept (keep()) — its panel holds it already — with the panel's answer just read, or just
     * given (sendAgain()), in one transaction, as sendKept() would have: nothing worked out again, the panel not asked.
     * On a service support switched off since, or frozen, its state stays (keptRow()).
     *
     * @param array<string, mixed> $kept
     * @param (\Closure(Subscription, array<int, int>): void)|null $complete
     */
    private function recordKept(Order $order, Subscription $subscription, ClientInfo $client, Lease $lease, array $kept, ?\Closure $complete = null): void
    {
        $observed = now();
        $this->recording(function () use ($order, $subscription, $client, $observed, $lease, $kept, $complete): void {
            $this->record($subscription, $client, $observed, $lease, self::keptRow($subscription, $kept));
            self::landed($order, $kept, $subscription, $complete);
        }, $subscription, $order);
    }

    /**
     * What a change kept before it was sent writes on the service's row, now that it is known to be made. Of a service
     * support switched off since, its mark stays: the terms are the service's, the switch is support's. Of one frozen, its
     * freeze does, and its dates are of the moment it is frozen from as the change knew it — or, for a change sent before
     * that, as the row has it: the panel's end is then the one the service had.
     *
     * @param array<string, mixed> $kept
     * @return array<string, mixed>
     */
    private static function keptRow(Subscription $subscription, array $kept): array
    {
        $row = self::restored($kept['row']);

        return match (true) {
            $subscription->isFrozen() => array_diff_key($row, ['status' => true, 'disabled_at' => true]) + ['frozen_at' => $subscription->frozen_at],
            $subscription->status === SubscriptionStatus::Disabled => array_diff_key($row, ['status' => true, 'disabled_at' => true, 'frozen_at' => true]),
            default => array_diff_key($row, ['frozen_at' => true]),
        };
    }

    /**
     * What a change that sends a frozen service terms worked out at `$at` writes with them: it is frozen from then on, its
     * dates those of that moment. Nothing for a service that is not frozen.
     *
     * @return array{frozen_at?: Carbon}
     */
    private static function frozenFrom(Subscription $subscription, Carbon $at): array
    {
        return $subscription->isFrozen() ? ['frozen_at' => $at] : [];
    }

    /**
     * Inside the transaction that writes the changed row: the order takes what the change writes on it (its `sending`
     * gone), each order it replaces is taken back and marked replaced by it, the orders standing after take what they were
     * handed, and `$complete` runs, told what each replaced order gives back to an agent's pool.
     *
     * @param array<string, mixed> $sending
     * @param (\Closure(Subscription, array<int, int>): void)|null $complete
     */
    private static function landed(Order $order, array $sending, Subscription $changed, ?\Closure $complete): void
    {
        // Their account may have been merged into another while the panel was asked.
        $order->belongsNow();
        $order->forceFill(self::restored($sending['given']) + ['sending' => null])->save();
        if ($sending['replaces'] !== []) {
            foreach (Order::query()->whereKey($sending['replaces'])->whereNull('taken_back_at')->get() as $earlier) {
                $earlier->forceFill(['taken_back_at' => now(), 'replaced_by' => $order->id])->save();
            }
        }
        TakeBacks::handOn($sending['handed']);
        if ($complete !== null) {
            $complete($changed, array_map(intval(...), $sending['unused']));
        }
    }

    /**
     * Values as an order keeps them in JSON (keep()): a moment as its timestamp (`{"at": …}`), an enum as its value.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function kept(array $values): array
    {
        return array_map(static fn(mixed $value): mixed => match (true) {
            $value instanceof \DateTimeInterface => ['at' => $value->getTimestamp()],
            $value instanceof \BackedEnum => $value->value,
            default => $value,
        }, $values);
    }

    /**
     * Values kept() wrote, as they were: each moment a Carbon again.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function restored(array $values): array
    {
        return array_map(static fn(mixed $value): mixed => is_array($value) && array_keys($value) === ['at'] ? Carbon::createFromTimestamp($value['at']) : $value, $values);
    }

    /**
     * renew() of a service on a panel that sells packages: the package of the order's plan on the service's server — the
     * same plan's or another's — bought again (PackagePanel::renewClient(): added at once, or queued behind the one in
     * use), from the panel's numbers read first. The panel keeps the term and the traffic, so the row takes what it
     * answers, compared with nothing, and the shop queues no period of its own (ServiceTerms::packageRenewal()). A plan
     * with no package there, or one no longer the plan's (ServerSelector::package()), fails the order before the panel is
     * asked. The order keeps what it delivered and whether it gave the service its plan — or the plan it replaced —, for a
     * prorated refund and support's eyes; a refund takes nothing back from such a panel, and nothing is ahead to replace
     * (the panel queues a package itself). A lost answer is never sent again (bought()).
     *
     * @param \Closure(Subscription, array<int, int>): void $complete
     * @throws NotFoundException|NoServerAvailableException|RenewalUnavailableException
     * @throws ProviderException|ServiceBusyException
     */
    private function renewPackage(Order $order, Subscription $subscription, Lease $lease, \Closure $complete): Subscription
    {
        $server = $subscription->server;
        $plan = $order->plan ?? throw new RenewalUnavailableException(self::PACKAGE_NO_PLAN);
        $key = $this->selector->package($plan, $server)->remote_key;
        $package = $plan->package();
        // Ended as the row knew it before the panel is read, as renew() judges it.
        $over = $subscription->hasEnded();
        $this->readClient($subscription, $lease);

        $observed = now();
        $client = $this->bought($lease, $server, static fn(PackagePanel $panel): ClientInfo => $panel->renewClient($subscription->remote_name, $key), RenewalUnavailableException::class, $order);
        $own = ['plan_id' => $plan->id, 'status' => SubscriptionStatus::Active, 'disabled_at' => null]
            + ServiceTerms::packageRenewal($package, $over, $client->expiry->deadline());
        $delivered = [
            'gave_plan' => $subscription->plan_id === null,
            'plan_was' => TakeBacks::planReplaced($subscription, $plan->id),
            'delivered_bytes' => $package->bytes,
            'delivered_hours' => $package->hours,
        ];
        $this->recordBought($subscription, $client, $observed, $lease, static fn() => $complete($subscription, []), $over, $order, $own, $delivered);
        $this->logger->info('Subscription {id} bought package {package} again on {server}', ['id' => $subscription->id, 'package' => $key, 'server' => $server->name]);

        return $subscription;
    }

    /**
     * Days added to a service on a panel that sells packages, by the panel (PackagePanel::addDays()) — a grant's, support's
     * extension, extra time bought: what the panel answers after. Refused before the panel is asked on a panel that adds
     * none (UnsupportedOperationException), and when the days would end the service past the last day the shop keeps. A
     * lost answer is never sent again (bought(): `$refusal` says it to support; null leaves the panel's failure as it is).
     *
     * @param class-string<ExtraUnavailableException>|null $refusal
     * @throws TermTooLongException|ExtraUnavailableException
     * @throws ProviderException|ServiceBusyException
     */
    private function packageDays(Subscription $subscription, Lease $lease, int $days, ?string $refusal, ?Order $order = null): ClientInfo
    {
        $server = $subscription->server;
        if (!$this->providers->capabilities($server)->addDays) {
            throw new UnsupportedOperationException("The panel of {$server->name} sells packages but adds no days.");
        }
        $left = ServiceTerms::daysLeft($subscription);
        if ($left !== null && $days > $left) {
            throw new TermTooLongException();
        }

        return $this->bought($lease, $server, static fn(PackagePanel $panel): ClientInfo => $panel->addDays($subscription->remote_name, $days), $refusal, $order);
    }

    /**
     * One purchase on a panel that sells packages — a package bought again, days added — under the service's hold: the
     * panel's answer. One whose answer was lost though the panel may have done it (ProviderException::mayHaveBeenDone())
     * is never sent again, nor looked for as sent — what it bought is the panel's to say: logged, and failed as
     * `$refusal` with PACKAGE_MAYBE_BOUGHT, the panel's failure behind it, so the order goes to support with that
     * diagnosis (OrderService); with no `$refusal`, the panel's failure as it came (a grant counts it, never retrying).
     * What buys for `$order` is marked on it first (`sending.package`, committed before the panel is asked), the mark gone
     * once the panel answered: one found there was left by a process that died with its purchase sent, so this try stops,
     * failed the same way, for support to look on the panel — and the next one buys.
     *
     * @param \Closure(PackagePanel): ClientInfo $call
     * @param class-string<RenewalUnavailableException|ExtraUnavailableException>|null $refusal
     * @throws RenewalUnavailableException|ExtraUnavailableException
     * @throws ProviderException|ServiceBusyException
     */
    private function bought(Lease $lease, Server $server, \Closure $call, ?string $refusal, ?Order $order = null): ClientInfo
    {
        if ($order !== null && $refusal !== null && isset($order->sending['package'])) {
            $this->logger->warning('Order {order} was sent to {server} by a process that died before it recorded the answer; it is not sent again', ['order' => $order->id, 'server' => $server->name]);
            // Written with the order's failure (OrderService::failed()).
            $order->forceFill(['sending' => null]);

            throw new $refusal(self::PACKAGE_MAYBE_BOUGHT);
        }
        if ($order !== null) {
            $this->mark($order, ['package' => true], $lease);
        }
        try {
            return $this->held($lease, $server, static fn(ProviderInterface $panel): ClientInfo => $panel instanceof PackagePanel ? $call($panel) : throw new UnsupportedOperationException("The panel of {$server->name} sells no packages."));
        } catch (ProviderException|ServiceBusyException $e) {
            // Refused, or said to support: the next try buys. Written with the order's failure, as above.
            $order?->forceFill(['sending' => null]);
            if ($e instanceof ServiceBusyException || !$e->mayHaveBeenDone()) {
                throw $e;
            }
            $this->logger->warning('{server} did not answer a purchase it may have made; it is not sent again: {message}', ['server' => $server->name, 'message' => $e->getMessage()]);

            throw $refusal === null ? $e : new $refusal(self::PACKAGE_MAYBE_BOUGHT, 0, $e);
        }
    }

    /**
     * What a package panel answered a purchase it made (bought()), written down in one transaction with what goes with it
     * (`$complete`): on the row, with what the purchase decides itself (`$own`) and a service brought back from its end
     * (`$over`: revived()); on `$order`, when it was one's, what it was delivered (`$delivered`), its mark gone.
     *
     * @param \Closure(): void $complete Database work alone
     * @param array<string, mixed> $own
     * @param array<string, mixed> $delivered
     * @throws ModelNotFoundException when the service is gone meanwhile
     */
    private function recordBought(Subscription $subscription, ClientInfo $client, Carbon $observed, Lease $lease, \Closure $complete, bool $over = false, ?Order $order = null, array $own = [], array $delivered = []): void
    {
        $own += $this->countersDropped($subscription, $client) + self::revived($subscription, false, $over);
        $this->recording(function () use ($subscription, $client, $observed, $lease, $own, $order, $delivered, $complete): void {
            $this->record($subscription, $client, $observed, $lease, $own);
            $order?->belongsNow();
            $order?->forceFill($delivered + ['sending' => null])->save();
            $complete();
        }, ...array_filter([$subscription, $order]));
    }

    /**
     * Undo what a refunded renewal or extra gave its service (ServiceTerms::takeBack()), from what the panel says right
     * now, as far as the service still has it — and give back what a reset replaced beyond what it gave, and a term or a
     * quota a renewal ended (TakeBacks::undone()). Once: the order is marked taken back — with what it hands on to the orders after
     * it — in the transaction that writes the row, and read again under the service's hold, so a second refund of it
     * takes nothing and one handed something by another refund meanwhile takes that too. Its client stays switched on or
     * off as the panel has it — but one the panel switched off as it ran out is switched on again when what is given back
     * runs it again (onAfter()) —, and the panel is not asked when nothing changes. The take-back is kept on the order
     * before it is sent, as a renewal is (sendKept()): one a process died on after the panel took it is recorded as this
     * takes the service's hold (settle()), and nothing is taken twice. True when something was taken back, now
     * or before; false when nothing was — nothing of it left on the service, the panel no longer has the client, or a
     * newer renewal replaced it (`replaced_by`), taking it off itself. Refused, no panel written, when it would put a
     * traffic limit back on an unlimited service whose panel holds no client to one (RefundedDeliveries::NO_QUOTA).
     *
     * @throws RefundRefusedException
     * @throws ProviderException|ServiceBusyException
     * @throws ServiceChangedHandsException when the service went to another customer: nothing of theirs is taken
     * @throws ModelNotFoundException when the service is gone
     */
    public function undo(Order $order, Subscription $subscription): bool
    {
        // A take-back sent before this try and not known to have landed may be there, whatever fails this one.
        $sent = self::maybeSent($order->sending);
        try {
            return $this->undoHeld($order, $subscription);
        } catch (ProviderException $e) {
            if ($e instanceof NotFoundException && self::isMoving($subscription)) {
                return false; // On neither server of a move cut short (goneFromTarget()): nothing of it to take.
            }
            throw $sent ? $e->afterWrite() : $e;
        }
    }

    /**
     * undo(), the service held.
     *
     * @throws RefundRefusedException
     * @throws ProviderException|ServiceBusyException|ServiceChangedHandsException|ModelNotFoundException
     */
    private function undoHeld(Order $order, Subscription $subscription): bool
    {
        return $this->holding($subscription, function (Lease $lease) use ($order, $subscription): bool {
            // As it stands under the hold: taken back meanwhile, or handed something by another refund since it was read —
            // or replaced by a newer renewal, which took it off the service: nothing of it to take, nor taken by this.
            $order->refresh();
            if ($order->replaced_by !== null) {
                return false;
            }
            if ($order->taken_back_at !== null) {
                return true;
            }
            self::stillTheirs($order, $subscription);
            $client = ProviderException::readBefore(fn(): ?ClientInfo => $this->read($subscription, $lease));
            if ($client === null) {
                return false;
            }

            $at = now();
            $later = TakeBacks::later($order, $subscription);
            [$terms, $own] = TakeBacks::undone($order, $subscription, $later);
            $handed = TakeBacks::handed($later);
            // The limit a renewal onto an unlimited plan ended, on a service that lives now where none is held. A service that
            // has a limit there, sold before its panel stopped holding one, is given no new one.
            if ($terms->totalBytes > 0 && $subscription->traffic_limit_bytes === 0 && !$this->providers->holdsQuota($subscription->server)) {
                throw new RefundRefusedException(RefundedDeliveries::NO_QUOTA);
            }
            if ($own === [] && !$terms->changes($subscription)) {
                $this->recording(static function () use ($order, $handed): void {
                    $order->forceFill(['taken_back_at' => now(), 'sending' => null])->save();
                    TakeBacks::handOn($handed);
                }, $order);

                return false;
            }

            $this->sendKept($order, $subscription, $terms, $lease, $own + $terms->columns() + self::frozenFrom($subscription, $at), ['taken_back_at' => now()], enabled: self::onAfter($subscription, $client, $terms), besides: ['handed' => $handed]);
            $this->logger->info('Subscription {id} gave back what refunded order {order} gave it', ['id' => $subscription->id, 'order' => $order->id]);

            return true;
        });
    }

    /**
     * Whether the client is switched on once a take-back's `$terms` are sent: as the panel has it — but one the panel
     * switched off by itself as it ran out (used up by its own numbers: usedUp()), not support (status disabled), runs
     * again when the terms bring it back, past neither its deadline nor its quota (what a reset replaced given back). A
     * frozen service's stays off.
     */
    private static function onAfter(Subscription $subscription, ClientInfo $client, ServiceTerms $terms): bool
    {
        if ($subscription->isFrozen()) {
            return false;
        }
        if ($client->enabled || $subscription->status === SubscriptionStatus::Disabled || !self::usedUp($client, Carbon::now())) {
            return $client->enabled;
        }
        $deadline = $terms->expiry->deadline();

        return ($deadline === null || $deadline->getTimestamp() > Carbon::now()->getTimestamp())
            && ($terms->totalBytes === 0 || $client->usedBytes() < $terms->totalBytes);
    }

    /**
     * Refuse to deliver or take back `$order` once its service is another customer's: asked of the row as the service's
     * hold read it again — a transfer holds the service too, so it lands before or after the change, never during it. An
     * account merged into another since the order was read took both along: the order is asked again before it is refused.
     *
     * @throws ServiceChangedHandsException
     */
    private static function stillTheirs(Order $order, Subscription $subscription): void
    {
        if ((int) $subscription->user_id !== (int) $order->user_id) {
            $order->belongsNow();
        }
        if ((int) $subscription->user_id !== (int) $order->user_id) {
            throw new ServiceChangedHandsException();
        }
    }

    /**
     * Start the period a renewal was queued behind, once `period_ends_at` has passed: what remains is capped at the
     * renewed traffic and counted afresh, by the panel's counters now, and the device limit becomes the renewal's
     * (ServiceTerms::nextPeriod(), periodOver()). The panel is asked only when it has something to change: a cap, or a
     * limit it keeps (a period queued for its devices alone on a panel without IP limits is the row's alone). A client the
     * panel no longer has, or a service that used everything with its limit unchanged, has nothing to send: the queued
     * period is just over. One moved on since — days given — waits for its new end, one frozen since until it runs again.
     *
     * Wherever a try stops, the counters are emptied once: the period is kept before its reset is sent (KeptGifts::
     * keepPeriod()), and a try that finds them emptied (periodEmptied()) sends the terms alone, whatever was used since
     * being the new period's. And the row and the panel's next answer tell together what the count has used: the row's
     * counters are nothing before the panel's are, they are put back when the reset certainly was not made
     * (countPeriodAfresh()), and a new quota the shop did not record is known by being the one queued (periodUnseen()).
     *
     * @throws ProviderException|ServiceBusyException
     * @throws ModelNotFoundException when the service is gone
     */
    public function startNextPeriod(Subscription $subscription): void
    {
        $this->holding($subscription, function (Lease $lease) use ($subscription): void {
            if ($subscription->isFrozen() || !self::periodEnded($subscription)) {
                return; // frozen, started, or moved on meanwhile
            }

            $limit = $subscription->next_period_ip_limit ?? $subscription->ip_limit;
            $asks = $subscription->next_period_bytes !== null || ($limit !== $subscription->ip_limit && $this->providers->capabilities($subscription->server)->ipLimit);
            $client = $asks ? $this->read($subscription, $lease) : null;
            if (!self::periodEnded($subscription)) {
                return; // moved on by this read: its panel has a later end than the row had
            }
            $over = ServiceTerms::periodOver($subscription);
            $emptied = $client !== null && $this->periodEmptied($subscription, $client);
            // Emptied by a try before this one, what was used since is the new period's: none of it is off the quota queued.
            $counted = $emptied ? (clone $subscription)->forceFill(['upload_bytes' => 0, 'download_bytes' => 0]) : $subscription;
            $terms = $client !== null ? ServiceTerms::nextPeriod($counted) : null;
            if ($client === null || $terms === null) {
                $lease->write($over);
                $this->letPeriodGo($subscription);

                return;
            }

            $own = $over + self::priorUsed($counted, $terms);
            if ($terms->resetCounters && !$emptied) {
                $this->countPeriodAfresh($subscription, $lease, $terms->totalBytes);
            }
            $this->applyTerms($subscription, $terms, $lease, $own, enabled: $client->enabled, reset: false);
            $this->logger->info('Subscription {id} began its renewed period with {bytes} bytes and {devices} devices', ['id' => $subscription->id, 'bytes' => $terms->totalBytes, 'devices' => $terms->ipLimit]);
        });
    }

    /**
     * Whether the period a queued one waits behind is over by now.
     *
     * @phpstan-impure It is asked again once the panel was read, which may move that end.
     */
    private static function periodEnded(Subscription $subscription): bool
    {
        return $subscription->period_ends_at !== null && !$subscription->period_ends_at->isFuture();
    }

    /**
     * The held service's counters started afresh for a queued period that begins with `$bytes`. The row says so first: a
     * try after one cut short in between would count all of the quota as left, and what was used twice — the shop's own
     * reset taken for one made on the panel (countersDropped()). The period is kept before the reset is sent, and that it
     * was made once it was (periodEmptied()). A reset certainly not made puts back what was used, nothing kept; where
     * nobody can say, the next read does.
     *
     * @throws ProviderException|ServiceBusyException
     */
    private function countPeriodAfresh(Subscription $subscription, Lease $lease, int $bytes): void
    {
        $was = $subscription->only(['upload_bytes', 'download_bytes']);
        $used = $subscription->usedBytes();
        $period = ['ends' => (int) self::periodEnd($subscription), 'used' => $used];
        $this->gifts->keepPeriod($subscription, $period);
        $lease->write(['next_period_bytes' => $bytes, 'upload_bytes' => 0, 'download_bytes' => 0]);
        try {
            $this->resetCounters($subscription, $lease, $used);
        } catch (ProviderException $e) {
            if (!$e->mayHaveBeenDone()) {
                $lease->write($was);
                $this->gifts->forget($this->gifts->period($subscription));
            }

            throw $e;
        }
        $this->gifts->keepPeriod($subscription, ['emptied' => true] + $period);
    }

    /**
     * Whether the counters of the held service were emptied for the period it is to begin, by a try before this one: that
     * try said so, or — stopped before it could — the panel's say it, at nothing or below what they were as the reset was
     * sent. A client that used as much again in between is emptied once more, by one try at most: that one says so. What
     * is kept of another period says nothing of this one. One moved to another server since counts from nothing there.
     */
    private function periodEmptied(Subscription $subscription, ClientInfo $client): bool
    {
        $kept = $this->gifts->period($subscription);

        return $kept !== null && $kept->number('ends') === self::periodEnd($subscription)
            && ($kept->is('emptied') || $client->usedBytes() === 0 || $client->usedBytes() < $kept->number('used'));
    }

    /** What is kept of a period being begun goes once the service has it queued no more: begun, or gone (keepPeriod()). */
    private function letPeriodGo(Subscription $subscription): void
    {
        $kept = $this->gifts->period($subscription);
        if ($kept !== null && $kept->number('ends') !== self::periodEnd($subscription)) {
            $this->gifts->forget($kept);
        }
    }

    /** What a queued period is told apart by: when the one before it ended, whatever a freeze moved that on since. */
    private static function periodEnd(Subscription $subscription): ?int
    {
        return $subscription->momentOf($subscription->period_ends_at)?->getTimestamp();
    }

    /**
     * Add days and traffic to a service — its share of a grant, or support's extension — worked out from the row as the
     * panel last reported it (ServiceTerms::grant()). Its client is switched on, unless support switched the service off,
     * it is frozen, or its balance switched it off (Subscription::runs()).
     * On a panel that sells packages the panel adds the days itself (packageDays()) and takes no traffic
     * (UnsupportedOperationException, no panel asked); a lost answer comes as the panel's failure, never sent again — the
     * days may be there (PACKAGE_MAYBE_BOUGHT).
     *
     * For a gift (`$for`), begun by its giver (KeptGifts::begin()), what is sent is kept with it first, and it is taken from
     * there — `$for->given` run — in the transaction that records the answer; false when another process settled it while
     * this one stalled at the panel: recorded on the service all the same, but counted and told of by that one. Once it was
     * sent, only a failure that did nothing for certain comes as it is, for the giver to forget the gift; any other is a
     * GiftUnsureException, the gift kept for fateOf().
     *
     * @throws TermTooLongException when the days would end it past the last day the shop keeps: no panel asked
     * @throws GiftUnsureException the panel may have a gift it did not say it took
     * @throws ProviderException|ServiceBusyException
     * @throws ModelNotFoundException when the service is gone
     */
    public function grant(Subscription $subscription, int $days, int $bytes, ?GiftFor $for = null): bool
    {
        try {
            return $this->addGrant($subscription, $days, $bytes, $for);
        } catch (\Throwable $e) {
            $kept = $for === null ? null : $this->gifts->find($subscription->id, $for->kind, $for->id);
            $didNothing = $e instanceof ProviderException ? !$e->mayHaveBeenDone() : $e instanceof DomainRuleException || $e instanceof ModelNotFoundException;
            if ($kept === null || !$kept->sent() || $didNothing) {
                throw $e;
            }
            $this->gifts->note($kept, ['unsure' => true]);

            throw new GiftUnsureException($subscription, !$kept->is('package'), $e);
        }
    }

    /**
     * Whether the panel took a gift nobody could say it took (KeptGifts), its service not in backoff: true — recorded on
     * the service with this look, or by a change of it since (settle()) —; false — not found there, its client gone, or
     * never sent —; null for days bought from a panel that sells packages, which cannot be looked for. The caller forgets
     * the gift with what it writes of it.
     *
     * @throws ProviderException|ServiceBusyException nothing learnt: ask again later
     * @throws ModelNotFoundException when the service is gone
     */
    public function fateOf(Subscription $subscription, KeptGift $gift): ?bool
    {
        if ($gift->is('landed')) {
            return true;
        }
        if ($gift->is('package')) {
            return null;
        }
        if (!self::maybeSent($gift->values)) {
            return false;
        }

        // Settled as the service is held: its panel read, the gift found there or not.
        return $this->holding($subscription, fn(): bool => $this->gifts->find($subscription->id, $gift->kind, $gift->id)?->is('landed') ?? throw new ServiceBusyException());
    }

    /**
     * grant()'s work, and its answer.
     *
     * @throws TermTooLongException|ProviderException|ServiceBusyException|ModelNotFoundException
     */
    private function addGrant(Subscription $subscription, int $days, int $bytes, ?GiftFor $for): bool
    {
        return $this->holding($subscription, function (Lease $lease) use ($subscription, $days, $bytes, $for): bool {
            // Settled by another process meanwhile, this one stalled so long it was taken for dead: nothing is sent.
            $gift = $for === null ? null : $this->gifts->find($subscription->id, $for->kind, $for->id) ?? throw new ServiceBusyException();
            $mine = true;
            $given = function () use ($subscription, $for, $gift, &$mine): void {
                if ($for === null || $gift === null) {
                    return;
                }
                // Asked again on each try: a deadlock rolls the taking back.
                $mine = $this->gifts->take($gift) !== null;
                if ($mine) {
                    ($for->given)($subscription, null);
                }
            };
            if ($this->providers->sellsPackages($subscription->server)) {
                if ($bytes > 0) {
                    throw new UnsupportedOperationException("The panel of {$subscription->server->name} sells packages: it takes no traffic on top of one.");
                }
                if ($days > 0) {
                    $observed = now();
                    $this->sendingGift($gift, ['package' => true]);
                    $client = $this->packageDays($subscription, $lease, $days, null);
                    $this->recordBought($subscription, $client, $observed, $lease, $given);
                }

                return $mine;
            }
            $at = now();
            $terms = ServiceTerms::grant($subscription, $days, $bytes);
            $own = self::added($subscription, $terms) + self::frozenFrom($subscription, $at);
            $this->sendingGift($gift, $this->sending($subscription, $terms, $own));
            $this->applyTerms($subscription, $terms, $lease, $own, enabled: $subscription->runs(), gift: $gift, complete: $given);

            return $mine;
        });
    }

    /**
     * The gift is about to be sent: kept so, committed before the panel is asked.
     *
     * @param array<string, mixed> $sending
     * @throws ServiceBusyException it was settled by another process meanwhile
     */
    private function sendingGift(?KeptGift $gift, array $sending): void
    {
        if ($gift !== null && !$this->gifts->note($gift, $sending)) {
            throw new ServiceBusyException();
        }
    }

    /**
     * Deliver the extra traffic, time or devices an order bought onto its service (ServiceTerms::extra()), from what
     * the panel says right now, its client switched on (an ended service runs again; one frozen with its server stays
     * off). The service must still be able to
     * take it by the panel's numbers (CustomerExtras::undeliverable()): switched off by support since, or ended on the other
     * count, the order fails with the reason; handed to another customer since, it gets nothing. `$complete` runs in the
     * transaction that writes the row — with, for days that started a new term, that restart kept on the order. Kept on
     * the order before it is sent, as a renewal is (sendKept()): tried again after its process died, one the panel holds
     * already is recorded as it was, never added twice — once sent again as it was kept, switched on, when the panel left
     * the client off (landKept()); not on a service support switched off since, which is recorded and stays off. One a
     * rescue took off a panel that may have had it asks a person first (askFirst()). On a panel that sells packages only
     * days reach it (CustomerExtras::undeliverable() refuses the rest), added by the panel (packageDays()): the row takes
     * what it answers; a lost answer is never sent again — the order goes to support (PACKAGE_MAYBE_BOUGHT).
     *
     * @param \Closure(Subscription): void $complete
     * @throws NotFoundException when the panel no longer has the client
     * @throws ExtraUnavailableException|ServiceChangedHandsException|TermTooLongException
     * @throws ProviderException|ServiceBusyException
     */
    public function addExtra(Order $order, \Closure $complete): Subscription
    {
        $subscription = $order->subscription ?? throw new \LogicException("Extra order #{$order->id} has no subscription.");
        $kind = ExtraKind::of($order->type) ?? throw new \LogicException("Order #{$order->id} buys no extra.");

        return $this->delivering($order, fn(): Subscription => $this->holding($subscription, function (Lease $lease) use ($order, $subscription, $kind, $complete): Subscription {
            self::keptNow($order);
            self::stillTheirs($order, $subscription);
            self::askFirst($order, ExtraUnavailableException::class);
            $over = $subscription->hasEnded();
            $client = $this->readClient($subscription, $lease);
            $at = now();
            $packages = $this->providers->sellsPackages($subscription->server);
            // Added by a try before this one, its record lost: recorded, whatever the service may take now.
            if (!$packages && $order->sending !== null && $this->landKept($order, $subscription, $client, $lease, $order->sending, $complete)) {
                return $subscription;
            }
            $problem = $this->extras->undeliverable($subscription, $kind);
            if ($problem !== null) {
                throw new ExtraUnavailableException($problem);
            }

            if ($packages) {
                if ($kind !== ExtraKind::Time) {
                    throw new \LogicException("Order #{$order->id} buys {$kind->value} for a service on a panel that sells packages.");
                }
                $observed = now();
                $client = $this->packageDays($subscription, $lease, (int) $order->days, ExtraUnavailableException::class, $order);
                $this->recordBought($subscription, $client, $observed, $lease, static fn() => $complete($subscription), $over, $order);
                $this->logger->info('Subscription {id} got {extra} from order {order}', ['id' => $subscription->id, 'extra' => $kind->words($kind->quantityOf($order)), 'order' => $order->id]);

                return $subscription;
            }

            $terms = ServiceTerms::extra($subscription, (int) $order->days, (int) $order->traffic_bytes, (int) $order->devices);
            // Days that start a new term are kept on the order as a renewal's restart is: an earlier order's refund
            // takes nothing of that term, and hands its hours on to this one's (TakeBacks). Devices keep the hours of the
            // period they were charged for (CustomerExtras::deviceDays()): a prorated refund measures them over it.
            $given = ($terms->restartsTerm ? ['given_hours' => $terms->givenHours, 'reset_term' => true] : [])
                + ($kind === ExtraKind::Devices ? ['delivered_hours' => CustomerExtras::deviceDays($subscription) * ServiceTerms::HOURS_A_DAY] : []);
            $this->sendKept($order, $subscription, $terms, $lease, self::added($subscription, $terms, $over) + self::frozenFrom($subscription, $at), $given, enabled: !$subscription->isFrozen(), complete: $complete);
            $this->logger->info('Subscription {id} got {extra} from order {order}', ['id' => $subscription->id, 'extra' => $kind->words($kind->quantityOf($order)), 'order' => $order->id]);

            return $subscription;
        }));
    }

    /**
     * Read the service from its panel now and bring the row up to date (apply()); null when the panel no longer has the
     * client, in which case the row is marked deleted. A move of it cut short is finished first (finishMove()). `$presence`
     * also asks whether it is connected (a customer's screen).
     *
     * @throws ProviderException when the panel cannot be asked, or the client is on neither server of a move cut short
     */
    public function inspect(Subscription $subscription, bool $presence = false): ?ClientInfo
    {
        if (self::isMoving($subscription)) {
            try {
                $this->finishMove($subscription);
            } catch (ServiceBusyException) {
                // Moving at this moment: read as it is, and nothing kept of it (written()).
            }
        }
        $observed = now();
        $client = $this->clientBy($subscription->server, $subscription->remote_name, $presence);
        $this->apply($subscription, $client, $observed);

        return $client;
    }

    /**
     * The service for its customer's own screen (the bot's, the website's): inspect() with presence, then its configs read
     * again where its server delivers them (ServiceConfigs::refresh(), which keeps the last ones when its panel fails
     * them). A panel in backoff (Server::isBackingOff()) — its own, or the one a move of it cut short was to, asked first —
     * is not asked, so the customer does not wait out its timeout; a panel that fails is logged. Either way the caller
     * learns it could not read the service — the row's copy is never passed off as fresh.
     *
     * @throws ServiceNotReadException
     */
    public function look(Subscription $subscription): ?ClientInfo
    {
        foreach ([$subscription->server, ...self::movingTo($subscription)] as $asked) {
            if ($asked->isBackingOff()) {
                throw new ServiceNotReadException();
            }
        }

        try {
            $client = $this->inspect($subscription, presence: true);
        } catch (ProviderException $e) {
            $this->logger->warning('Could not inspect subscription {id} on {server}: {message}', ['id' => $subscription->id, 'server' => $subscription->server->name, 'message' => $e->getMessage()]);

            throw new ServiceNotReadException($e);
        }
        $this->configs->refresh($subscription);

        return $client;
    }

    /**
     * inspect() for every active service on the server (every bot's) from one list of the panel's clients. A client the
     * list does not show is asked for on its own — only that answer marks a service deleted, never a list that came back
     * short —; a panel that cannot list its clients is asked for each. One that fails is logged and holds up no other; a
     * panel out of reach stops the server's turn. The services looked at longest ago come first and none is asked for once
     * `$until` (microtime) has passed: a server too large for one turn is read over the next ones. Returns how many
     * services it read.
     *
     * @throws ProviderException when the panel cannot be asked
     */
    public function syncServer(Server $server, ?float $until = null): int
    {
        $subscriptions = Subscription::active($server->subscriptions()->getQuery())->oldest('updated_at')->oldest('id')->get();
        if ($subscriptions->isEmpty()) {
            return 0;
        }

        return $this->readAll($server, $subscriptions, listed: true, quiet: false, until: $until);
    }

    /**
     * The services frozen with the server whose clients its panel has on again — it was put back from a backup of its own,
     * or someone switched them on there — put down to be switched off anew (ServerFreezes). One list of the panel's clients
     * tells: a client it does not show says nothing, and a panel that lists none (UnsupportedOperationException) is not
     * asked about each of them every time.
     *
     * @throws ProviderException when the panel cannot be asked
     */
    public function syncFrozen(Server $server): void
    {
        $off = Subscription::acrossShops()->where('server_id', $server->id)->where('status', SubscriptionStatus::Frozen->value)->where('frozen_off', true)->pluck('id', 'remote_name');
        if (!$server->isFrozen() || $off->isEmpty()) {
            return;
        }
        try {
            $clients = $this->onPanel($server, static fn(ProviderInterface $panel): array => $panel->listClients());
        } catch (UnsupportedOperationException) {
            return;
        }
        $now = Carbon::now();
        $on = array_filter($clients, static fn(ClientInfo $client): bool => $client->enabled && !self::usedUp($client, $now));
        $again = $off->only(array_map(static fn(ClientInfo $client): string => $client->name, $on));
        foreach ($again->chunk(self::STAMPED) as $ids) {
            Subscription::acrossShops()->whereKey($ids->values()->all())->where('frozen_off', true)->toBase()->update(['frozen_off' => false, 'freeze_tried_at' => null]);
        }
        if ($again->isNotEmpty()) {
            $this->logger->warning('{count} services frozen with {server} are on again on its panel: they are switched off anew', ['count' => $again->count(), 'server' => $server->name]);
        }
        $this->health->record($server, null);
    }

    /**
     * The meter's read (Metering\Tasks\MeterUsageTask) of `$subscriptions`, the server's metered services, every bot's,
     * running or switched off — each kept as inspect() keeps it, in the order given, none asked for once `$until`
     * (microtime) has passed. One list of the panel's clients for more than FEW_TO_LIST of them, else each asked for on its
     * own. One among them gone from the panel lately is taken back when it is there again (comesBack()): seen in the
     * list, or, on a panel asked for each, asked for in its turn (asked()). Returns how many it read.
     *
     * @param Collection<int, Subscription> $subscriptions
     * @throws ProviderException when the panel cannot be asked
     */
    public function meterServer(Server $server, Collection $subscriptions, ?float $until = null): int
    {
        if ($subscriptions->isEmpty()) {
            return 0;
        }

        return $this->readAll($server, $subscriptions, listed: $subscriptions->count() > self::FEW_TO_LIST, quiet: true, until: $until);
    }

    /**
     * Read `$subscriptions` (the server's) from its panel and keep each answer (apply()): from one list of the panel's
     * clients (`$listed`, on a panel that lists them) — a client the list does not show asked for on its own, as only that
     * answer marks a service deleted, never a list that came back short; one marked so already is left at the list's word
     * —, else each asked for (asked()).
     *
     * A service whose read or write fails, whatever failed, is logged and holds up no other, in this walk or the next
     * (looked()); only a database no connection can be made to ends the walk (Unreachable). A panel out of reach stops the
     * server's turn: one that failed without the request reaching it at once, one that took it and gave no answer when it
     * answers about another service neither — the one read last, asked next —, so a client it never answers about, read longest ago each time, holds up no other
     * either. That may take the turn's whole time: on a server whose last contact failed, who goes first is drawn.
     *
     * `$quiet` also keeps a write of nothing but the counters quietly (written()) and leaves the server's last check as it
     * is. Past `$until` (microtime) no panel is asked any more. Returns how many were read.
     *
     * @param Collection<int, Subscription> $subscriptions
     * @throws ProviderException when the panel cannot be asked
     */
    private function readAll(Server $server, Collection $subscriptions, bool $listed, bool $quiet, ?float $until = null): int
    {
        $observed = now();
        $clients = [];
        $read = 0;
        $same = [];
        $failedLast = $server->last_error !== null;
        if ($until !== null && Budget::now() >= $until) {
            return 0;
        }
        if ($listed) {
            try {
                foreach ($this->onPanel($server, static fn(ProviderInterface $panel): array => $panel->listClients()) as $client) {
                    $clients[$client->name] = $client;
                }
            } catch (UnsupportedOperationException) {
                $listed = false;
            }
        }

        $queue = $listed ? $subscriptions->all() : self::asked($subscriptions);
        if ($failedLast && !$listed) {
            shuffle($queue);
        }
        // The panel's silence about a service, until it answers about another; if it does not, the server is out of reach.
        $silent = null;
        while ($queue !== []) {
            $subscription = $silent === null ? array_shift($queue) : array_pop($queue);
            $subscription->setRelation('server', $server);
            $client = $clients[$subscription->remote_name] ?? null;
            $gone = $subscription->status === SubscriptionStatus::Deleted;
            if ($client === null && $gone && $listed) {
                continue;
            }
            if ($client === null && $until !== null && Budget::now() >= $until) {
                break;
            }
            if (self::isMoving($subscription)) {
                $this->finishAsRead($subscription);

                continue;
            }
            try {
                if ($client !== null && $quiet && $this->same($subscription, $client, $observed)) {
                    $same[] = $subscription;
                    ServiceCredentials::keep($subscription, $client->credentials);
                } elseif ($client !== null) {
                    $this->apply($subscription, $client, $observed, quiet: $quiet);
                } else {
                    $asked = now();
                    $client = $this->providers->forServer($server)->findClient($subscription->remote_name);
                    $silent = null;
                    $this->health->contacted($server, null);
                    // Gone still: nothing to write.
                    if ($client !== null || !$gone) {
                        $this->apply($subscription, $client, $asked, quiet: $quiet);
                    }
                }
                $read++;
            } catch (ProviderException $e) {
                $unanswered = $e->unavailable() && $e->mayHaveBeenDone();
                if (!$unanswered || $silent !== null) {
                    $this->health->contacted($server, $e);
                    if ($e->unavailable()) {
                        throw $e;
                    }
                }
                $silent = $unanswered ? $e : null;
                $this->logger->warning('Could not read subscription {id} ({name}) on {server}: {message}', ['id' => $subscription->id, 'name' => $subscription->remote_name, 'server' => $server->name, 'message' => $e->getMessage()]);
                $this->looked($subscription);
            } catch (\Throwable $e) {
                Unreachable::rethrow($e);
                $this->logger->error('Could not read subscription {id} ({name}) on {server}, or keep what it said: {message}', ['id' => $subscription->id, 'name' => $subscription->remote_name, 'server' => $server->name, 'message' => $e->getMessage(), 'exception' => $e]);
                $this->looked($subscription);
            }
        }
        $this->stamp($same, $observed);
        if ($silent !== null) {
            $this->health->contacted($server, $silent);

            throw $silent;
        }
        // The meter's minute leaves the server's check alone: each call recorded a panel that answers again already.
        if (!$quiet) {
            $this->health->record($server, null);
        }

        return $read;
    }

    /**
     * A service met by its server's sync or meter with a move cut short: the move finished (finishMove()) — the clean-up of
     * what moves leave behind does as much, unless what it goes by was lost (a shop's restore) —, a failure of the other
     * panel its own.
     */
    private function finishAsRead(Subscription $subscription): void
    {
        try {
            $this->finishMove($subscription);
        } catch (ServiceBusyException|ModelNotFoundException) {
            // Moving at this moment, or deleted: nothing to finish.
        } catch (ProviderException $e) {
            $this->logger->warning('The move of subscription {id} ({name}) that was cut short waits: {message}', ['id' => $subscription->id, 'name' => $subscription->remote_name, 'message' => $e->getMessage()]);
            $this->looked($subscription);
        } catch (\Throwable $e) {
            Unreachable::rethrow($e);
            $this->logger->error('The move of subscription {id} ({name}) that was cut short could not be finished: {message}', ['id' => $subscription->id, 'name' => $subscription->remote_name, 'message' => $e->getMessage(), 'exception' => $e]);
            $this->looked($subscription);
        }
    }

    /**
     * A service its server's walk could not read had its turn all the same, so it is not first in the next one too
     * (syncServer() goes by `updated_at`, which each reading kept moves). When it was read (`last_synced_at`) stays as it
     * was: its customer, a refund and the meter go by that. Quietly: no screen shows it.
     */
    private function looked(Subscription $subscription): void
    {
        try {
            $this->feed->quietly(static fn(): int => Subscription::acrossShops()->whereKey($subscription->id)->toBase()->update(['updated_at' => now()]));
        } catch (\Throwable $e) {
            Unreachable::rethrow($e);
            $this->logger->warning('Subscription {id} could not be put behind the others: {message}', ['id' => $subscription->id, 'message' => $e->getMessage()]);
        }
    }

    /**
     * The services to ask a panel for one by one: at most FEW_TO_LIST of those gone from it — any few of them, whatever
     * the minutes between two runs —, then every one it had when last read. However many went, they cost a run no more
     * than that; and asked for first, none is passed by for good where the others take a run's whole time.
     *
     * @param Collection<int, Subscription> $subscriptions
     * @return list<Subscription>
     */
    private static function asked(Collection $subscriptions): array
    {
        [$gone, $there] = $subscriptions->partition(static fn(Subscription $subscription): bool => $subscription->status === SubscriptionStatus::Deleted);

        return [...$gone->shuffle()->take(self::FEW_TO_LIST)->all(), ...$there->all()];
    }

    /**
     * Whether the panel's list says of a metered service just what its row has, its meter included: nothing to write but
     * when it was read (stamp()).
     */
    private function same(Subscription $subscription, ClientInfo $client, Carbon $observedAt): bool
    {
        if (!$subscription->isMetered()) {
            return false;
        }
        $values = $this->values($subscription, $client, $observedAt, $this->firstPeriod($subscription, $client)) + $this->countersDropped($subscription, $client)
            + self::metered($subscription, $client, $observedAt);

        return !(clone $subscription)->forceFill(array_diff_key($values, ['last_synced_at' => true]))->isDirty();
    }

    /**
     * `$subscriptions`, whose panel said nothing new of them (same()), kept as read at `$observedAt`: one statement for
     * all of them — so the meter's quiet minute writes no row by itself —, quietly. One read later meanwhile, held by a
     * change, or off its panel by now is left as it is: a row the shop itself took off its panel has no last reading, so
     * that it is never taken back (comesBack()).
     *
     * @param list<Subscription> $subscriptions
     */
    private function stamp(array $subscriptions, Carbon $observedAt): void
    {
        foreach (array_chunk($subscriptions, self::STAMPED) as $some) {
            $ids = array_map(static fn(Subscription $subscription): int => $subscription->id, $some);
            $this->feed->quietly(fn(): int => $this->db->transaction(static fn(): int => self::notReadSince(Lease::whereFree(Subscription::acrossShops()->whereKey($ids)->where('status', '!=', SubscriptionStatus::Deleted->value)), $observedAt)
                ->toBase()->update(['last_synced_at' => $observedAt]), Ledger::ATTEMPTS));
            foreach ($some as $subscription) {
                $subscription->forceFill(['last_synced_at' => $observedAt])->syncOriginalAttribute('last_synced_at');
            }
        }
    }

    /**
     * `$query` narrowed to rows whose last reading is no later than `$observedAt` — or later by more than a clock drifts:
     * that one was kept while the server's clock was ahead, and holding on to it would refuse every reading until the time
     * came to it.
     *
     * @param Builder<Subscription> $query
     * @return Builder<Subscription>
     */
    private static function notReadSince(Builder $query, Carbon $observedAt): Builder
    {
        return $query->where(static fn(Builder $q) => $q->whereNull('last_synced_at')->orWhere('last_synced_at', '<=', $observedAt)
            ->orWhere('last_synced_at', '>', $observedAt->copy()->addSeconds(Meter::CLOCK_SLACK)));
    }

    /** Whether the service's panel can give its client a new link («تغییر لینک»): the bot shows the button by it. */
    public function rotates(Subscription $subscription): bool
    {
        return $this->providers->capabilities($subscription->server)->linkRotation;
    }

    /**
     * Whether rotateLink() would work now: the service runs — not switched off for its balance either (its panel may give
     * a switched-off client's notice configs) — and its panel can rotate.
     */
    public function rotatable(Subscription $subscription): bool
    {
        return self::running($subscription) && $this->rotates($subscription);
    }

    /** Active, and its client switched on: neither support nor its balance switched it off (Subscription::runs()). */
    private static function running(Subscription $subscription): bool
    {
        return $subscription->isActive() && $subscription->runs();
    }

    /**
     * «تغییر لینک»: fresh credentials and a fresh subscription link for the client, so the old link — and every device
     * on it — stops working; limits, expiry and counters stay. The row learns the new link (none from a panel that serves
     * none, on a server delivering configs alone) and, where its server delivers configs, the new configs, read at once:
     * the old ones died with the credentials, so a panel that fails to give them — or a server that delivers none now —
     * leaves none kept (null); the rotation stands all the same, and the customer reads them on the service's screen
     * later. The caller sends what it got — to the customer it read the service as, so a service handed to another
     * since, or no longer running, is not rotated. One the panel gave without an answer is found there and kept as any
     * other (foundRotated()).
     *
     * @throws ValidationException 422 on `status`: the service does not run, its panel cannot rotate, or it changed hands
     * @throws ChangeUnsureException it may have been rotated, and nobody can say — or it was, and the panel gives no new link
     * @throws ProviderException|ServiceBusyException it was not
     */
    public function rotateLink(Subscription $subscription): Subscription
    {
        if (!$this->rotatable($subscription)) {
            throw ValidationException::on('status', self::running($subscription) ? self::ROTATE_UNSUPPORTED : self::ROTATE_INACTIVE);
        }
        $owner = (int) $subscription->user_id;

        return $this->holding($subscription, function (Lease $lease) use ($subscription, $owner): Subscription {
            if ((int) $subscription->user_id !== $owner) {
                throw ValidationException::on('status', ServiceTransfers::MOVED_ON);
            }
            if (!self::running($subscription)) {
                throw ValidationException::on('status', self::ROTATE_INACTIVE);
            }
            $observed = now();
            $server = $subscription->server;
            $delivery = $server->delivery();
            try {
                $client = $this->held($lease, $server, static fn(ProviderInterface $panel): ClientInfo => $panel->rotateClientCredentials($subscription->remote_name));
            } catch (ProviderException $e) {
                $client = $this->foundRotated($subscription, $lease, $e);
            }
            // The old link is dead either way; without a new one there is nothing honest to keep where the link is handed over.
            if ($delivery->link() && $client->subscriptionUrl === null) {
                throw new ChangeUnsureException(new ProviderException("The panel rotated the credentials of {$subscription->remote_name} but serves no subscription link for it."));
            }
            $configs = null;
            if ($delivery->configs()) {
                // One more call to the panel: the hold renewed first, as held() does — a slow rotation may have used it
                // up. Lost meanwhile, record() still writes what the panel took.
                $lease->renew();
                try {
                    $configs = $this->configs->required($server, $subscription->remote_name);
                } catch (ProviderException $e) {
                    $this->logger->warning('Rotated the link of subscription {id} on {server}, but could not read its new config links: {message}', ['id' => $subscription->id, 'server' => $server->name, 'message' => $e->getMessage()]);
                }
            }
            // The panel's link, or none: a link the rotation killed is never kept — nor configs, whatever the server
            // delivers now (switched back to configs, it would hand out dead ones).
            $this->recording(function () use ($subscription, $client, $observed, $lease, $configs): void {
                if ($this->record($subscription, $client, $observed, $lease, ['subscription_url' => $client->subscriptionUrl])) {
                    self::keepConfigs($subscription, $configs);
                }
            }, $subscription);

            $this->logger->info('Rotated the link of subscription {id} on {server}', ['id' => $subscription->id, 'server' => $server->name]);

            return $subscription;
        });
    }

    /**
     * The held service's client once its rotation failed as `$e`, when its panel rotated it all the same. The link is what
     * tells, but not by being another one: Marzban, PasarGuard and Zagros sign a new link into every answer, and a panel's
     * subscription server may move. So the panel is asked whose each link is (ProviderInterface::findClientByLink()): the
     * row's no longer this client's and the new one its — rotated; the row's its still — not. Where neither can be said —
     * the panel does not answer, serves no link, or its connector finds no client by one («پنل سفارشی», Zagros), or the
     * link is new but its connector cannot say that the credentials are (ProviderException::maybeInPart()) —, what was read
     * is kept, the link as the panel has it now among it, and the change is unsure.
     *
     * @throws ChangeUnsureException
     * @throws ProviderException `$e`: it was not rotated
     */
    private function foundRotated(Subscription $subscription, Lease $lease, ProviderException $e): ClientInfo
    {
        $server = $subscription->server;
        $was = $subscription->subscription_url;
        $observed = now();
        $client = $this->lookAfter($e, $server, $subscription->remote_name);
        if ($client === null) {
            throw $e->beforeWrite();
        }
        $rotated = null;
        $link = $client ? $client->subscriptionUrl : null;
        if ($client && $link !== null && $was !== null) {
            // Up to two looks more: the hold for as long. One lost meanwhile, record() still writes what the panel took.
            $lease->renew();
            try {
                $rotated = match (true) {
                    $link === $was, $this->opens($server, $was, $client) => false,
                    !$e->maybeInPart() && $this->opens($server, $link, $client) => true,
                    default => null,
                };
            } catch (ProviderException) {
                // Unanswered: unsure.
            }
        }
        if ($rotated === false) {
            throw $e->beforeWrite();
        }
        if ($client && $rotated) {
            $this->logger->info('{server} gave client {name} a new link though it did not answer; it is recorded', ['server' => $server->name, 'name' => $subscription->remote_name]);

            return $client;
        }
        if ($client) {
            $this->apply($subscription, $client, $observed, $lease);
        }

        throw new ChangeUnsureException($e);
    }

    /**
     * Whether `$link` is the client's on its panel now; false too for a link with nothing in it to look for (a part
     * shorter than any a panel mints).
     *
     * @throws ProviderException
     */
    private function opens(Server $server, string $link, ClientInfo $client): bool
    {
        $carried = ClientLink::find($link);
        $owner = $carried !== null ? $this->findByLink($server, $carried) : null;

        // Marzban's family compares names whatever their case.
        return $owner !== null && strcasecmp($owner->name, $client->name) === 0;
    }

    /**
     * What the panel has of a client after a call about it failed as `$e` — null: no such client; false: it cannot be
     * asked —, when the call may have been done all the same (ProviderException::mayHaveBeenDone()).
     *
     * @throws ProviderException `$e`, when it did nothing for certain: the panel is not asked
     */
    private function lookAfter(ProviderException $e, Server $server, string $name): ClientInfo|false|null
    {
        return $e->mayHaveBeenDone() ? $this->lookFor($server, $name) : throw $e;
    }

    /**
     * The columns a service takes with a new owner, whichever way it changes hands — handed on (ServiceTransfers) or
     * added to their account by its link (adopt()): theirs, «تمدید خودکار» off (their wallet is theirs to commit), no name
     * of the last owner's own (`label`), nothing stamped as told (the reminders, the short wallet's notice: they have
     * heard nothing yet) — but that it is frozen, which the message of the handover says
     * (CustomerNotifier::serviceReceived()) —, and since when it is theirs (`owner_since`: a prorated refund counts only
     * their orders made since — RefundQuotes). Written in the transaction that changes the owner, with its report;
     * relabel() follows the commit.
     *
     * @return array{user_id: int, auto_renew: false, label: null, renewal_notified_at: null, expiry_reminded_at: null, traffic_reminded_at: null, owner_since: Carbon}
     */
    public static function newOwner(User $owner): array
    {
        return ['user_id' => $owner->id, 'auto_renew' => false, 'label' => null, 'renewal_notified_at' => null, 'expiry_reminded_at' => null, 'traffic_reminded_at' => null, 'owner_since' => Carbon::now()];
    }

    /**
     * What `prior_used_bytes` becomes with these terms — RefundQuotes reads a traffic count's whole as the quota plus it:
     * 0 for terms that start the count afresh (and `counted_used_bytes` with it); for terms that start the panel's
     * counters afresh and carry the count on (an ended service renewed with its traffic carried, a renewed period begun),
     * what the count used before them — usedBefore(), `$added` the traffic they bring —; for terms that leave the counters
     * alone, what a queued period whose end has passed takes away as they begin it (capLost(): ServiceTerms::renewal()
     * goes on from it), and else nothing to write.
     *
     * @return array{prior_used_bytes?: int, counted_used_bytes?: int}
     */
    private static function priorUsed(Subscription $row, ServiceTerms $terms, int $added = 0): array
    {
        $lost = self::capLost($row);

        return match (true) {
            $terms->restartsTraffic => ['prior_used_bytes' => 0, 'counted_used_bytes' => 0],
            $terms->resetCounters => ['prior_used_bytes' => self::usedBefore($row, $terms->totalBytes, $added)],
            $lost > 0 => ['prior_used_bytes' => $row->prior_used_bytes + $lost],
            default => [],
        };
    }

    /**
     * The traffic a queued period whose end has passed — NextPeriodTask yet to begin it — takes away of what is left: what
     * is left beyond the traffic queued (ServiceTerms::begun() caps it so); 0 for none.
     */
    private static function capLost(Subscription $row): int
    {
        $endsAt = $row->period_ends_at;
        $cap = $row->next_period_bytes;

        return $endsAt !== null && !$endsAt->isFuture() && $cap !== null ? max(0, ($row->remainingBytes() ?? 0) - $cap) : 0;
    }

    /**
     * What the row's traffic count has used — before the panel's counters last started afresh, and since, a queued period's
     * cap counting as used (capLost()) —: what a reset that ends the count keeps on its
     * order, and what a service brought back from its end had used then; 0 for unlimited traffic.
     */
    private static function countUsed(Subscription $row): int
    {
        return $row->traffic_limit_bytes > 0 ? $row->prior_used_bytes + $row->usedBytes() + self::capLost($row) : 0;
    }

    /**
     * A service that had ended — its time passed or its traffic used up, by the panel's numbers just read, or `$over` as
     * the row knew it before (a retry of a delivery half applied reads the counters it reset) — brought back by a change
     * (a renewal, extra traffic or time, days or traffic given): from now on only orders delivered since count towards a
     * prorated refund (`counted_from`), and what its traffic count had used is left out of their share
     * (`counted_used_bytes`; none once the change starts the count afresh, `$restartsTraffic`). Nothing for one that
     * still ran.
     *
     * @return array{counted_from?: Carbon, counted_used_bytes?: int}
     */
    private static function revived(Subscription $row, bool $restartsTraffic, bool $over = false): array
    {
        if (!$over && !$row->hasEnded()) {
            return [];
        }

        return ['counted_from' => Carbon::now(), 'counted_used_bytes' => $restartsTraffic ? 0 : self::countUsed($row)];
    }

    /**
     * What days, traffic or devices added by `$terms` — a gift's, or bought — write on the service's row.
     *
     * @return array<string, mixed>
     */
    private static function added(Subscription $row, ServiceTerms $terms, bool $over = false): array
    {
        return $terms->columns() + self::priorUsed($row, $terms) + self::revived($row, $terms->restartsTraffic, $over);
    }

    /**
     * What the row's traffic count used before the panel's counters start afresh with a quota of `$quota` (`$added` of it
     * new): what it had used before (`prior_used_bytes`), its quota, and what is new, less the quota it goes on with — so
     * the count's whole stays what it was, plus what is new, and what the new quota leaves out of what was left (a renewed
     * period's cap) counts as used.
     */
    private static function usedBefore(Subscription $row, int $quota, int $added = 0): int
    {
        return max(0, $row->prior_used_bytes + $row->traffic_limit_bytes + $added - $quota);
    }

    /**
     * Once the service has a new owner (newOwner(), or its customer's account merged into another): its client on the
     * panel takes their Telegram id and comment (ClientNaming::comment()), everything else as the panel has it — read,
     * then updated with the same quota, term and IP limit, switched on or off as it was. A client gone from its panel
     * marks the row deleted.
     *
     * Never fails the change of owner, which is committed already: a panel in backoff (not asked, so nobody waits out
     * its timeout), a panel that fails it, another change holding the service too long, or the service deleted
     * meanwhile is logged — the next change of the service on its panel writes them all the same, since every spec()
     * reads the service's customer.
     */
    public function relabel(Subscription $subscription): void
    {
        if ($subscription->server->isBackingOff()) {
            $this->notRelabelled($subscription, 'its panel is in backoff');

            return;
        }

        try {
            $this->holding($subscription, function (Lease $lease) use ($subscription): void {
                $client = $this->read($subscription, $lease);
                if ($client === null) {
                    return;
                }

                $observed = now();
                // As the panel has it, the owner aside: a lost answer could not tell if it took this (update()).
                $spec = $this->specOf($subscription, $subscription->remote_name, $client->totalBytes, $client->expiry, $subscription->ip_limit, $client->enabled);
                $updated = $this->held($lease, $subscription->server, static fn(ProviderInterface $panel): ClientInfo => $panel->updateClient($spec));
                $this->record($subscription, $updated, $observed, $lease);
                $this->logger->info('Subscription {id} ({name}) now names user {user} on {server}', ['id' => $subscription->id, 'name' => $subscription->remote_name, 'user' => $subscription->user_id, 'server' => $subscription->server->name]);
            });
        } catch (ProviderException|ServiceBusyException|ModelNotFoundException $e) {
            $this->notRelabelled($subscription, $e->getMessage());
        }
    }

    /**
     * relabel() each of the customer's services still on a panel — only those of `$ids` when given —, oldest first: once
     * their clients should name them otherwise (another account merged into theirs, a Telegram account linked or taken
     * off).
     *
     * @param list<int>|null $ids
     */
    public function relabelServicesOf(User $owner, ?array $ids = null): void
    {
        $services = Subscription::acrossShops()->where('user_id', $owner->id)->where('status', '!=', SubscriptionStatus::Deleted->value)
            ->when($ids !== null, static fn(Builder $query) => $query->whereKey($ids))->with('server')->orderBy('id')->get();
        foreach ($services as $service) {
            $this->relabel($service->setRelation('user', $owner));
        }
    }

    /** A relabel() that did not reach the panel, logged: the change of owner stands. */
    private function notRelabelled(Subscription $subscription, string $why): void
    {
        $this->logger->warning('Subscription {id} ({name}) has a new owner, but its client on {server} does not name them yet: {message}', [
            'id' => $subscription->id,
            'name' => $subscription->remote_name,
            'server' => $subscription->server->name,
            'message' => $why,
        ]);
    }

    /**
     * Switch the client off (or back on) on the panel, then the row: active → disabled (stamped), disabled → active.
     * False when the service is no longer in the state the switch is for (someone just did it). Switched back on, a
     * metered service its balance switched off (`meter_off_at`) stays off on its panel until a top-up (Meter): support's
     * mark alone goes, and the days it is off for its balance count afresh from now (Meter::offForBalanceSince()). A
     * metered service's row keeps what its panel now has (`meter_panel_off`). A switch the panel gave no answer to is
     * looked for there: made, it is kept as any other. The row's move is tried again on a deadlock (Ledger::ATTEMPTS): the
     * state is in an index the owner leads, which a merge of the owner's accounts writes at that moment. A renewal or an
     * extra the panel took with the client left off is never switched on by a switch-off: it is recorded once that is made
     * (settle()), the service staying off — whatever breaks as it is recorded is logged, the switch being made.
     *
     * @throws ChangeUnsureException the switch may have been made, and nobody can say: the row stays, and asked again it is made once
     * @throws ProviderException|ServiceBusyException it was not
     */
    public function setEnabled(Subscription $subscription, bool $enabled): bool
    {
        return $this->holding($subscription, function (Lease $lease) use ($subscription, $enabled): bool {
            if ($subscription->status !== ($enabled ? SubscriptionStatus::Disabled : SubscriptionStatus::Active)) {
                return false;
            }

            // Switched back on while its balance keeps it off: its client stays off, as support's switch left it.
            $on = $enabled && $subscription->meter_off_at === null;
            if ($on || !$enabled || !$subscription->meter_panel_off) {
                try {
                    $this->switchClient($subscription, $lease, $on);
                } catch (ProviderException $e) {
                    $client = $this->lookAfter($e, $subscription->server, $subscription->remote_name);
                    if ($client === false) {
                        throw new ChangeUnsureException($e);
                    }
                    // Used up, it is off by its panel's own hand, whatever it was switched to.
                    if ($client === null || ($client->enabled !== $on && !($on && self::usedUp($client, Carbon::now())))) {
                        throw $e->beforeWrite();
                    }
                }
                self::heldYet($lease);
            }
            $panel = $subscription->isMetered() ? ['meter_panel_off' => !$on] + ($enabled && $subscription->meter_off_at !== null ? ['meter_off_at' => now()] : []) : [];

            $switched = $this->db->transaction(static fn(): bool => $enabled
                ? Transitions::move($subscription, 'status', [SubscriptionStatus::Disabled], SubscriptionStatus::Active, ['disabled_at' => null] + $panel)
                : Transitions::move($subscription, 'status', [SubscriptionStatus::Active], SubscriptionStatus::Disabled, ['disabled_at' => now()] + $panel), Ledger::ATTEMPTS);
            if ($switched && !$enabled) {
                try {
                    $this->settle($subscription, $lease);
                } catch (\Throwable $e) {
                    // The switch is made whatever broke, and never told as failed; the service's next change settles it.
                    $expected = $e instanceof ProviderException || $e instanceof ServiceBusyException;
                    $this->logger->log($expected ? LogLevel::WARNING : LogLevel::ERROR, 'Subscription {id} was switched off; what an order may have on its panel is not settled yet: {message}', ['id' => $subscription->id, 'message' => $e->getMessage()] + ($expected ? [] : ['exception' => $e]));
                }
            }

            return $switched;
        }, runs: $enabled);
    }

    /**
     * Switch the held service's client on or off on its panel. A metered one is switched on by an update with no cap and
     * no end date (specOf()): one set there by hand is what its panel switched it off for, and would again.
     *
     * @throws ProviderException|ServiceBusyException
     */
    private function switchClient(Subscription $subscription, Lease $lease, bool $on): void
    {
        $spec = $on && $subscription->isMetered() ? $this->specOf($subscription, $subscription->remote_name, 0, Expiry::never(), $subscription->ip_limit, true) : null;
        $this->held($lease, $subscription->server, static function (ProviderInterface $panel) use ($subscription, $spec, $on): void {
            $spec !== null ? $panel->updateClient($spec) : $panel->setClientEnabled($subscription->remote_name, $on);
        });
    }

    /**
     * The meter's switch (Meter::follow()), held as every change is: a metered service's client brought to what
     * Subscription::runs() says when the panel's last word (`meter_panel_off`, which every read keeps) is another —
     * whoever switched it there: one switched on by hand goes off again, one its panel cut off for a cap or an end date set
     * there by hand comes on without either (switchClient()). The client is read back, so the row keeps what the panel made
     * of it and what it used up to the switch is metered (the caller charges it). True once switched off, false once on;
     * null when its panel was not asked: no change to make, the panel in backoff, the service busy or gone.
     *
     * @throws ProviderException when its panel fails the switch, or takes it and its client reads back as it was
     */
    public function followMeter(Subscription $subscription): ?bool
    {
        if (!$subscription->isMetered() || $subscription->meter_panel_off === !$subscription->runs() || $subscription->server->isBackingOff()) {
            return null;
        }

        try {
            return $this->holding($subscription, function (Lease $lease) use ($subscription): ?bool {
                $off = !$subscription->runs();
                // The server as it is now, not as a list read it: one that failed the switch before this is not waited out again.
                if ($subscription->status === SubscriptionStatus::Deleted || $subscription->meter_panel_off === $off || $subscription->server->isBackingOff()) {
                    return null;
                }
                try {
                    $this->switchClient($subscription, $lease, !$off);
                } catch (NotFoundException) {
                    $this->apply($subscription, null, now(), $lease);

                    return null;
                }
                // Read back: the row keeps the panel's word (`meter_panel_off`), and the bytes up to the switch.
                if ($this->read($subscription, $lease) === null) {
                    return null;
                }
                if ($subscription->meter_panel_off !== $off) {
                    throw new PanelApiException($off ? self::STAYS_ON : self::STAYS_OFF, 200, '');
                }
                $this->logger->info('Metered subscription {id} ({name}) was switched {state} on {server}', ['id' => $subscription->id, 'name' => $subscription->remote_name, 'state' => $off ? 'off' : 'on', 'server' => $subscription->server->name]);

                return $off;
            });
        } catch (ServiceBusyException|ModelNotFoundException) {
            return null;
        }
    }

    /**
     * Switch the client of a service frozen with its server (ServerFreezes) off on its panel: read first — one off already,
     * by a try whose answer was lost or its own panel, is left so —, switched, and read back, so the row keeps what it used
     * up to the switch and that it is off (`frozen_off`). A renewal or an extra the panel took without its record is
     * recorded first, its client left as it is. Nothing for one that runs again meanwhile, or whose client is gone: the row
     * is marked deleted.
     *
     * @throws ProviderException when its panel fails the switch, or takes it and its client reads back on
     * @throws ServiceBusyException
     * @throws ModelNotFoundException when the service is gone
     */
    public function freeze(Subscription $subscription): void
    {
        $this->holding($subscription, function (Lease $lease) use ($subscription): void {
            if (!$subscription->isFrozen() || $subscription->frozen_off || !$subscription->server->isFrozen()) {
                return;
            }
            // Off already, or gone: the read wrote it down.
            if ($this->read($subscription, $lease)?->enabled !== true) {
                return;
            }
            try {
                $this->switchClient($subscription, $lease, false);
            } catch (NotFoundException) {
                $this->apply($subscription, null, now(), $lease);

                return;
            }
            if ($this->read($subscription, $lease)?->enabled === true) {
                throw new PanelApiException(self::STAYS_ON, 200, '');
            }
            $this->logger->info('Subscription {id} ({name}) was frozen on {server}', ['id' => $subscription->id, 'name' => $subscription->remote_name, 'server' => $subscription->server->name]);
        }, runs: false);
    }

    /**
     * Run a frozen service again with what was left of it (ServiceTerms::standing()): its end, as far ahead as it was when
     * it was frozen, sent to its panel with its client switched on, and the row's dates written with the answer. A metered
     * one has no term, and is switched on unless its balance keeps it off (its days off for that count afresh from now, as
     * setEnabled() has it). Until its panel has taken it, and its client is on, the service stays frozen, and loses nothing
     * meanwhile. Nothing for one that is not frozen any more, for one of a server whose services are — frozen again
     * meanwhile —, or whose client is gone: the row is marked deleted.
     *
     * @throws ProviderException when its panel fails it, or takes it and its client reads back off
     * @throws ServiceBusyException
     * @throws ModelNotFoundException when the service is gone
     */
    public function thaw(Subscription $subscription): void
    {
        $this->holding($subscription, function (Lease $lease) use ($subscription): void {
            if (!$subscription->isFrozen() || $subscription->server->isFrozen() || $this->read($subscription, $lease) === null) {
                return;
            }
            if ($subscription->isMetered()) {
                $this->thawMetered($subscription, $lease);
            } else {
                $this->applyTerms($subscription, ServiceTerms::standing($subscription), $lease, self::thawed($subscription, now()), enabled: true, comesOn: true);
            }
            $this->logger->info('Subscription {id} ({name}) runs again on {server}', ['id' => $subscription->id, 'name' => $subscription->remote_name, 'server' => $subscription->server->name]);
        });
    }

    /**
     * thaw() of a held metered service.
     *
     * @throws ProviderException|ServiceBusyException
     */
    private function thawMetered(Subscription $subscription, Lease $lease): void
    {
        $off = $subscription->meter_off_at !== null;
        if (!$off) {
            $this->switchClient($subscription, $lease, true);
        }
        $observed = now();
        $this->stillHeld($lease);
        $client = $this->clientBy($subscription->server, $subscription->remote_name);
        if ($client === null) {
            $this->apply($subscription, null, $observed, $lease);

            return;
        }
        if (!$off && !$client->enabled) {
            throw new PanelApiException(self::STAYS_OFF, 200, '');
        }
        $this->recording(function () use ($subscription, $client, $observed, $lease): void {
            $this->record($subscription, $client, $observed, $lease, self::thawed($subscription, $observed));
        }, $subscription);
    }

    /**
     * What the row of a frozen service has once it runs again, from `$at` (THAWED). A metered one its balance keeps off has
     * its days off counted afresh from then — and, its balance having run out while it was frozen, when its customer was
     * told nothing of it, is one whose customer is to be told (ServerFreezes::tell(), by `freeze_told_at`).
     *
     * @return array<string, mixed>
     */
    private static function thawed(Subscription $subscription, Carbon $at): array
    {
        $off = $subscription->meter_off_at;

        return self::THAWED + match (true) {
            $off === null => [],
            $subscription->frozen_at !== null && $off->gte($subscription->frozen_at) => ['meter_off_at' => $at, 'freeze_told_at' => $at],
            default => ['meter_off_at' => $at],
        };
    }

    /**
     * Move the service to another server: a new client there with what is left (the remaining traffic as its quota, the
     * same deadline, or the same pending term) — under the name ClientNaming::nameOn() gives it, or the customer's next
     * while the target's panel has a client by that name already (named()) —, then the old client deleted and the row
     * pointed at the new one. The old panel is read first so what is left is current. With `$leavePrevious` (that panel
     * is out of reach) it is not contacted: the row's last numbers are carried over and the old client stays there. A
     * delete the old panel refuses takes the new client back — nothing moved —, unless the old client is found switched
     * off all the same: then the move stands and the old one is left behind, written down.
     *
     * What the customer gets there follows the target's delivery («تحویل سرویس»), as a sale's does (create()): a target
     * that hands over the link must give the new client one, one that hands over configs alone must give it some (read
     * before the old client is touched), one that hands over the username and password must give them — else the new
     * client goes back and nothing moved, a panel's failure kept behind the reason (a target out of reach holds a batch
     * move: ServerMigrations). One that hands over both moves without configs it fails to give: the link carries them.
     * The row takes the target's link (none from a panel that serves none), its username and password (none from a panel
     * that gives none: the previous panel's are never kept) and its configs (none from a target that delivers none, or
     * gave none).
     *
     * A call that may have been done though no answer came (ProviderException::mayHaveBeenDone(): a timeout) is asked
     * about on its panel, so a customer is never left with no service, nor a client made twice: the old client's delete —
     * gone, the move stands; still there, the new client goes back; no answer, the move stands and the old client is left
     * behind —, and the new client's making (makeOn()). Each client the move leaves on a panel — the old one it did not
     * delete, in the transaction that points the row at the new one so its record stands or falls with the move; a new
     * one a panel did not say it made, or would not take back — is written down (leave()), of the job that moved it
     * (`$by`) or of none, to be removed once that panel answers (ServerMigrations): a client the customer still has the
     * link of would be a second service.
     *
     * A failure to point the row at the new client takes it back only while it is nobody's (the service was deleted
     * meanwhile) or the old one is still the customer's (`$leavePrevious`); once the old one is gone, or may be, the new
     * one is all the customer has, and it is kept. The move itself is written down on the service before the old client is
     * asked to go (KeptMove): a process that dies between there and the row's own write leaves it for the next change of
     * the service, its sync or the clean-up of what moves leave behind to finish (settleMove()). It stays written down
     * until the customer was told, when the caller tells them (`$tells`, or a job's `notify`:
     * CustomerNotifier::serviceMoved() right after this): one that dies before leaves that to them too.
     *
     * A move cut short before this one is finished first. One that cannot be — its server silent, or the client on neither
     * — stops this one too, but with `$leavePrevious`: a rescue goes on from the row's last numbers, to the service's own
     * server as well (moveHeld()), the cut move kept until it lands and its client left among those to remove
     * (settleOrLeave()).
     *
     * Only an active service moves, and only while it has something left — one frozen with its server too: on the other it
     * runs again, with what was left of it —, or, with `$switchedOff`, one support switched
     * off too: its new client is made switched off, and it stays so — as is one its balance switched off
     * (runsElsewhere()). With `$from`, only while it is still on that server (a batch chose it there; someone may have
     * moved it since). A metered service's usage on the old client, as read first, is charged (Meter::settle()) before
     * the new one is made; its meter goes on from the new client's count — what a rescue never read on the old panel is
     * not charged.
     *
     * @throws NoServerAvailableException when the target cannot take the service, or its traffic limit
     * @throws MoveException naming the step that failed
     * @throws ServiceBusyException
     * @throws ModelNotFoundException when the service is gone
     */
    public function move(Subscription $subscription, Server $target, bool $leavePrevious, bool $switchedOff = false, ?Server $from = null, ?ServerMigration $by = null, bool $tells = false): void
    {
        try {
            $this->holding($subscription, function (Lease $lease) use ($subscription, $target, $leavePrevious, $switchedOff, $from, $by, $tells): void {
                $cut = $leavePrevious && $this->settleOrLeave($subscription, $lease, $target);
                $this->moveHeld($subscription, $lease, $target, $leavePrevious, $cut, $switchedOff, $from, $by, $by->notify ?? $tells);
            }, $target, asks: !$leavePrevious, settlesMove: !$leavePrevious);
        } catch (ProviderException $e) {
            // The old panel failed as a renewal unrecorded there was to be settled first (settle()) — or, of a move cut
            // short before this one, the server that one was to (settleMove()).
            throw MoveException::previousServer(self::movingTo($subscription)[0] ?? $subscription->server, $e);
        }
    }

    /**
     * move() of the held service; `$told` says whether its customer is to be told by the caller, `$cut` whether a move cut
     * short was just left where it is (settleOrLeave()): only then may the service be made anew on the server it is on —
     * its client may be gone from it. Any other time that would be a second client beside one that works.
     *
     * @throws NoServerAvailableException|MoveException|ServiceBusyException|ModelNotFoundException
     */
    private function moveHeld(Subscription $subscription, Lease $lease, Server $target, bool $leavePrevious, bool $cut, bool $switchedOff, ?Server $from, ?ServerMigration $by, bool $told): void
    {
        // A move before this one whose customer is still to be told: they are told of this one, or of that one should this fail.
        $before = KeptMove::of($subscription->moving);
        $owed = $before?->owed();
        $left = static function (Server $server, string $name) use ($subscription, $by): void {
            self::leave($server, $name, $subscription, $by?->id);
        };
        $source = $subscription->server;
        $previous = $subscription->remote_name;
        if ($source->id === $target->id && !$cut) {
            throw MoveException::service('این سرویس از قبل روی همین سرور است.');
        }
        if ($from !== null && $source->id !== $from->id) {
            throw MoveException::service("سرویس {$previous} دیگر روی سرور «{$from->name}» نیست.");
        }
        // Made anew on its own server, its traffic limit is no new one there (SubscriptionActions::unheld()'s rule).
        $elsewhere = $source->id !== $target->id;
        $inbounds = $this->selector->moveTarget($subscription->plan, $target, $subscription->isMetered(), limited: $elsewhere && !$subscription->isMetered() && $subscription->traffic_limit_bytes > 0);

        // What is left, as the old panel says now.
        $was = null;
        if (!$leavePrevious) {
            try {
                $was = $this->read($subscription, $lease);
            } catch (ProviderException $e) {
                throw MoveException::previousServer($source, $e);
            }
        }
        $movable = $subscription->isInForce() || ($switchedOff && $subscription->status === SubscriptionStatus::Disabled);
        if (!$movable || $subscription->isExpiredByTime() || $subscription->isExpiredByTraffic()) {
            throw MoveException::service("سرویس {$previous} دیگر فعال نیست؛ چیزی برای انتقال نمانده.");
        }
        // Asked again where no traffic limit is held: the old panel's word may have given the service one, or a renewal
        // that brings one been ordered, since the move was allowed. No refusal of the service's own (MoveException): a
        // batch would pass it by without the reason.
        $unheld = $elsewhere && !$this->providers->holdsQuota($target) ? SubscriptionActions::limitRefusal($subscription) : null;
        if ($unheld !== null) {
            throw new NoServerAvailableException(sprintf('«%s»: %s', $target->name, $unheld));
        }
        // A metered service's usage on its old client, as just read, charged before the client changes.
        if ($subscription->isMetered()) {
            if (self::unsure($subscription, $was)) {
                throw MoveException::service("مصرف سرویس {$previous} روی پنل یک‌باره خیلی زیاد شده است و باید یک بار دیگر خوانده شود؛ یک دقیقه دیگر دوباره امتحان کنید.");
            }
            $this->meter()->settle($subscription);
        }
        // The new client counts afresh from what is left: what the count used so far is kept on the row.
        $prior = self::usedBefore($subscription, $subscription->remainingBytes() ?? 0);

        $observed = now();
        [$client, $configs, $made] = $this->makeMoved($subscription, $lease, $target, $inbounds, $left);

        // The log's line of an old client its panel did not delete, or may not have; null once it is gone.
        $undeleted = null;
        $move = KeptMove::to($target->id, $client, $prior, self::reading($client), $made->id, $by, $owed);
        if (!$lease->renew()) {
            // Another change took the service meanwhile: the old client is that one's, and what it gave is not on the new one.
            $this->takeBackMoved($target, $client->name, $left, $made);

            throw new ServiceBusyException();
        }
        if (!$leavePrevious) {
            // From here the new client may be all the customer has: whoever comes after a process that dies now goes on
            // with the move (settleMove()), the clean-up of what it may leave behind among them.
            self::keepMove($subscription, $move);
            $this->logger->info('Subscription {id} has client {name} on {to} now; its client {previous} on {from} is deleted next', ['id' => $subscription->id, 'name' => $client->name, 'to' => $target->name, 'previous' => $previous, 'from' => $source->name]);
            try {
                $undeleted = $this->dropPrevious($lease, $source, $previous, wasOn: $was->enabled ?? $subscription->runs());
            } catch (MoveException|ServiceBusyException $e) {
                // Undone only while the service is this move's: whoever took it meanwhile finishes the move instead.
                if ($lease->write(['moving' => null])) {
                    self::keepMove($subscription, $before);
                    $this->takeBackMoved($target, $client->name, $left, $made);
                }

                throw $e;
            }
        }

        try {
            $this->land($subscription, $lease, $target, $client, $configs, $observed, $move, leftOld: $leavePrevious || $undeleted !== null, told: $told || $owed !== null, unasked: $leavePrevious);
        } catch (ModelNotFoundException $e) {
            // The service was deleted while it moved: its new client is nobody's.
            $this->takeBackMoved($target, $client->name, static function (Server $server, string $name) use ($by): void {
                self::leave($server, $name, null, $by?->id);
            }, $made);

            throw $e;
        } catch (\Throwable $e) {
            if ($leavePrevious) {
                // The old client is where it was, and the row still names it: nothing moved.
                $this->takeBackMoved($target, $client->name, $left, $made);
            } else {
                // The old client is gone, or may be: the new one is the only service the customer has, and the move is
                // kept for the next change or the task to finish (settleMove()) — which has the service now, when it was lost.
                $this->logger->log($e instanceof ServiceBusyException ? LogLevel::WARNING : LogLevel::ERROR, 'Subscription {id} was moved to {to} as client {name}, but the shop could not point it there: {message}; its client on {from} is gone or may be, so the new one is kept and the move finished later', [
                    'id' => $subscription->id,
                    'to' => $target->name,
                    'name' => $client->name,
                    'message' => $e->getMessage(),
                    'from' => $source->name,
                ]);
            }

            throw $e;
        }
        $subscription->setRelation('server', $target);

        $this->logger->info('Moved subscription {id} from {from} to {to}{left}', [
            'id' => $subscription->id,
            'from' => $source->name,
            'to' => $target->name,
            'left' => $leavePrevious ? ' (the old client was left on the previous server)' : '',
        ]);
        if ($undeleted !== null) {
            $this->logger->warning($undeleted, ['server' => $source->name, 'name' => $previous, 'id' => $subscription->id]);
        }
    }

    /**
     * The held service pointed at its new client, in one transaction with all a move writes: the target's link, or none (a
     * link of the previous server's is no longer the customer's), its username and password, or none, its configs, or
     * none; what was sent to the old panel and not recorded let go (forgetPending(), `$unasked`: that panel was not asked
     * about it); the new client no longer one the move may have left, and the old one written down when it may be on its
     * panel still (`$leftOld`); the job's count; and, for a customer who is told of it (`$told`), that they are still to be
     * (KeptMove::landed()). Only while the service is still held: the move is kept, so whoever took the service from one
     * asleep at a panel finished it, and may have changed the service since, or moved it on.
     *
     * @param list<string>|null $configs
     * @throws ServiceBusyException the move is another change's to finish, or finished
     * @throws ModelNotFoundException when the service is gone meanwhile
     */
    private function land(Subscription $subscription, Lease $lease, Server $target, ClientInfo $client, ?array $configs, Carbon $observed, KeptMove $move, bool $leftOld, bool $told, bool $unasked = false): void
    {
        [$source, $previous] = [$subscription->server, $subscription->remote_name];
        $held = false;
        $this->recording(function () use ($subscription, $lease, $target, $client, $configs, $observed, $move, $leftOld, $told, $unasked, $source, $previous, &$held): void {
            // The row is locked by it: nobody takes the service until all of this is written.
            $held = $lease->renew();
            if (!$held) {
                return;
            }
            // A metered service's meter goes on from the new client's count as it was made: the old one's was read already.
            $meter = $subscription->isMetered() ? ['meter_counter_bytes' => $move->counter, 'meter_panel_off' => !$subscription->runsElsewhere()] : [];
            $this->record($subscription, $client, $observed, $lease, [
                'server_id' => $target->id,
                'remote_name' => $client->name,
                'prior_used_bytes' => $move->prior,
                'subscription_url' => $client->subscriptionUrl ?? $move->link,
                'credentials' => null,
                'ip_limit' => $this->devicesOf($subscription, $client->ipLimit, $target),
            ] + $meter + ($subscription->isFrozen() ? self::thawed($subscription, $observed) + ['freeze_told_at' => null] : []));
            self::keepMove($subscription, $told ? $move->landed(Carbon::now()->getTimestamp()) : null);
            ServiceCredentials::keep($subscription, $move->credentials($client->credentials));
            self::keepConfigs($subscription, $configs);
            self::forgetPending($subscription, $unasked);
            $this->passGifts($this->maybeGiven($subscription));
            MigrationLeftover::query()->whereKey($move->leftover)->delete();
            if ($leftOld) {
                self::leave($source, $previous, $subscription, $move->job);
            }
            // Counted with the move, by the job's key: a job whose process dies here has counted what it moved. One
            // finished after its job had given it up (ServerMigrations::cutShort()) stays among the failed.
            if ($move->job !== null && !MigrationFailure::query()->where('migration_id', $move->job)->where('subscription_id', $subscription->id)->exists()) {
                ServerMigration::query()->whereKey($move->job)->increment('moved');
            }
        }, $subscription);
        if (!$held) {
            $this->stillHeld($lease);
        }
    }

    /** Whether a move of the service is kept, one no longer readable (another APP_KEY) too: written() asks the column. */
    private static function isMoving(Subscription $subscription): bool
    {
        return $subscription->getRawOriginal('moving') !== null;
    }

    /** Write down the move of the held service that is past undoing (KeptMove); null: there is none any more. */
    private static function keepMove(Subscription $subscription, ?KeptMove $move): void
    {
        $subscription->moving = $move?->toArray();
        $subscription->save();
    }

    /**
     * A move of the held service whose process died — or whose record the database refused — once it was about to delete
     * the old client (KeptMove): nobody knows whether it did, so the move is finished, never taken back. The target is
     * asked for the new client: there, the service is pointed at it as the move would have (land()), the old client written
     * down to be removed from its panel, or found gone there, and the customer sent the new link as the move's owner chose.
     * Not there any more: goneFromTarget(). A move that landed, its customer not told within TOLD_WITHIN: whoever moved it
     * died, and they are told now. `$answered` is set once the target said what it has.
     *
     * @throws NotFoundException when the service's client is on neither server
     * @throws ProviderException when a server that may have it alone cannot be asked: no change but a rescue goes on
     * @throws ServiceBusyException
     */
    private function settleMove(Subscription $subscription, Lease $lease, bool &$answered = false): void
    {
        $move = $this->keptMove($subscription, $lease);
        if ($move === null) {
            return;
        }
        if ($move->landedAt !== null) {
            if ($move->landedAt <= Carbon::now()->getTimestamp() - self::TOLD_WITHIN) {
                $this->tellMoved($subscription, $lease);
            }

            return;
        }
        $target = Server::query()->find($move->server);
        $observed = now();
        $client = $target === null ? null : $this->clientOn($lease, $target, $move->name);
        $answered = true;
        if ($target === null || $client === null) {
            $this->goneFromTarget($subscription, $lease, $move, $target);

            return;
        }
        $configs = $target->delivery()->configs() && $subscription->runsElsewhere() ? $this->madeConfigs($target, $client->name)[0] : null;
        $from = $subscription->server->name;
        $this->land($subscription, $lease, $target, $client, $configs, $observed, $move, leftOld: true, told: $move->tell);
        $subscription->setRelation('server', $target);
        $this->logger->warning('Subscription {id}: a move from {from} to {to} was cut short; it is finished now, on client {name}', ['id' => $subscription->id, 'from' => $from, 'to' => $target->name, 'name' => $client->name]);
        if ($move->tell) {
            $this->tellMoved($subscription, $lease);
        }
    }

    /**
     * A move cut short whose new client is not on its target (`$to`; null: that server is gone from the shop) — deleted by
     * hand, or the panel rebuilt. The service's own client still on its panel, the move is let go: nothing moved. That one
     * gone too, the customer has nothing: the move stays kept, so the service is not taken for one its panel deleted, and
     * the owner is told once, to rescue it (settleOrLeave()) or delete it — unless it has ended, and there is nothing to
     * rescue.
     *
     * @throws NotFoundException when it is on neither server
     * @throws ProviderException when its own panel cannot be asked
     * @throws ServiceBusyException
     */
    private function goneFromTarget(Subscription $subscription, Lease $lease, KeptMove $move, ?Server $to): void
    {
        $from = $subscription->server;
        $words = ['id' => $subscription->id, 'name' => $move->name, 'server' => $to->name ?? "server #{$move->server}", 'from' => $from->name];
        if ($subscription->status === SubscriptionStatus::Deleted || $subscription->hasEnded() || $this->clientOn($lease, $from, $subscription->remote_name) !== null) {
            self::keepMove($subscription, $move->letGo());
            $this->logger->warning('Subscription {id}: a move cut short left its client {name} on {server}, which is not there any more; the service stays on {from}', $words);

            return;
        }
        if (!$move->lost) {
            self::keepMove($subscription, $move->lost());
            $this->logger->error('Subscription {id}: a move from {from} to {server} was cut short, and its client is on neither; it waits to be rescued or deleted', $words);
            $this->reports->serviceLost($subscription->remote_name, $from, $to);
        }

        throw new NotFoundException("Client {$subscription->remote_name} of subscription #{$subscription->id} is neither on {$from->name} nor on {$words['server']}, where a move of it was cut short.");
    }

    /**
     * A rescue's settleMove(): a move cut short that cannot be finished — its server cannot be asked, or the client is on
     * neither — is left where it is, for the rescue to go on from the row: true then. It stays kept until the rescue lands
     * (land()): one that fails too leaves the service as it was, never taken for gone. A rescue to the very server that
     * cannot be asked does not go on.
     *
     * @throws ProviderException|ServiceBusyException
     */
    private function settleOrLeave(Subscription $subscription, Lease $lease, Server $target): bool
    {
        $answered = false;
        try {
            $this->settleMove($subscription, $lease, $answered);

            return false;
        } catch (ProviderException $e) {
            if (!$answered && in_array($target->id, array_map(static fn(Server $to): int => $to->id, self::movingTo($subscription)), true)) {
                throw $e;
            }
            $this->logger->warning('Subscription {id}: a move of it cut short cannot be finished, so the rescue to {to} goes on without it: {message}', ['id' => $subscription->id, 'to' => $target->name, 'message' => $e->getMessage()]);

            return true;
        }
    }

    /**
     * Whether a move of the service was cut short and nobody has finished it yet: not one under way, nor one that landed.
     * Until its server answers, the service may be made anew on its own server (moveHeld()), which the screens then offer.
     */
    public static function isCutShort(Subscription $subscription): bool
    {
        return self::isMoving($subscription) && KeptMove::of($subscription->moving)?->landedAt === null
            && ($subscription->leased_until === null || $subscription->leased_until->isPast());
    }

    /** Whether a move of the service cut short waits for a server left alone for now (backoff): a rescue is its way out. */
    public static function waitsForSilentServer(Subscription $subscription): bool
    {
        return self::isCutShort($subscription)
            && array_filter(self::movingTo($subscription), static fn(Server $to): bool => $to->isBackingOff()) !== [];
    }

    /**
     * The move kept of the held service; null for none. One that can no longer be read (another APP_KEY) is known by the
     * client it was making, which is among those a move may leave behind until it lands: while the service's own client is
     * on its panel nothing of the move is needed, and it is let go; once that is gone, the new one is all the customer
     * has. What its panel shows only as it makes a client is lost then.
     *
     * @throws ProviderException|ServiceBusyException
     */
    private function keptMove(Subscription $subscription, Lease $lease): ?KeptMove
    {
        $move = KeptMove::of($subscription->moving);
        if ($move !== null || !self::isMoving($subscription)) {
            return $move;
        }
        $made = MigrationLeftover::pending()->where('subscription_id', $subscription->id)->where('server_id', '!=', $subscription->server_id)->latest('id')->first();
        if ($made === null || $this->clientOn($lease, $subscription->server, $subscription->remote_name) !== null) {
            self::keepMove($subscription, null);

            return null;
        }

        return new KeptMove($made->server_id, $made->remote_name, self::usedBefore($subscription, $subscription->remainingBytes() ?? 0), 0, null, null, null, $made->id, null, true);
    }

    /**
     * The client by that name on a server's panel, asked before anything of the held service is sent; the service is held
     * still once it answered, for what is written by the answer.
     *
     * @throws ProviderException when it cannot be asked, for want of its connector too
     * @throws ServiceBusyException
     */
    private function clientOn(Lease $lease, Server $server, string $name): ?ClientInfo
    {
        if (!$this->providers->has($server->driver)) {
            throw new ProviderException("The connector of {$server->name} is not in this installation.");
        }

        $this->stillHeld($lease);
        $client = ProviderException::readBefore(fn(): ?ClientInfo => $this->clientBy($server, $name));
        $this->stillHeld($lease);

        return $client;
    }

    /** The customer sent what they connect with after a move; a failure of it never stops what the service was held for. */
    private function tellMoved(Subscription $subscription, Lease $lease): void
    {
        try {
            $this->container->get(CustomerNotifier::class)->serviceMoved($subscription);
        } catch (\Throwable $e) {
            $this->logger->error('The customer of subscription {id} was not told that it moved to {server}: {message}', ['id' => $subscription->id, 'server' => $subscription->server->name, 'message' => $e->getMessage(), 'exception' => $e]);
            $lease->write(['moving' => null]);
        }
    }

    /**
     * A service whose move to `$server` has not landed — at work, or cut short —, and whose only client may be there: the
     * server must stay. Asked under the lock of the server's row: a move writes its client down there, which takes it too,
     * before the panel is asked.
     */
    public static function movingOnto(Server $server): ?Subscription
    {
        $made = MigrationLeftover::pending()->where('server_id', $server->id)->whereNotNull('subscription_id')->pluck('subscription_id')->all();
        $services = Subscription::acrossShops()->where('server_id', '!=', $server->id)
            ->where(static fn(Builder $moving) => $moving->whereNotNull('moving')
                // Not written down on the service until its client is made: held meanwhile.
                ->orWhere(static fn(Builder $held) => $held->whereKey($made)->where(Lease::UNTIL, '>', now())))
            ->orderBy('id')->get();

        return $services->first(static function (Subscription $service) use ($server, $made): bool {
            $move = KeptMove::of($service->moving);

            return match (true) {
                $move === null => in_array($service->id, $made, true),
                // It landed, and says nothing of another at work since.
                $move->landedAt !== null => in_array($service->id, $made, true) && $service->leased_until?->isFuture() === true,
                default => $move->server === $server->id,
            };
        });
    }

    /**
     * Finish a move of the service that was cut short (settleMove()), at once or not at all: whether the service is on
     * another server than it was. What asks before anything else has changed it: the job that was moving it, the sync, its
     * own screen.
     *
     * @throws ProviderException when a server that may have its client cannot be asked, or neither has it (goneFromTarget())
     * @throws ServiceBusyException while another change holds the service: the move itself, still under way
     * @throws ModelNotFoundException when the service is gone
     */
    public function finishMove(Subscription $subscription): bool
    {
        $was = $subscription->server_id;
        $lease = Lease::take($subscription, self::holdSeconds($subscription->server, ...self::movingTo($subscription))) ?? throw new ServiceBusyException();
        try {
            $this->settleMove($subscription, $lease);
        } finally {
            $lease->release();
        }

        return $subscription->server_id !== $was;
    }

    /**
     * The server a move of the service cut short was to, asked with its own: none for any other service, one whose move
     * landed among them. Of one no longer readable, those it may be (keptMove()).
     *
     * @return list<Server>
     */
    private static function movingTo(Subscription $subscription): array
    {
        if (!self::isMoving($subscription)) {
            return [];
        }
        $move = KeptMove::of($subscription->moving);
        if ($move?->landedAt !== null) {
            return [];
        }
        $servers = $move !== null ? [$move->server] : MigrationLeftover::pending()->where('subscription_id', $subscription->id)->pluck('server_id')->all();

        return array_values(Server::query()->whereKey($servers)->get()->all());
    }

    /**
     * A moved service's new client on the target, with what the target hands over (move()), and its configs where they
     * were read: by the name ClientNaming::nameOn() gives it — or, while the target's panel has a client by that name
     * made by hand, the customer's next (named()) —, made switched off for one switched off, so it never works on the
     * target. One that does not give what it must is taken back: the customer still has the old one.
     * Each is written down as one the move may leave behind before the target is asked for it, and returned: what a process
     * that dies here made is removed from the target like any other (ServerMigrations::clean()), which waits for the hold
     * this move has of the service. It goes once the client is the service's (land()); of a move cut short past undoing,
     * the clean-up that comes for it finishes the move instead (settleMove()).
     *
     * @param Collection<int, ServerInbound> $inbounds
     * @param \Closure(Server, string): void $left
     * @return array{ClientInfo, list<string>|null, MigrationLeftover}
     * @throws NoServerAvailableException when the target was deleted meanwhile: its panel is not asked
     * @throws MoveException|ServiceBusyException
     */
    private function makeMoved(Subscription $subscription, Lease $lease, Server $target, Collection $inbounds, \Closure $left): array
    {
        $made = null;
        $keys = $inbounds->pluck('remote_key')->values()->all();
        $spec = fn(string $name): ClientSpec => $this->specOf($subscription, $name, $subscription->remainingBytes() ?? 0, ServiceTerms::expiryOf($subscription), $subscription->ip_limit, $subscription->runsElsewhere());
        try {
            $client = $this->named(
                $this->naming->nameOn($subscription, $target),
                function (string $name) use ($subscription, $lease, $target, $keys, $spec, $left, &$made): ClientInfo {
                    try {
                        $made = self::leave($target, $name, $subscription, null);
                    } catch (QueryException $e) {
                        // The server deleted at this moment: refused as one gone a moment earlier is (moveTarget()).
                        throw Refused::orphaned($e) && !Server::query()->whereKey($target->id)->exists() ? ServerSelector::serverGone($target) : $e;
                    }
                    try {
                        return $this->makeOn($target, $keys, $spec($name), null, $lease, $left);
                    } catch (ProviderException|ServiceBusyException|NoServerAvailableException $e) {
                        // Not made, or written down by makeOn() as the job's.
                        $made->delete();

                        throw $e;
                    }
                },
                fn(string $name): bool => $this->held($lease, $target, static fn(ProviderInterface $panel): bool => self::taken($panel, $name)),
                fn(): string => $this->naming->next(self::ownerOf($subscription), $target, $subscription->is_test, takenOnPanel: true),
            );
        } catch (ProviderException $e) {
            throw MoveException::targetServer($target, $e);
        }

        try {
            return [$client, $this->movedConfigs($subscription, $lease, $target, $client), $made];
        } catch (MoveException|ServiceBusyException $e) {
            $this->takeBackMoved($target, $client->name, $left, $made);

            throw $e;
        }
    }

    /**
     * takeBack() of a moved service's new client, `$made` let go of: it is gone, or written down by `$left`.
     *
     * @param \Closure(Server, string): void $left
     */
    private function takeBackMoved(Server $target, string $name, \Closure $left, MigrationLeftover $made): void
    {
        $this->takeBack($target, $name, $left);
        $made->delete();
    }

    /**
     * What the target hands over, asked of the moved service's new client: refused without the link or the username and
     * password it must give; its configs, or null. One moved switched off has none to read until it runs again (a panel
     * may give a switched-off client notice configs in place of its own): the service's screen reads them then. A target
     * handing over the link too takes the move without them, as a sale there does (create()).
     *
     * @return list<string>|null
     * @throws MoveException|ServiceBusyException
     */
    private function movedConfigs(Subscription $subscription, Lease $lease, Server $target, ClientInfo $client): ?array
    {
        $delivery = $target->delivery();
        if ($delivery->link() && $client->subscriptionUrl === null) {
            throw MoveException::targetServer($target, 'برای کلاینت لینک اشتراک نساخت؛ ' . ServerReadiness::noLinks($this->providers->capabilities($target)));
        }
        if ($delivery->credentials() && !self::givesCredentials($client)) {
            throw MoveException::targetServer($target, self::NO_CREDENTIALS);
        }
        if (!$delivery->configs() || !$subscription->runsElsewhere()) {
            return null;
        }
        if (!$lease->renew()) {
            throw new ServiceBusyException();
        }
        [$configs, $failure] = $this->madeConfigs($target, $client->name);
        if ($configs === null && !$delivery->link()) {
            // The panel's failure behind the reason: one out of reach holds a batch move until it answers
            // (ServerMigrations), and the owner reads it in the owner's words.
            throw MoveException::targetServer($target, self::NO_CONFIGS, $failure);
        }

        return $configs;
    }

    /**
     * A moved service's old client off its panel: null once it is gone, else the log's line of why it is left behind though
     * the move stands.
     * A delete the panel refused in its own words, or that may have been done though no answer came, has the panel asked
     * once:
     * - gone, the move stands;
     * - there but switched off though it ran (`$wasOn`; a connector that switches a client off before deleting it got that
     *   far), or no answer after a delete maybe done: left behind — without the new client the customer could have no
     *   working service;
     * - there as it was, or no answer after a refusal (nothing changed, as far as is known): nothing moved.
     * Any other failure — the panel out of reach, a read before the delete that sent no write
     * (ProviderException::beforeWrite()) — left the old client as it was, unasked: nothing moved.
     *
     * @throws MoveException|ServiceBusyException when the old client is still the service's: the new one goes again
     */
    private function dropPrevious(Lease $lease, Server $source, string $name, bool $wasOn): ?string
    {
        try {
            $this->held($lease, $source, static fn(ProviderInterface $panel) => $panel->deleteClient($name));

            return null;
        } catch (NotFoundException) {
            // Gone from the old panel already.
            return null;
        } catch (ProviderException $e) {
            $maybe = $e->mayHaveBeenDone();
            $found = $maybe || $e instanceof PanelApiException ? $this->lookFor($source, $name) : false;

            return match (true) {
                $found === null => null,
                $found instanceof ClientInfo && !$found->enabled && $wasOn => '{server} did not delete client {name} of moved subscription {id} but switched it off; it is removed once that panel answers',
                $found === false && $maybe => '{server} did not say whether it deleted client {name} of moved subscription {id}; it is removed once that panel answers',
                default => throw MoveException::previousServer($source, $e),
            };
        }
    }

    /**
     * Changes of the moved service sent to its old panel and not recorded (pending()): the panel did not hold them, or is
     * left behind with its client, so what they kept is of a client that is no longer the service's. Their retry works
     * them out afresh on the new one — but a renewal or an extra the old panel may have had, on a move that did not ask it
     * (`$unasked`, a rescue), is marked so (`rescued`), for its retry to ask a person first (askFirst()): the new client
     * was made with the row's last numbers, and a sync may have read them with it. The mark outlasts a later move.
     */
    private static function forgetPending(Subscription $subscription, bool $unasked): void
    {
        foreach (self::pending($subscription) as $order) {
            $maybeCame = $unasked && $order->status !== OrderStatus::Fulfilled && self::maybeSent($order->sending);
            $mark = $maybeCame || self::maybeCameAlong($order) ? ['rescued' => true] : null;
            // `updated_at` stays: it tells a delivery's claim a dead process left (beat()).
            Order::query()->whereKey($order->id)->toBase()->update(['sending' => $order->forceFill(['sending' => $mark])->getAttributes()['sending']]);
        }
    }

    /**
     * Write down a client a move left on the server's panel (`migration_leftovers`), to be removed once that panel
     * answers (ServerMigrations::clean()): of the service `$of` — none when it is gone —, by the job `$by` when a job
     * moved it.
     */
    private static function leave(Server $server, string $name, ?Subscription $of, ?int $by): MigrationLeftover
    {
        return MigrationLeftover::query()->create([
            'migration_id' => $by,
            'server_id' => $server->id,
            'subscription_id' => $of?->id,
            'remote_name' => $name,
        ]);
    }

    /**
     * Make a client on the server's panel: a purchase's or a free test's (create()), or a moved service's on its target,
     * under the move's `$lease`. A failure that may have come after the panel made it (ProviderException::mayHaveBeenDone():
     * no answer came, or reading the client back failed, however it failed) has the panel asked: a client there by that
     * name as it was asked — its quota and term (asAsked()) and its switch, nothing used — is the one made, and kept, so
     * no second is made and none is left on the panel unrecorded; one as asked but for its switch is taken back
     * (takeBack()). One the panel cannot be asked about is left behind: a move writes it down (`$left`); for a sale or a
     * test (`$for`) the owner is told — the log, the report group, and the failure itself, so the order's diagnosis — and
     * it stays kept (KeptClients), for the order's next try or the clean-up to look again. What is kept goes only once the
     * panel certainly has no such client. On a panel that sells packages the client is made on a package whatever the spec
     * says of its terms: one there by that name is the one made whatever its numbers; and one the panel cannot be asked
     * about may have been bought there, so the sale goes to support (PACKAGE_MAYBE_BOUGHT) rather than be tried again
     * unawares.
     *
     * @param list<string> $keys
     * @param (\Closure(Server, string): void)|null $left
     * @throws ProviderException|ServiceBusyException
     * @throws NoServerAvailableException on a panel that sells packages, when it cannot say whether it made the client
     */
    private function makeOn(Server $server, array $keys, ClientSpec $spec, Order|TestAccount|null $for, ?Lease $lease = null, ?\Closure $left = null): ClientInfo
    {
        $create = static fn(ProviderInterface $panel): ClientInfo => $panel->createClient($keys, $spec);
        $sentAt = Carbon::now();
        try {
            return $lease !== null ? $this->held($lease, $server, $create) : $this->onPanel($server, $create);
        } catch (ProviderException $e) {
            if (!$e->mayHaveBeenDone()) {
                if ($for !== null) {
                    $this->clients->forget($for);
                }

                throw $e;
            }
            $packages = $this->providers->sellsPackages($server);
            try {
                $made = $this->clientBy($server, $spec->name);
            } catch (ProviderException) {
                if ($left !== null) {
                    $left($server, $spec->name);
                }
                if ($for !== null) {
                    $this->logger->warning($for instanceof Order
                        ? '{server} did not say whether it made client {name}; the order\'s next try looks for it there'
                        : '{server} did not say whether it made client {name}; the clean-up looks for it there and removes it', ['server' => $server->name, 'name' => $spec->name]);
                    $this->tellLeft($server, $spec->name, $for);
                    $e->maybeLeft($spec->name, retried: $for instanceof Order);
                }

                throw $packages ? new NoServerAvailableException(self::PACKAGE_MAYBE_BOUGHT, 0, $e) : $e;
            }
            if ($made === null) {
                // Not there: a sale's stays kept all the same — a panel may show a client a moment after it made it —, and
                // a package's next try asks at once, the panel having answered this one.
                if ($packages && $for !== null) {
                    $this->clients->said($for);
                }

                throw $e;
            }
            if (!$this->asAsked($server, $made, $spec, $sentAt)) {
                // Not as asked: someone else's, or one the panel cut short — never sold as whole, nor deleted unasked.
                $this->logger->warning('{server} has a client {name} other than the one just asked for; delete it there by hand if nobody uses it', ['server' => $server->name, 'name' => $spec->name]);
                $this->reports->clientMaybeLeft($server, $spec->name);
                if ($for !== null) {
                    $this->clients->forget($for);
                }

                throw $e->maybeLeft($spec->name);
            }
            if ($made->enabled !== $spec->enabled) {
                // Made, but not switched as asked (a connector that could not switch it off once made): taken back, so
                // no client of a service support switched off works unrecorded.
                $for !== null ? $this->withdraw($server, $spec->name, $for) : $this->takeBack($server, $spec->name, $left);

                throw $e;
            }
            $this->logger->info('{server} made client {name} though it did not answer; it is kept', ['server' => $server->name, 'name' => $spec->name]);

            return $made;
        }
    }

    /**
     * The client by that name on the server's panel now; null when it has none, false when it cannot say (the contact
     * recorded on the server).
     */
    private function lookFor(Server $server, string $name): ClientInfo|false|null
    {
        // The client itself asked about, not the name (taken()): a panel that refuses to show it cannot say.
        try {
            return $this->clientBy($server, $name);
        } catch (ProviderException) {
            return false;
        }
    }

    /**
     * Delete a service: the client off the panel and the row gone for good. The orders that sold or renewed it stay (the
     * sales record) and point at nothing; a test's record (`test_accounts`) stays for its quota. A client the panel no
     * longer has counts as deleted, and one already found gone is not asked about again; with `$leavePanel` (the panel is
     * out of reach) the panel is not contacted and the client stays there for the admin to remove. `$kept`, when given, is
     * asked of the row as it is removed, under its lock (remove()): true keeps it. `$removed`, when given, runs in the
     * transaction that removes the row, once it is gone (the report of it stands or falls with it). True when this call
     * removed the row. A metered service is read from its panel and charged what it used first (lastUsage()) — never
     * left on its panel, nor deleted while its panel does not answer; one already found gone is asked about again all the
     * same (remove()).
     *
     * @param (\Closure(Subscription): bool)|null $kept
     * @param (\Closure(Subscription): void)|null $removed
     * @throws ValidationException 422 on `status`: a metered service left on its panel, or whose panel does not answer
     * @throws ChangeUnsureException its client may be off its panel, and nobody can say: the row stays, and asked again it goes
     * @throws ProviderException|ServiceBusyException
     * @throws ModelNotFoundException when the service is gone
     */
    public function delete(Subscription $subscription, bool $leavePanel = false, ?\Closure $kept = null, ?\Closure $removed = null): bool
    {
        return $this->holding($subscription, function (Lease $lease) use ($subscription, $leavePanel, $kept, $removed): bool {
            if ($subscription->isMetered()) {
                if ($leavePanel && $subscription->status !== SubscriptionStatus::Deleted) {
                    throw ValidationException::on('status', MeteredGates::LEAVE_ON_PANEL);
                }
                $this->lastUsage($subscription, $lease, read: !$leavePanel);
            }

            if ($leavePanel && self::isMoving($subscription)) {
                // A move cut short: its new client stays among those to remove from their panels (settleMove() asks nothing here).
                self::keepMove($subscription, null);
            }

            return $this->remove($subscription, $lease, $leavePanel, $kept, $removed);
        }, asks: !$leavePanel, settlesMove: !$leavePanel, deletes: true, runs: false);
    }

    /**
     * A metered service about to be deleted: what it used last read from its panel (`$read` false: done already, or not
     * to be asked), then charged at once. A panel in backoff, failing the read, or whose count cannot be right (unsure())
     * refuses the delete: what it used would never be charged, or wrongly; the service stays, metered still.
     *
     * @throws ValidationException 422 on `status`: its panel does not answer (MeteredGates::PANEL_DOWN)
     * @throws ServiceBusyException
     */
    private function lastUsage(Subscription $subscription, Lease $lease, bool $read = true): void
    {
        if ($read) {
            if ($subscription->server->isBackingOff()) {
                throw ValidationException::on('status', MeteredGates::PANEL_DOWN);
            }
            try {
                $client = $this->read($subscription, $lease);
            } catch (ProviderException $e) {
                $this->logger->warning('Metered subscription {id} ({name}) was not deleted: {server} did not answer the read of its last usage: {message}', ['id' => $subscription->id, 'name' => $subscription->remote_name, 'server' => $subscription->server->name, 'message' => $e->getMessage()]);

                throw ValidationException::on('status', MeteredGates::PANEL_DOWN);
            }
            if (self::unsure($subscription, $client)) {
                $this->notDeletedYet($subscription);

                throw ValidationException::on('status', MeteredGates::PANEL_DOWN);
            }
        }
        $this->meter()->settle($subscription, forced: true);
    }

    /**
     * Whether what the client's panel just said it used is held until it is read again (Meter::advance()): no client uses
     * that much in the time. It is neither charged on this one reading nor lost, so its client must stay for the next.
     */
    private static function unsure(Subscription $subscription, ?ClientInfo $client): bool
    {
        return $client !== null && self::reading($client) > $subscription->meter_counter_bytes;
    }

    /** A metered service kept for a count of its panel's that cannot be right (unsure()), logged. */
    private function notDeletedYet(Subscription $subscription): void
    {
        $this->logger->warning('Metered subscription {id} ({name}) was not deleted: {server} says it used more than a client can since it was last read; it waits until it is read again', ['id' => $subscription->id, 'name' => $subscription->remote_name, 'server' => $subscription->server->name]);
    }

    /**
     * Delete a service only while `$still` holds of it as its panel says now: held, read from its panel (unless it is
     * gone from it already), judged, then deleted as delete() does — and judged again as the row is removed, under its
     * lock (remove()), so an order opened for it while its panel deleted the client, which `$still` would have kept it
     * for, keeps it. What a timer removes on a rule (the test accounts' clean-up), so a change made since it chose the
     * service — days support gave, the customer's first connection — is never lost. True when this call removed the row.
     * A metered service is read even when it is gone — one back on its panel is taken back (comesBack()), and judged so —,
     * once its panel answers, and charged what that read found before it goes (lastUsage()).
     *
     * @param \Closure(Subscription): bool $still
     * @throws ProviderException|ServiceBusyException
     * @throws ModelNotFoundException when the service is gone
     */
    public function deleteIf(Subscription $subscription, \Closure $still): bool
    {
        return $this->holding($subscription, function (Lease $lease) use ($subscription, $still): bool {
            $metered = $subscription->isMetered();
            $gone = $subscription->status === SubscriptionStatus::Deleted;
            if ($gone && $metered && $subscription->server->isBackingOff()) {
                return false;
            }
            $client = $gone && !$metered ? null : $this->read($subscription, $lease);
            if (!$still($subscription)) {
                return false;
            }
            if ($metered) {
                if (self::unsure($subscription, $client)) {
                    $this->notDeletedYet($subscription);

                    return false;
                }
                $this->lastUsage($subscription, $lease, read: false);
            }

            return $this->remove($subscription, $lease, leavePanel: false, kept: static fn(Subscription $held): bool => !$still($held));
        }, runs: false);
    }

    /**
     * The held service deleted (delete()); true when this call removed the row. Its row is locked first in the transaction
     * that removes it — as an order opened for it locks it (OrderService::holding()), so neither waits on the other's
     * locks the other way round, and one opened while the panel deleted the client is seen —, the service made its
     * customer's of now (Subscription::belongsNow()), for all that is decided and given after, and `$kept` asked: true
     * keeps the row, marked deleted when this call took its client off the panel. The transaction is database work alone
     * — money may move in `$removed` (a prorated refund's wallet line) —, so a deadlock tries it again (Ledger::ATTEMPTS).
     * The panel is asked to delete a metered service's client even when it was found gone: one that came back since (a
     * panel restored from a backup) would go on working with nobody metering it. A delete the panel gave no answer to is
     * looked for there: its client gone, it was made.
     *
     * @param (\Closure(Subscription): bool)|null $kept
     * @param (\Closure(Subscription): void)|null $removed Run in that transaction once the row is gone (delete())
     */
    private function remove(Subscription $subscription, Lease $lease, bool $leavePanel, ?\Closure $kept = null, ?\Closure $removed = null): bool
    {
        $offPanel = null;
        if (!$leavePanel && ($subscription->status !== SubscriptionStatus::Deleted || $subscription->isMetered())) {
            try {
                $this->held($lease, $subscription->server, static fn(ProviderInterface $panel) => $panel->deleteClient($subscription->remote_name));
            } catch (NotFoundException) {
                // Deleted on the panel already (by hand, or by the panel's own clean-up).
            } catch (ProviderException $e) {
                // No answer: gone, it was deleted — a row kept would have a later delete ask for its name again.
                $client = $this->lookAfter($e, $subscription->server, $subscription->remote_name);
                if ($client !== null) {
                    // There, but off though it ran: a connector that switches a client off before deleting it got that far.
                    throw $client && ($client->enabled || !self::running($subscription)) ? $e->beforeWrite() : new ChangeUnsureException($e);
                }
            }
            self::heldYet($lease);
            $offPanel = now();
        }

        $gifts = $this->gifts;
        $deleted = $this->db->transaction(static function () use ($subscription, $kept, $removed, $gifts): ?bool {
            if (!$subscription->belongsNow()) {
                return false;
            }
            if ($kept !== null && $kept($subscription)) {
                return null;
            }
            // The foreign key would let the orders go by itself, but a database cascade is no statement the change feed
            // sees: written here, the orders and the test accounts screens follow.
            Order::query()->where('subscription_id', $subscription->id)->update(['subscription_id' => null]);
            TestAccount::query()->where('subscription_id', $subscription->id)->update(['subscription_id' => null]);
            $gifts->forget($gifts->period($subscription));
            $gone = $subscription->newModelQuery()->whereKey($subscription->id)->delete() === 1;
            if ($gone && $removed !== null) {
                $removed($subscription);
            }

            return $gone;
        }, Ledger::ATTEMPTS);
        if ($deleted === null) {
            if ($offPanel !== null) {
                $this->apply($subscription, null, $offPanel, $lease);
                // Taken off by the shop, not found gone: without a last reading it is never taken back (comesBack()).
                if ($subscription->isMetered()) {
                    $lease->write(['last_synced_at' => null]);
                }
            }
            $this->logger->info('Subscription {id} ({name}) was kept as it was being deleted{left}', [
                'id' => $subscription->id,
                'name' => $subscription->remote_name,
                'left' => $offPanel !== null ? '; its client is off the panel' : '',
            ]);

            return false;
        }
        if ($deleted) {
            $this->logger->info('Deleted subscription {id} ({name}) from {server}{left}', [
                'id' => $subscription->id,
                'name' => $subscription->remote_name,
                'server' => $subscription->server->name,
                'left' => $leavePanel ? ' (its client was left on the panel)' : '',
            ]);
        }

        return $deleted;
    }

    /**
     * Run `$work` holding the service: a lease on its row, as long as a call to its panel — or to `$target`, the one it
     * moves to — may take. A second change of the same service waits a few seconds for the first, then gives up with
     * ServiceBusyException; once it gets the lease it works on the row as the first left it — a move cut short finished
     * first (settleMove(); not for a delete that asks no panel, nor a rescue, which does it itself: `$settlesMove` false),
     * then a renewal the panel took without its record settled (settle()), unless its panel is out of reach and must not be
     * asked (`$asks` false) — one whose client the panel left off switched on with it, but for a change that takes the
     * client off itself (`$runs` false: a switch-off, a delete). A service whose client such a move left on neither server
     * takes no change but a rescue and its delete (`$deletes`).
     *
     * @template T
     * @param \Closure(Lease): T $work
     * @param-immediately-invoked-callable $work
     * @return T
     * @throws NotFoundException when a move cut short left its client on neither server
     * @throws ProviderException when its panel cannot be asked about such a renewal or fails it again, or the server it was
     *                           moving to cannot be asked about it
     * @throws ServiceBusyException
     * @throws ModelNotFoundException when the service is gone
     */
    private function holding(Subscription $subscription, \Closure $work, ?Server $target = null, bool $asks = true, bool $settlesMove = true, bool $deletes = false, bool $runs = true): mixed
    {
        $seconds = self::holdSeconds($subscription->server, ...array_filter([$target]), ...self::movingTo($subscription));
        for ($try = 1; ($lease = Lease::take($subscription, $seconds)) === null; $try++) {
            if (!$subscription->newModelQuery()->whereKey($subscription->id)->exists()) {
                throw (new ModelNotFoundException())->setModel(Subscription::class, [$subscription->id]);
            }
            if ($try >= self::WAIT_TRIES) {
                throw new ServiceBusyException();
            }
            $this->sleeper->usleep(self::WAIT_MICROSECONDS);
        }

        try {
            if ($settlesMove) {
                try {
                    $this->settleMove($subscription, $lease);
                } catch (NotFoundException $e) {
                    if (!$deletes) {
                        throw $e;
                    }
                }
            }
            if ($asks) {
                $this->settle($subscription, $lease, $runs);
            }

            return $work($lease);
        } finally {
            $lease->release();
        }
    }

    /**
     * Before any change of the held service: each change an order or a gift made of it that may have reached its panel
     * without being recorded (unrecorded(), maybeGiven(); not the delivery under way, which looks by itself) is settled
     * first — its panel read, and when it has the change (made()), the change recorded as it was kept: a renewal's or an
     * extra's as that order's delivery by its retry's path (OrderService::settle(): its status, report, pool and notices
     * as a retry's), a refund's take-back on its order, the money left to the refund's next try, a gift's marked `landed`
     * for its giver to count. So the change at hand works on the row as it truly is. A renewal, an extra or a gift whose
     * terms are there with the client left off (leftOff()) was made too: it is sent again and recorded first, as an
     * order's retry would (landKept()) — built on and passed over, that retry would give it twice, and a gift would have
     * cost its customer the service they had. The panel failing that, the change at hand fails with nothing of it sent,
     * and what was kept stays kept. With `$runs` false the change at hand takes the client off itself, and one left off
     * waits: a switch-off records it once it is made (setEnabled()), a delete leaves an order failed, its money to be
     * given back whole, and a gift not given. On a service support switched off it is recorded with nothing sent (made()).
     * A panel that does not hold it leaves it to its own retry. One being delivered by a process that may still be alive
     * (processing, not stale) cannot be settled: the change waits (ServiceBusyException), never working on a row the panel
     * has outgrown; a take-back's process, alive or not, lost the hold this change has.
     *
     * @throws ProviderException|ServiceBusyException
     */
    private function settle(Subscription $subscription, Lease $lease, bool $runs = true): void
    {
        foreach (self::unrecorded($subscription) as $order) {
            // One sent again before it in this round passed over the rest (sendAgain()).
            self::keptNow($order);
            $kept = $order->sending;
            if ($kept === null || $order->id === $this->delivering?->id) {
                continue;
            }
            $client = $this->made($order, $subscription, $lease, $kept, $runs);
            if ($client === null) {
                continue;
            }
            if ($order->status === OrderStatus::Fulfilled) {
                $this->recordKept($order, $subscription, $client, $lease, $kept);
            } else {
                $record = fn(\Closure $complete) => $this->recordKept($order, $subscription, $client, $lease, $kept, $complete);
                if (!$this->container->get(OrderService::class)->settle($order, $record)) {
                    throw new ServiceBusyException();
                }
            }
            $subscription->refresh();
        }
        foreach ($this->maybeGiven($subscription) as $found) {
            // As it is kept now: one sent again before it passed over the rest.
            $gift = $this->gifts->find($subscription->id, $found->kind, $found->id);
            $client = $gift !== null && self::maybeSent($gift->values) ? $this->made($gift, $subscription, $lease, $gift->values, $runs) : null;
            if ($gift === null || $client === null) {
                continue;
            }
            $observed = now();
            $this->recording(function () use ($subscription, $client, $observed, $lease, $gift): void {
                $this->record($subscription, $client, $observed, $lease, self::keptRow($subscription, $gift->values));
                $this->gifts->note($gift, ['landed' => true]);
            }, $subscription);
            $subscription->refresh();
        }
    }

    /**
     * The held service's client once the change an order or a gift (`$for`) kept is on its panel and to be recorded
     * (settle()); null when the panel does not have it, or it waits (`$runs` false). A renewal's, an extra's or a gift's
     * left off is sent again first; a renewal's on a service support switched off is there, and off as it should be. A
     * take-back's switch (its order delivered) is no part of it (holds()). Both calls come before the change at hand is
     * sent: a failure of either left nothing of that one.
     *
     * @param array<string, mixed> $kept
     * @throws ProviderException|ServiceBusyException
     */
    private function made(Order|KeptGift $for, Subscription $subscription, Lease $lease, array $kept, bool $runs): ?ClientInfo
    {
        $client = ProviderException::readBefore(fn(): ?ClientInfo => $this->read($subscription, $lease, queueStays: true));
        if ($client === null) {
            return null;
        }
        $takesBack = $for instanceof Order && $for->status === OrderStatus::Fulfilled;
        if (!$takesBack && $this->leftOff($subscription, $client, $kept)) {
            return $runs ? ProviderException::readBefore(fn(): ClientInfo => $this->sendAgain($for, $subscription, $lease, $kept)) : null;
        }
        if (!($runs ? $this->hasTerms($subscription, $client, $kept) : $this->holds($subscription, $client, $kept))) {
            return null;
        }
        $this->foundMade($for, $subscription);

        return $client;
    }

    /** @return list<KeptGift> The service's gifts its panel may have without the shop knowing (maybeSent()) */
    private function maybeGiven(Subscription $subscription): array
    {
        return array_values(array_filter($this->gifts->of($subscription->id), static fn(KeptGift $gift): bool => self::maybeSent($gift->values) && !$gift->is('landed')));
    }

    /**
     * The service's orders with a change kept and not recorded (`sending`), in the order they were made: a renewal or an
     * extra failed or left processing (a crash, a database gone), and a delivered one its refund was taking back.
     *
     * @return Collection<int, Order>
     */
    private static function pending(Subscription $subscription): Collection
    {
        return Order::query()
            ->where('subscription_id', $subscription->id)
            ->whereNotNull('sending')
            ->whereIn('status', [OrderStatus::Processing->value, OrderStatus::Failed->value, OrderStatus::Fulfilled->value])
            ->orderBy('id')
            ->get();
    }

    /**
     * Those of pending() whose change the panel may hold (maybeSent()).
     *
     * @return Collection<int, Order>
     */
    private static function unrecorded(Subscription $subscription): Collection
    {
        return self::pending($subscription)->filter(static fn(Order $order): bool => self::maybeSent($order->sending));
    }

    /**
     * Another change is about to be sent to the held service (`$order`'s, `$gift`'s, or support's own), so what its other
     * orders and gifts kept and the panel was just found without (settle()) is marked passed: the same amount added now
     * would leave the client as they would have, and their retry must send theirs all the same — or a gift be known as not
     * given. Only while the service is still this change's: one asleep past its hold would mark what another process is
     * sending now.
     *
     * @throws DeliveryTakenOverException|ServiceBusyException
     */
    private function passOver(Subscription $subscription, Lease $lease, ?Order $order, ?KeptGift $gift = null): void
    {
        $orders = self::unrecorded($subscription)->reject(static fn(Order $other): bool => $other->id === $order?->id);
        $gifts = array_filter($this->maybeGiven($subscription), static fn(KeptGift $other): bool => $other->row !== $gift?->row);
        if ($orders->isEmpty() && $gifts === []) {
            return;
        }
        $this->stillHeld($lease);
        $this->passGifts($gifts);
        foreach ($orders as $other) {
            // `updated_at` stays: it tells a delivery's claim a dead process left (beat()).
            $kept = $other->forceFill(['sending' => ['passed' => true] + ($other->sending ?? [])])->getAttributes()['sending'];
            $this->feed->quietly(static fn(): int => Order::query()->whereKey($other->id)->toBase()->update(['sending' => $kept]));
        }
    }

    /**
     * Gifts of a service its panel does not have: settle() looked, or its client is left behind.
     *
     * @param array<KeptGift> $gifts
     */
    private function passGifts(array $gifts): void
    {
        foreach ($gifts as $gift) {
            $this->gifts->note($gift, ['passed' => true]);
        }
    }

    /**
     * Read the held service from its panel and keep the answer (apply()) — what a change that adds to it starts from;
     * null when the panel no longer has the client, the row then marked deleted. `$queueStays`: a deadline the panel moved
     * leaves the queued period where it is (mirror()).
     *
     * @throws ProviderException|ServiceBusyException
     */
    private function read(Subscription $subscription, Lease $lease, bool $queueStays = false): ?ClientInfo
    {
        $observed = now();
        $this->stillHeld($lease);
        $client = $this->clientBy($subscription->server, $subscription->remote_name);
        if (!$this->apply($subscription, $client, $observed, $lease, $queueStays)) {
            // Taken by another change while the panel was asked: nothing is worked out or written from this answer.
            $this->stillHeld($lease);
        }

        return $client;
    }

    /**
     * read() for a change with nothing to work on once the client is gone.
     *
     * @throws NotFoundException when the panel no longer has the client
     * @throws ProviderException|ServiceBusyException
     */
    private function readClient(Subscription $subscription, Lease $lease, bool $queueStays = false): ClientInfo
    {
        return $this->read($subscription, $lease, $queueStays)
            ?? throw new NotFoundException("The panel no longer has client {$subscription->remote_name} of subscription #{$subscription->id}.");
    }

    /**
     * Send the terms to the held service's client (resetting its counters first when the terms start afresh, unless the
     * caller did: `$reset` false), switched on or off as `$enabled` says, and record the panel's answer together with what
     * the change decides itself (`$own`) — for a change `$order` makes, in one transaction with what it writes besides
     * (`$complete`): recording(). What other orders and gifts kept of the service is passed over first (passOver()). With
     * `$comesOn` nothing is recorded of a client its panel took the terms for and left off, unless it is used up, or waits
     * for its first connection: a panel may have a word of its own for one that waits, and call only the others on.
     *
     * @param array<string, mixed> $own
     * @param (\Closure(Subscription): void)|null $complete Database work alone
     * @throws ProviderException|ServiceBusyException
     */
    private function applyTerms(Subscription $subscription, ServiceTerms $terms, Lease $lease, array $own, bool $enabled, ?Order $order = null, ?\Closure $complete = null, ?KeptGift $gift = null, bool $reset = true, bool $comesOn = false): void
    {
        $this->passOver($subscription, $lease, $order, $gift);
        $observed = now();
        if ($reset && $terms->resetCounters) {
            $this->resetCounters($subscription, $lease, $subscription->usedBytes());
        }
        $spec = $this->specOf($subscription, $subscription->remote_name, $terms->totalBytes, $terms->expiry, $terms->ipLimit, $enabled);
        $client = $this->update($subscription->server, $spec, $lease);
        if ($comesOn && !$client->enabled && $client->expiry->pendingSeconds() === null && !self::usedUp($client, $observed)) {
            throw new PanelApiException(self::STAYS_OFF, 200, '');
        }

        $this->recording(function () use ($subscription, $client, $observed, $lease, $own, $complete): void {
            $this->record($subscription, $client, $observed, $lease, $own);
            if ($complete !== null) {
                $complete($subscription);
            }
        }, ...array_filter([$subscription, $order]));
    }

    /**
     * The held service's client counted afresh on its panel. A reset that gave no answer is looked for there — its
     * counters at nothing, or below what it had `$used` as last read —, so the change it is the first step of goes on:
     * stopped there, the next try would take what the reset emptied for traffic never used. Nothing on a panel that sells
     * packages, which keeps a client's traffic itself.
     *
     * @throws ProviderException|ServiceBusyException
     */
    private function resetCounters(Subscription $subscription, Lease $lease, int $used): void
    {
        if ($this->providers->sellsPackages($subscription->server)) {
            return;
        }
        try {
            $this->held($lease, $subscription->server, static fn(ProviderInterface $panel) => $panel->resetClientTraffic($subscription->remote_name));
        } catch (ProviderException $e) {
            $client = $this->lookAfter($e, $subscription->server, $subscription->remote_name);
            if (!$client || ($client->usedBytes() > 0 && $client->usedBytes() >= $used)) {
                throw $e;
            }
        }
    }

    /**
     * Write down what a panel just took, in one transaction — tried again on a deadlock, `$rows` read afresh first (what
     * the try rolled back is in memory still): the panel has the change, so one left unrecorded would be made twice by
     * its order's retry.
     *
     * @param \Closure(): void $write Database work alone
     */
    private function recording(\Closure $write, Model ...$rows): void
    {
        $tries = 0;
        $this->db->transaction(static function () use ($write, $rows, &$tries): void {
            if ($tries++ > 0) {
                foreach ($rows as $row) {
                    $row->refresh();
                }
            }
            $write();
        }, Ledger::ATTEMPTS);
    }

    /**
     * Send `$spec` to the held service's client. An update that may have been done though no answer came
     * (ProviderException::mayHaveBeenDone(): a timeout) has the panel asked: a client there just as it was sent — its
     * quota, term, switch and device limit (where the panel keeps one) — took it, and that answer is recorded, so a retry
     * never adds the same renewal, extra or grant on top of what the panel already has, nor a refund takes it back twice.
     * A panel that cannot be asked, or has the client otherwise, leaves the failure as it came.
     *
     * @throws ProviderException|ServiceBusyException
     */
    private function update(Server $server, ClientSpec $spec, Lease $lease): ClientInfo
    {
        $sentAt = Carbon::now();
        try {
            return $this->held($lease, $server, static fn(ProviderInterface $panel): ClientInfo => $panel->updateClient($spec));
        } catch (ProviderException $e) {
            if (!$e->mayHaveBeenDone()) {
                throw $e;
            }
            try {
                // Asked whatever became of the lease meanwhile: the panel may have the change, which record() then writes.
                $client = $this->clientBy($server, $spec->name);
            } catch (ProviderException) {
                throw $e;
            }
            if ($client === null || !self::took($client, $spec, $sentAt, $this->providers->capabilities($server))) {
                throw $e;
            }
            $this->logger->info('{server} took the update of client {name} though it did not answer; it is recorded', ['server' => $server->name, 'name' => $spec->name]);

            return $client;
        }
    }

    /**
     * Whether the client has what `$spec` sends it — sent at `$sentAt` —: its quota and term (tookQuota(), tookTerm(), as
     * its panel keeps them: `$panel`), switch — or off though sent on, used up by its own numbers (usedUp()): a panel
     * switches such a client off by itself (S-UI's minute job), maybe before the read —, and device limit where its panel
     * keeps one (Capabilities::devicesHeld()). A panel that sells packages keeps the terms itself, so only the switch is
     * what was sent there.
     */
    private static function took(ClientInfo $client, ClientSpec $spec, Carbon $sentAt, Capabilities $panel): bool
    {
        $switched = $client->enabled === $spec->enabled || ($spec->enabled && self::usedUp($client, Carbon::now()));
        if ($panel->packages) {
            return $switched;
        }

        return $switched
            && self::tookQuota($client->totalBytes, $spec->totalBytes, $panel)
            && ($client->ipLimit === null || $client->ipLimit === $panel->devicesHeld($spec->ipLimit))
            && self::tookTerm($client->expiry, $spec->expiry, $sentAt, $panel);
    }

    /**
     * Whether a client's quota (`$has`) is the one sent: the same, or less than a step above it on a panel that keeps a
     * quota in steps (Capabilities::$quotaStep). Never one below it, nor a limit for unlimited (0) or the reverse.
     */
    private static function tookQuota(int $has, int $sent, Capabilities $panel): bool
    {
        return $has === $sent || ($sent > 0 && $has > $sent && $has < $sent + $panel->quotaStep);
    }

    /**
     * The service's device limit by what its panel answers (`$said`; `$on`: the server a move brought it to, before the
     * row says so): the panel's — but the row's while that panel, which holds none so large, says "none" for it
     * (Capabilities::devicesHeld()): what was sold stays known, for a refund to take off and for a move to a panel that
     * holds it. The row's too on a panel that keeps none (null).
     */
    private function devicesOf(Subscription $row, ?int $said, ?Server $on = null): int
    {
        $sold = (int) $row->ip_limit;

        return $said === null || ($said === 0 && $sold > 0 && $this->providers->capabilities($on ?? $row->server)->devicesHeld($sold) === 0) ? $sold : $said;
    }

    /** Whether a client is used up by its own numbers at `$at`: its quota (outOfTraffic()), or its deadline gone by. */
    private static function usedUp(ClientInfo $client, Carbon $at): bool
    {
        $deadline = $client->expiry->deadline();

        return self::outOfTraffic($client) || ($deadline !== null && $deadline->getTimestamp() <= $at->getTimestamp());
    }

    /** Whether a client has used all of its quota, by its own numbers. */
    private static function outOfTraffic(ClientInfo $client): bool
    {
        return $client->totalBytes > 0 && $client->usedBytes() >= $client->totalBytes;
    }

    /**
     * Whether a client's term (`$has`) is the one sent at `$sentAt`: the same, or as its panel (`$panel`) words it.
     * - One that starts no term at the first connection (Remnawave, Zagros; W-UI for a customer that waited once) or
     *   takes no deadline gone by (Remnawave): a term waiting for the first connection started while the call was out
     *   (its deadline that term after a moment between the sending and now), a deadline gone by moved to the soonest the
     *   panel takes or left as it had passed.
     * - One that keeps a waiting term in whole days (Capabilities::$wholeDayTerms: S-UI, and Hiddify): that term rounded
     *   up to its days — waiting, so up to a day longer; started while the call was out, its deadline that many days
     *   after a moment between the sending and now (S-UI's first traffic).
     * - One that keeps deadlines in whole days too (Capabilities::$wholeDays: Hiddify): a deadline less than a day later
     *   (a whole day later is what a one-day take-back that never landed leaves), and a term started meanwhile up to a
     *   day later still: its days counted from its first connection's day (start_date), ending at that day's end.
     * TERM_SLACK each side for the panel's clock, where its clock sets the term.
     */
    private static function tookTerm(Expiry $has, Expiry $sent, Carbon $sentAt, Capabilities $panel): bool
    {
        $deadline = $has->deadline()?->getTimestamp();
        $wanted = $sent->deadline()?->getTimestamp();
        $pending = $sent->pendingSeconds();
        if ($deadline === $wanted && $has->pendingSeconds() === $pending) {
            return true;
        }
        $now = Carbon::now()->getTimestamp();
        // The last moment the call can have been out: asked much later, an end gone by since says nothing of the call.
        $end = min($now, $sentAt->getTimestamp() + self::LONGEST_CALL);
        $dayTerms = $panel->wholeDays || $panel->wholeDayTerms;
        $waits = $has->pendingSeconds();
        if ($pending !== null && $waits !== null) {
            return $waits >= $pending && $waits < $pending + ($dayTerms ? ServiceTerms::DAY : 0);
        }
        // The term the panel keeps for the one sent: its whole days where it rounds one.
        $term = $pending !== null && $dayTerms ? (int) ceil($pending / ServiceTerms::DAY) * ServiceTerms::DAY : $pending;

        return $deadline !== null && match (true) {
            $term !== null => $deadline >= $sentAt->getTimestamp() + $term - self::TERM_SLACK && $deadline <= $now + $term + ($panel->wholeDays ? ServiceTerms::DAY : 0) + self::TERM_SLACK,
            $wanted !== null && $wanted <= $end => $deadline <= $end + self::TERM_SLACK,
            $wanted !== null && $panel->wholeDays => $deadline >= $wanted - self::TERM_SLACK && $deadline < $wanted + ServiceTerms::DAY,
            default => false,
        };
    }

    /**
     * One call to the panel of a held service — or of the server it moves to —, the lease renewed first for as long as a
     * call may take. A holder that lost the lease meanwhile (it stalled past its time and another change took the
     * service) stops before the call (stillHeld()): the panel has not taken this change (at most its first step, a
     * counters reset, which the next try reads back).
     *
     * @template T
     * @param \Closure(ProviderInterface): T $call
     * @param-immediately-invoked-callable $call
     * @return T
     * @throws ProviderException|ServiceBusyException|DeliveryTakenOverException
     */
    private function held(Lease $lease, Server $server, \Closure $call): mixed
    {
        $this->stillHeld($lease);

        return $this->onPanel($server, $call);
    }

    /**
     * The service is still this change's, held for as long again. Lost, it is another change's — or, for a delivery whose
     * order went to another process with it, that process's: the order is then no longer this one's to fail.
     *
     * @throws ServiceBusyException|DeliveryTakenOverException
     */
    private function stillHeld(Lease $lease): void
    {
        if ($lease->renew()) {
            return;
        }
        $order = $this->delivering;

        throw $order === null || $this->touch($order, $order->getRawOriginal($order->getUpdatedAtColumn())) ? new ServiceBusyException() : new DeliveryTakenOverException($order->id);
    }

    /**
     * The service is still this change's once its panel took a switch or a delete, before the row says so. Lost, another
     * change may have switched its client since, or moved the service to another server, where a client of it works: the
     * row is that one's, and this change, asked again, is made once.
     *
     * @throws ChangeUnsureException
     */
    private static function heldYet(Lease $lease): void
    {
        if (!$lease->renew()) {
            throw new ChangeUnsureException(new ProviderException('Another change took the service while its panel was asked.'));
        }
    }

    /**
     * Write the panel's answer onto the row (values()). Under a lease the write is the holder's. Otherwise it only lands
     * over the row as it was read — same server, client and status, the same counters and `prior_used_bytes` (what
     * countersDropped() weighs the answer against), the same term and queued period (what mirror() works the clock's
     * start and the period's end out from) and the same last reading (UNCHANGED), nobody holding it, its copy not fresher
     * than this answer — so a sync that read the row before a renewal cannot overwrite what the renewal wrote, nor take
     * the counters it started afresh for a reset on the panel. A client the panel no longer has (`$client` null) marks the
     * row deleted; a metered one there again is taken back (comesBack()). The username and password a read carries are kept
     * with the answer (ServiceCredentials), as last read.
     * A service whose clock the answer started, with renewals bought while it waited, gets its first period (firstPeriod()).
     * A metered service's meter moves on with the answer (written()); `$quiet`, a write of nothing but the counters is
     * kept quietly. True when the row was written.
     */
    private function apply(Subscription $subscription, ?ClientInfo $client, Carbon $observedAt, ?Lease $lease = null, bool $queueStays = false, bool $quiet = false): bool
    {
        $gone = $subscription->status === SubscriptionStatus::Deleted;
        $written = $this->written($subscription, $client, $observedAt, $lease, $queueStays, $quiet);
        if ($written && $client !== null) {
            ServiceCredentials::keep($subscription, $client->credentials);
        }
        if ($written && $gone && $subscription->status !== SubscriptionStatus::Deleted) {
            $this->logger->warning('Metered subscription {id} ({name}) is on {server} again after its panel had lost it: it is metered on from where it was', ['id' => $subscription->id, 'name' => $subscription->remote_name, 'server' => $subscription->server->name]);
        }

        return $written;
    }

    /**
     * apply()'s write of the panel's answer onto the row, the username and password aside. A metered service's meter
     * moves on in the same write: without the lease, from the cursor and the bytes unbilled as the row was read, the write
     * guarded on both: a charge made since (Meter::settle()) drops it, and the next read brings what it said; under it, as
     * meterOn() reads them. Tried again on a deadlock (with a delete of the service, a charge): a reading is not lost to one.
     */
    private function written(Subscription $subscription, ?ClientInfo $client, Carbon $observedAt, ?Lease $lease, bool $queueStays = false, bool $quiet = false): bool
    {
        $values = $this->values($subscription, $client, $observedAt, $this->firstPeriod($subscription, $client), $queueStays) + $this->countersDropped($subscription, $client);
        // A change sent and not recorded may be what moved the deadline: the queued period stays until it is settled.
        if (!$queueStays && $client !== null && self::moves($subscription, $values) && self::unrecorded($subscription)->isNotEmpty()) {
            $values = ['period_ends_at' => $subscription->period_ends_at, 'next_period_ip_limit' => $subscription->next_period_ip_limit] + $values;
        }
        if ($lease !== null) {
            return $this->meterOn($subscription, $lease, $values, $client, $observedAt);
        }

        $metered = $client !== null && $subscription->isMetered();
        if ($metered) {
            $values += self::metered($subscription, $client, $observedAt);
        }
        $query = self::notReadSince(Lease::whereFree($subscription->newModelQuery()
            ->whereKey($subscription->id)
            ->where('server_id', $subscription->getRawOriginal('server_id'))
            ->where('remote_name', $subscription->getRawOriginal('remote_name'))
            ->where('status', $subscription->getRawOriginal('status'))
            // A move cut short may have taken the client off this panel: the service is not gone (settleMove()).
            ->whereNull('moving')
            // A copy made without them read the columns' default.
            ->where('upload_bytes', (int) $subscription->getRawOriginal('upload_bytes'))
            ->where('download_bytes', (int) $subscription->getRawOriginal('download_bytes'))
            ->where('prior_used_bytes', (int) $subscription->getRawOriginal('prior_used_bytes'))), $observedAt)
            ->where(static function (Builder $q) use ($subscription): void {
                foreach (self::UNCHANGED as $column) {
                    $was = $subscription->getRawOriginal($column);
                    $was === null ? $q->whereNull($column) : $q->where($column, $was);
                }
            });
        if ($metered) {
            // Plain values over the meter as read — never arithmetic in SQL: databases differ in which value a SET reads.
            foreach (self::METER as $column) {
                $query->where($column, (int) $subscription->getRawOriginal($column));
            }
        }
        $update = fn(): int => $this->db->transaction(static fn(): int => $query->update($values), Ledger::ATTEMPTS);
        $written = ($quiet && self::countersOnly($subscription, $values) ? $this->feed->quietly($update) : $update()) === 1;
        if ($written) {
            $subscription->forceFill($values)->syncOriginal();
        }

        return $written;
    }

    /**
     * Write `$values` — the panel's answer about the held service's client, `$client`, at `$observedAt` — under the lease. A
     * metered service's meter moves on with them from the row as it is now, read under its lock in the transaction that
     * writes them: a charge made meanwhile (Meter::settle(), which holds no lease) is never written over. A change that
     * sets the cursor itself (a move's new client) writes what it says. False when the lease was lost: nothing written.
     * Either way the write is tried again on a deadlock (Ledger::ATTEMPTS): the answer carries the service's state, in an
     * index a merge of its owner's accounts writes.
     *
     * @param array<string, mixed> $values
     */
    private function meterOn(Subscription $subscription, Lease $lease, array $values, ?ClientInfo $client, Carbon $observedAt): bool
    {
        if ($client === null || !$subscription->isMetered() || array_key_exists('meter_counter_bytes', $values)) {
            return $this->db->transaction(static fn(): bool => $lease->write($values), Ledger::ATTEMPTS);
        }

        return $this->db->transaction(static function () use ($subscription, $lease, $values, $client, $observedAt): bool {
            $row = $subscription->newModelQuery()->whereKey($subscription->id)->lockForUpdate()->first([...self::METER, 'upload_bytes', 'download_bytes', 'last_synced_at', 'created_at']);

            return $row !== null && $lease->write($values + self::metered($row, $client, $observedAt));
        }, Ledger::ATTEMPTS);
    }

    /**
     * The meter of a metered service moved on (Meter::advance()) by what `$client`'s panel said at `$observedAt`, from the
     * row as the database had it: its cursor, the bytes unbilled, and the reading before — its counters, and when it was
     * (when it was made, before any).
     *
     * @return array{meter_counter_bytes: int, meter_unbilled_bytes: int}
     */
    private static function metered(Subscription $row, ClientInfo $client, Carbon $observedAt): array
    {
        $was = static fn(string $column): int => (int) $row->getRawOriginal($column);
        $last = $row->getOriginal('last_synced_at') ?? $row->getOriginal('created_at');

        return Meter::advance(
            $was('meter_counter_bytes'),
            $was('meter_unbilled_bytes'),
            self::reading($client),
            $was('upload_bytes') + $was('download_bytes'),
            $last instanceof Carbon ? $observedAt->getTimestamp() - $last->getTimestamp() : 0,
        );
    }

    /**
     * What a client's panel says it used in all: the meter's reading (Meter::advance()), each counter as kept (counter()).
     * A counter past COUNTER_MAX is the panel's error, not traffic: no reading, so nothing is billed for it.
     */
    private static function reading(ClientInfo $client): int
    {
        return max($client->uploadBytes, $client->downloadBytes) > self::COUNTER_MAX ? 0 : self::counter($client->uploadBytes) + self::counter($client->downloadBytes);
    }

    /**
     * A panel's counter as the row keeps it: below zero (a panel's error) as nothing, and none past COUNTER_MAX — a
     * column holds no less, and two added stay a whole number.
     */
    private static function counter(int $bytes): int
    {
        return min(max(0, $bytes), self::COUNTER_MAX);
    }

    /**
     * Whether `$values` change nothing of the row but what moves with its use alone (COUNTERS): a write a screen need
     * not follow.
     *
     * @param array<string, mixed> $values
     */
    private static function countersOnly(Subscription $row, array $values): bool
    {
        return !(clone $row)->forceFill(array_diff_key($values, array_flip(self::COUNTERS)))->isDirty();
    }

    /**
     * Whether `$values` move the row's queued period — its end, or the device limit queued with it (a first period).
     *
     * @param array<string, mixed> $values
     */
    private static function moves(Subscription $row, array $values): bool
    {
        $endsAt = $values['period_ends_at'] ?? $row->period_ends_at;

        return ($endsAt instanceof \DateTimeInterface ? $endsAt->getTimestamp() : null) !== $row->period_ends_at?->getTimestamp()
            || ($values['next_period_ip_limit'] ?? $row->next_period_ip_limit) !== $row->next_period_ip_limit;
    }

    /**
     * The panel's counters below the row's with nothing of the shop's that reset them (a reset on the panel by hand, or the
     * panel's own): what they had counted is kept as used before (`prior_used_bytes`), so a prorated refund's count keeps
     * its whole (RefundQuotes). The shop's own resets (a renewal, a renewed period, a move) write it with their change, and
     * the row they leave counts from 0. So is what a queued period's quota leaves out, when its panel has it and the row not
     * yet (periodUnseen()). Nothing for unlimited traffic, or a client gone.
     *
     * @return array{prior_used_bytes?: int}
     */
    private function countersDropped(Subscription $row, ?ClientInfo $client): array
    {
        $dropped = $client === null || $row->traffic_limit_bytes <= 0 ? 0 : max(0, $row->usedBytes() - $client->usedBytes()) + $this->periodUnseen($row, $client);

        return $dropped > 0 ? ['prior_used_bytes' => $row->prior_used_bytes + $dropped] : [];
    }

    /**
     * A queued period its panel began and the shop never recorded (startNextPeriod(): the update's answer lost, or its
     * process dead), seen by the first read after it: the period's end has passed, and the client's quota is the one queued
     * (tookQuota()) while the row's is the old one. What the new quota, as the panel keeps it, leaves out of the old —
     * nothing more once the row has it —; 0 for any other reading.
     */
    private function periodUnseen(Subscription $row, ClientInfo $client): int
    {
        $queued = $row->next_period_bytes;
        $began = $queued !== null && $row->period_ends_at?->isFuture() === false
            && self::tookQuota($client->totalBytes, $queued, $this->providers->capabilities($row->server));

        return $began ? max(0, $row->traffic_limit_bytes - $client->totalBytes) : 0;
    }

    /**
     * Write a change's outcome onto the held row: the panel's answer plus what the change decided itself (`$own`), and
     * the username and password it gives, where it gives them (ServiceCredentials). If the lease was lost since the last
     * panel call, it is written by the row's key anyway and logged: the panel has the change, so the row must say so —
     * undoing or retrying it would apply it twice. A metered service's meter moves on with it (meterOn()) — but not in a
     * write by the key: the next read goes on from the cursor that write left alone. False when
     * the service was moved to another client meanwhile: the answer is of one no longer its own, and the row, read again,
     * stays as the move left it.
     *
     * @param array<string, mixed> $own
     * @throws ModelNotFoundException when the service is gone meanwhile
     */
    private function record(Subscription $subscription, ClientInfo $client, Carbon $observedAt, Lease $lease, array $own = []): bool
    {
        // The clock started meanwhile (a change that did not read the panel first): its first period, whatever a change
        // worked out for a term still waiting.
        $values = $this->values($subscription, $client, $observedAt, $this->firstPeriod($subscription, $client) + $own);
        if (!$this->meterOn($subscription, $lease, $values, $client, $observedAt)) {
            $its = ['server_id' => $subscription->getRawOriginal('server_id'), 'remote_name' => $subscription->getRawOriginal('remote_name')];
            if ($subscription->newModelQuery()->whereKey($subscription->id)->where($its)->update($values) !== 1) {
                // Gone altogether, it is a ModelNotFoundException.
                $subscription->refresh();
                $this->logger->warning('Subscription {id} ({name}): the change outlasted its hold on the service, which was moved meanwhile; what its old panel answered was not written', ['id' => $subscription->id, 'name' => $its['remote_name']]);

                return false;
            }
            $subscription->forceFill($values)->syncOriginal();
            $this->logger->warning('Subscription {id} ({name}): the change outlasted its hold on the service, and another change took it meanwhile; what the panel answered was written all the same', [
                'id' => $subscription->id,
                'name' => $subscription->remote_name,
            ]);
        }
        ServiceCredentials::keep($subscription, $client->credentials);
        if (array_key_exists('period_ends_at', $own)) {
            $this->letPeriodGo($subscription);
        }

        return true;
    }

    /**
     * The row's new values from the panel's answer (mirror(), `$queueStays` as it says; deleted when the panel no longer
     * has the client) and the change's own (`$own`), with the status that follows from both and when it ended (endedAt()).
     * A metered service gone from its panel keeps when that was as its last reading, whatever is read of it since: what
     * comesBack() goes by.
     *
     * @param array<string, mixed> $own
     * @return array<string, mixed>
     */
    private function values(Subscription $subscription, ?ClientInfo $client, Carbon $observedAt, array $own = [], bool $queueStays = false): array
    {
        $gone = $subscription->isMetered() && $subscription->status === SubscriptionStatus::Deleted;
        $back = $client !== null && $gone && self::comesBack($subscription);
        $kept = $gone && !$back ? ['last_synced_at' => $subscription->last_synced_at] : [];
        if ($client === null) {
            // Frozen no more, its dates are written as they stand: what was left of it is what a refund counts.
            return $kept + ['status' => SubscriptionStatus::Deleted, 'ended_at' => $subscription->ended_at ?? $observedAt, 'last_synced_at' => $observedAt]
                + ($subscription->isFrozen() ? $subscription->termAt($observedAt) + self::THAWED : []);
        }
        $mirrored = $subscription->isFrozen() ? $this->mirrorFrozen($subscription, $client, $observedAt, $queueStays, $own) : $this->mirror($subscription, $client, $observedAt, $queueStays);
        $values = $kept + array_replace($mirrored, $own);
        $row = (clone $subscription)->forceFill($values);
        if ($back) {
            $row->status = $subscription->disabled_at !== null ? SubscriptionStatus::Disabled : SubscriptionStatus::Active;
        }
        $values['status'] = self::statusOf($row);
        $values['ended_at'] = self::endedAt($row->forceFill(['status' => $values['status']]), $back ? null : $subscription->ended_at, $observedAt);
        if ($values['status'] === SubscriptionStatus::Frozen) {
            $values['frozen_off'] = !$client->enabled || self::usedUp($client, $observedAt);
        }

        return $values;
    }

    /**
     * mirror() of a frozen service. Its panel has the end it was last sent, which the time it is frozen for is not in yet:
     * a read takes none of the term from it — but of one whose clock started before its panel had it off, which the row
     * learns now. A change that sent the term says of which moment it is (`frozen_at` in `$own`; null: it runs again, from
     * now, its panel's rounding of that end kept with its freeze): mirrored from the row's dates as they stood then, all of
     * them written with it.
     *
     * @param array<string, mixed> $own
     * @return array<string, mixed>
     */
    private function mirrorFrozen(Subscription $row, ClientInfo $client, Carbon $observedAt, bool $queueStays, array $own): array
    {
        $sent = array_key_exists('frozen_at', $own);
        $term = $row->termAt(($sent ? $own['frozen_at'] : $row->frozen_at) ?? $observedAt);
        $mirrored = $this->mirror((clone $row)->forceFill(['frozen_at' => null] + $term), $client, $observedAt, $queueStays);
        $started = $row->awaitsFirstUse() && $client->expiry->deadline() !== null;

        return match (true) {
            $sent && $own['frozen_at'] === null => $mirrored + Subscription::roundedUp($term, $mirrored['expires_at'] ?? null),
            $sent => $mirrored + $term,
            $started => $mirrored,
            default => array_diff_key($mirrored, $term, ['duration_hours' => true]),
        };
    }

    /**
     * Whether a metered service gone from its panel is taken back when its client is there again (a panel restored from an
     * old backup, then a newer one) — metered on from its cursor, switched by its customer's wallet as before; left alone,
     * the client would work on with nobody paying. Only while its panel said lately that it did not have it (`last_synced_at`):
     * one the shop deleted itself, whose row an order kept (remove()), has no last reading.
     */
    private static function comesBack(Subscription $gone): bool
    {
        return self::backUntil($gone)?->gte(now()) === true;
    }

    /**
     * Until when a metered service gone from its panel is taken back should its client be there again (comesBack()); null
     * for any other. No timer removes its row before (ServiceCleanup, Metering's `delete_after_days`): nobody would meter
     * that client then, and its customer could add it by its link as a service without a limit.
     */
    public static function backUntil(Subscription $subscription): ?Carbon
    {
        return $subscription->isMetered() && $subscription->status === SubscriptionStatus::Deleted
            ? $subscription->last_synced_at?->copy()->addSeconds(self::BACK_WITHIN_SECONDS)
            : null;
    }

    /**
     * When the service ended, as it now stands: null while it runs; once it ended, when it was first found so — the
     * deadline it passed, else (its traffic used up) the moment the panel said it. Support's switch leaves it as it was.
     */
    private static function endedAt(Subscription $row, ?Carbon $was, Carbon $observedAt): ?Carbon
    {
        return match ($row->status) {
            SubscriptionStatus::Active => null,
            SubscriptionStatus::Expired => $was ?? ($row->expires_at !== null && $row->expires_at->lte($observedAt) ? $row->expires_at : $observedAt),
            default => $was,
        };
    }

    /**
     * The columns that mirror the panel: counters, quota, device limit (where the panel keeps one), link, and the term —
     * the deadline once the panel started the clock, the term still waiting for the first connection, or none. A
     * deadline the panel moved (an extension made there) moves a queued renewal period with it — but not on a renewal's
     * own read (`$queueStays`: the deadline moved may be that very renewal, sent and not recorded); a device limit changed
     * there is the service's from then on, so the next extra builds on it rather than putting the old back (a renewal
     * brings its package's). A deadline past the last moment the shop keeps (LocalTime::last(): a long term first
     * connected late, a client extended on its panel by hand) is kept as that moment — the database refuses a later one,
     * and the shop gives such a service no more time (ServiceTerms). A metered service has no term, whatever its panel
     * says (meteredMirror()).
     *
     * @return array<string, mixed>
     */
    private function mirror(Subscription $row, ClientInfo $client, Carbon $observedAt, bool $queueStays = false): array
    {
        $values = [
            'upload_bytes' => self::counter($client->uploadBytes),
            'download_bytes' => self::counter($client->downloadBytes),
            'traffic_limit_bytes' => self::counter($client->totalBytes),
            // The panel's subscription server may move (another domain, port or path): the kept link follows. A panel
            // that stopped serving links leaves the last one known.
            'subscription_url' => $client->subscriptionUrl ?? $row->subscription_url,
            'last_synced_at' => $observedAt,
        ] + ($client->ipLimit !== null ? ['ip_limit' => $this->devicesOf($row, $client->ipLimit)] : []);
        if ($row->isMetered()) {
            return self::meteredMirror($client, $observedAt) + $values;
        }

        $deadline = $client->expiry->deadline();
        if ($deadline === null) {
            $pending = $client->expiry->pendingSeconds();

            // The term waiting for the first connection, in whole hours (a part of one counts as one).
            return $values + ['expires_at' => null, 'starts_at' => null, 'duration_hours' => $pending !== null ? (int) ceil($pending / ServiceTerms::HOUR) : 0];
        }

        $expiresAt = self::keptDeadline($deadline);
        $was = $row->expires_at;
        if ($was !== null && $was->equalTo($expiresAt)) {
            return $values;
        }

        return $values + [
            'expires_at' => $expiresAt,
            'starts_at' => ServiceTerms::startedAt($row, $expiresAt, $observedAt),
            'period_ends_at' => $was !== null && !$queueStays ? $row->period_ends_at?->copy()->addSeconds($expiresAt->getTimestamp() - $was->getTimestamp()) : $row->period_ends_at,
        ];
    }

    /** A panel's deadline as the row keeps it: never past the last moment the shop keeps. */
    private static function keptDeadline(\DateTimeImmutable $deadline): Carbon
    {
        return LocalTime::tooLate($deadline) ? LocalTime::last() : Carbon::instance($deadline);
    }

    /**
     * What the row of a metered service has in place of a quota and a term, which only its customer's wallet is: none — a
     * cap or an end date set on its client there by hand is never the row's, and one the row had goes —, and whether its
     * client is off on its panel (`meter_panel_off`): switched off there, or cut off by such a cap or date (a panel may
     * call that one enabled still). Switched on by the meter, the client loses both (switchClient()).
     *
     * @return array<string, mixed>
     */
    private static function meteredMirror(ClientInfo $client, Carbon $observedAt): array
    {
        return [
            'traffic_limit_bytes' => 0,
            'expires_at' => null,
            'starts_at' => null,
            'duration_hours' => 0,
            'period_ends_at' => null,
            'meter_panel_off' => !$client->enabled || self::usedUp($client, $observedAt),
        ];
    }

    /**
     * The first period of a service that waited for its first connection with renewals bought meanwhile (CustomerRenewal::
     * ahead()), once the panel's answer says its clock started: it ends their hours before the deadline (`period_ends_at`),
     * so they are ahead of it until then — a renewal now replaces them, as one queued behind a running service —, its
     * device limit queued as it is (`next_period_ip_limit`), so the end records when the period that began began
     * (ServiceTerms::periodOver()) and they are never ahead again. Nothing for any other answer, for a metered service,
     * nor on a panel that sells packages (it queues them itself).
     *
     * @return array{period_ends_at?: Carbon, next_period_ip_limit?: int}
     */
    private function firstPeriod(Subscription $row, ?ClientInfo $client): array
    {
        $deadline = $client?->expiry->deadline();
        if ($client === null || $deadline === null || $row->isMetered() || !$row->awaitsFirstUse() || $this->providers->sellsPackages($row->server)) {
            return [];
        }
        $hours = RenewalReplaces::of(CustomerRenewal::ahead($row))->hours;

        return $hours > 0 ? ['period_ends_at' => self::keptDeadline($deadline)->copy()->subHours($hours), 'next_period_ip_limit' => $row->next_period_ip_limit ?? $this->devicesOf($row, $client->ipLimit)] : [];
    }

    /**
     * The status once the panel's numbers are in: an active service whose time or traffic ran out has ended; an ended one
     * the panel extended runs again. Support's switch and a deleted row stay as they are.
     */
    private static function statusOf(Subscription $row): SubscriptionStatus
    {
        $ended = $row->isExpiredByTime() || $row->isExpiredByTraffic();

        return match ($row->status) {
            SubscriptionStatus::Active, SubscriptionStatus::Expired => $ended ? SubscriptionStatus::Expired : SubscriptionStatus::Active,
            default => $row->status,
        };
    }

    /**
     * One call to the server's panel — a delivery under way showing it is alive first (beat()) —, its outcome recorded on
     * the server (ServerHealth::contacted()).
     *
     * @template T
     * @param \Closure(ProviderInterface): T $call
     * @param-immediately-invoked-callable $call
     * @return T
     * @throws ProviderException
     */
    private function onPanel(Server $server, \Closure $call): mixed
    {
        $this->beat();
        try {
            $result = $call($this->providers->forServer($server));
        } catch (ProviderException $e) {
            $this->health->contacted($server, $e);

            throw $e;
        }
        $this->health->contacted($server, null);

        return $result;
    }

    /**
     * The client by that name on the server's panel now; null for none. `$presence` also asks whether it is connected.
     *
     * @throws ProviderException
     */
    private function clientBy(Server $server, string $name, bool $presence = false): ?ClientInfo
    {
        return $this->onPanel($server, static fn(ProviderInterface $panel): ?ClientInfo => $panel->findClient($name, $presence));
    }

    /**
     * Run `$work`, the delivery of `$order` (claimed for it by OrderService): each call to a panel on the way shows first
     * that the delivery is alive (beat()) — or stops it with DeliveryTakenOverException once another process has the order.
     *
     * @template T
     * @param \Closure(): T $work
     * @param-immediately-invoked-callable $work
     * @return T
     */
    private function delivering(Order $order, \Closure $work): mixed
    {
        $was = $this->delivering;
        $this->delivering = $order;
        try {
            return $work();
        } finally {
            $this->delivering = $was;
        }
    }

    /**
     * The delivery under way (delivering()) is alive: before a call to a panel that may take as long as LONGEST_CALL, its
     * order — untouched for BEAT_EVERY — is touched, its `updated_at` being what tells a claim a dead process left
     * (OrderService::isStale(), Transitions::reclaim()). Only while it is still being delivered and still has the moment
     * this delivery last wrote there: a claim taken over meanwhile (this one went quiet too long) stops it before the
     * call. Quietly (ChangeFeed::quietly()): no screen shows it, and no other rule reads it of an order being delivered
     * (an unpaid order's expiry reads a pending one's).
     *
     * @throws DeliveryTakenOverException
     */
    private function beat(): void
    {
        $order = $this->delivering;
        if ($order === null || $order->updated_at?->greaterThan(now()->subSeconds(self::BEAT_EVERY))) {
            return;
        }
        if (!$this->touch($order, $order->getRawOriginal($order->getUpdatedAtColumn()))) {
            throw new DeliveryTakenOverException($order->id);
        }
    }

    /**
     * Touch an order this process delivers: false when it is no longer being delivered as this delivery last wrote it
     * (`$written`, its `updated_at` then) — another process took it over. `$values`, set on it and unsaved, are written with
     * the touch, as the database keeps them.
     *
     * @param array<string, mixed> $values
     */
    private function touch(Order $order, mixed $written, array $values = []): bool
    {
        $column = $order->getUpdatedAtColumn();
        $now = $order->freshTimestamp();
        $touched = $this->feed->quietly(static fn(): int => $order->newModelQuery()
            ->whereKey($order->id)
            ->where('status', OrderStatus::Processing->value)
            ->where($column, $written)
            ->toBase()->update([$column => $now] + $values));
        if ($touched !== 1) {
            return false;
        }
        $order->setUpdatedAt($now)->syncOriginalAttributes([$column, ...array_keys($values)]);

        return true;
    }

    /**
     * Make the client on the server's `$inbounds` — written down with `$for` first (KeptClients), then asked for (makeOn():
     * one the panel made though no answer came is found and kept) — and hand it over (handOver()): its service row with
     * `$row`'s own columns, the order's `$given`, `$complete`. A panel that stopped serving links since its last check gets
     * no client where the server delivers them.
     *
     * @param Collection<int, ServerInbound> $inbounds
     * @param array<string, mixed> $row
     * @param \Closure(Subscription, string|null): void $complete Database work alone
     * @param array<string, mixed> $given What the sale writes on its order
     * @throws NoServerAvailableException|ProviderException
     */
    private function create(Server $server, Collection $inbounds, ClientSpec $spec, array $row, Order|TestAccount $for, \Closure $complete, array $given = []): Subscription
    {
        if ($server->delivery()->link() && !$this->onPanel($server, static fn(ProviderInterface $panel): bool => $panel->servesSubscriptions())) {
            throw new NoServerAvailableException("پنل «{$server->name}» لینک اشتراک نمی‌دهد؛ " . ServerReadiness::noLinks($this->providers->capabilities($server)));
        }

        $observed = now();
        $kept = new KeptClient(
            $server->id,
            $spec->name,
            $observed->getTimestamp(),
            self::keptTerms($spec->totalBytes, $spec->expiry, $spec->ipLimit),
            $spec->enabled,
            $this->providers->sellsPackages($server),
            self::kept($row),
            $given,
        );
        $for instanceof Order ? $this->markDelivery($for, KeptClients::sending($kept)) : $this->clients->keepTest($for, $kept);
        $client = $this->makeOn($server, $inbounds->pluck('remote_key')->values()->all(), $spec, $for);

        return $this->handOver($server, $kept, $client, $observed, $for, $complete);
    }

    /**
     * A sale's or a test's client that is on the server's panel (`$client`, asked at `$observed`), made as `$kept` says —
     * now, or by a try before this one —, given its service row: the columns kept, the rest as the panel answered, with
     * `$complete` in the transaction that writes it and lets go of what was kept. The customer gets what the server
     * delivers («تحویل سرویس», Server::delivery()), and the sale fails rather than hand over less:
     * - the subscription link: a panel that answers without one has the client taken back;
     * - configs: read at once (madeConfigs()). On a server delivering configs alone, a panel that fails to give them, or
     *   gives none, has the client taken back (its failure kept behind the reason, for the owner's diagnosis); such a
     *   server never asks about links, and keeps whatever link the panel gave (or none). One delivering the link too
     *   hands the link over without them — it carries every config —, the configs read at the next look, and tells
     *   `$complete` so in the owner's words (NO_CONFIGS_YET, then the panel's own): a panel that keeps failing them is
     *   noticed on the orders it delivers;
     * - the username and password: a panel that answers without them has the client taken back; they are kept with the
     *   row (ServiceCredentials), as they are on every change recorded (record()).
     * A client made switched off has no configs read: they are read once it runs.
     * A transaction that fails has the client taken back too; one a deadlock aborts is tried again first, `$for` read afresh
     * (what `$complete` wrote is in memory still, though rolled back). A client is taken back only while the delivery is
     * still this process's (undelivered()).
     *
     * @param \Closure(Subscription, string|null): void $complete Database work alone
     * @throws NoServerAvailableException|ProviderException
     */
    private function handOver(Server $server, KeptClient $kept, ClientInfo $client, Carbon $observed, Order|TestAccount $for, \Closure $complete): Subscription
    {
        $delivery = $server->delivery();
        $refusal = match (true) {
            $delivery->link() && $client->subscriptionUrl === null => 'برای کلاینت لینک اشتراک نساخت؛ سرور را دوباره بررسی کنید.',
            $delivery->credentials() && !self::givesCredentials($client) => self::NO_CREDENTIALS,
            default => null,
        };
        $written = $for->getRawOriginal($for->getUpdatedAtColumn());
        if ($refusal !== null) {
            throw new NoServerAvailableException("پنل «{$server->name}» {$refusal}", 0, $this->undelivered($server, $kept->name, $for, $written));
        }

        try {
            $configs = null;
            $shortfall = null;
            // A client made switched off (a metered service its buyer's wallet cannot pay for yet) has none to read: a panel
            // may give it notice configs in place of its own. The service's screen reads them once it runs (move()'s rule).
            if ($delivery->configs() && $kept->enabled) {
                // One more call to the panel: the delivery shows it is alive first, as onPanel() does.
                $this->beat();
                [$configs, $failure] = $this->madeConfigs($server, $client->name);
                if ($configs === null && !$delivery->link()) {
                    // Never the panel's own failure past this point — named() would read a refusal as a name taken —, but
                    // kept behind the reason, for the owner's diagnosis (OrderService).
                    throw new NoServerAvailableException("پنل «{$server->name}» " . self::NO_CONFIGS, 0, $failure);
                }
                if ($configs === null) {
                    $shortfall = "پنل «{$server->name}» " . self::NO_CONFIGS_YET . ($failure !== null ? ' ' . ProviderErrorPresenter::describe($failure) : '');
                }
            }

            // As this delivery last wrote it (beat()): what the transaction below writes may be rolled back.
            $written = $for->getRawOriginal($for->getUpdatedAtColumn());
            $tries = 0;

            return $this->db->transaction(function () use ($server, $kept, $client, $configs, $shortfall, $observed, $for, $complete, &$tries): Subscription {
                if ($tries++ > 0) {
                    $for->refresh();
                }
                // Whose it is and of which plan, as the order or the test says now, its row locked: an account may be merged,
                // the panel being asked meanwhile, a plan deleted, since it was kept.
                if ($for instanceof Order) {
                    $for->belongsNow();
                    $row = ['user_id' => $for->user_id, 'plan_id' => $for->plan_id];
                } else {
                    $row = ['user_id' => (int) (TestAccount::query()->whereKey($for->id)->lockForUpdate()->value('user_id') ?? $for->user_id)];
                }
                $row += self::restored($kept->row);
                $subscription = new Subscription($row + [
                    'server_id' => $server->id,
                    'remote_name' => $client->name,
                    'status' => SubscriptionStatus::Active,
                    'ip_limit' => $kept->terms['ip_limit'],
                ]);
                // A metered service's meter starts from the new client's count: nothing before it is charged.
                $subscription->fill($this->mirror($subscription, $client, $observed) + ['configs' => $configs] + ($subscription->isMetered() ? ['meter_counter_bytes' => self::reading($client)] : []));
                ServiceCredentials::keep($subscription, $client->credentials);
                $subscription->save();
                $this->clients->forget($for);
                if ($for instanceof Order) {
                    $for->forceFill(['subscription_id' => $subscription->id] + $kept->given)->save();
                    // Whoever words the delivery reads the service off this order.
                    $for->setRelation('subscription', $subscription);
                }
                $complete($subscription, $shortfall);

                return $subscription;
            }, Ledger::ATTEMPTS);
        } catch (\Throwable $e) {
            $left = $this->undelivered($server, $kept->name, $for, $written);
            if ($left !== null && $e instanceof NoServerAvailableException) {
                // The client left is the owner's to know with the reason, whatever the panel said before it.
                throw new NoServerAvailableException($e->getMessage(), 0, $left);
            }

            throw $e;
        }
    }

    /**
     * The client of a delivery that fell through taken off its panel: null once it is gone, else the panel's failure, for the
     * owner's diagnosis — the client stays kept, for the order's next try. Left alone, too, when the order is no longer this
     * process's (`$written`: when this delivery last wrote it) or a service has the client: the process that took the order
     * over finds the same client by what is kept, and may have handed it over.
     *
     * @throws DeliveryTakenOverException when another process has the order: it is that one's to fulfil or fail
     */
    private function undelivered(Server $server, string $name, Order|TestAccount $for, mixed $written): ?ProviderException
    {
        if ($for instanceof Order) {
            try {
                $its = $this->touch($for, $written);
                $stays = !$its || self::keptAs($server, $name);
                $for->refresh();
            } catch (\PDOException $e) {
                // The database is gone: whether another process has the order cannot be asked.
                $this->logger->error('Order {order} could not be read: {message}', ['order' => $for->id, 'message' => $e->getMessage()]);
                [$its, $stays] = [true, true];
            }
            if ($stays) {
                $this->logger->warning('Client {name} of order {order} stays on {server}: another process may have handed it over; a next try of the order looks for it', ['name' => $name, 'order' => $for->id, 'server' => $server->name]);

                return $its ? null : throw new DeliveryTakenOverException($for->id);
            }
        }

        return $this->withdraw($server, $name, $for);
    }

    /** takeBack() of a sale's or a test's client: what is kept of it goes with it; one that stays is told to the owner. */
    private function withdraw(Server $server, string $name, Order|TestAccount $for): ?ProviderException
    {
        $failure = $this->takeBack($server, $name);
        if ($failure === null) {
            $this->clients->forget($for);

            return null;
        }
        $this->tellLeft($server, $name, $for);

        return $failure->maybeLeft($name, retried: $for instanceof Order);
    }

    /** Whether the panel gave the client a username and password. */
    private static function givesCredentials(ClientInfo $client): bool
    {
        return $client->credentials?->isEmpty() === false;
    }

    /**
     * The configs of a client just made on the server — a sale's (create()), a moved service's on its target (move()) —
     * as its panel gives them now (ServiceConfigs::required()): the list, or null — with the panel's failure when it failed
     * rather than gave none; either logged. Whether the delivery can do without them is the caller's.
     *
     * @return array{list<string>|null, ProviderException|null}
     */
    private function madeConfigs(Server $server, string $name): array
    {
        try {
            $configs = $this->configs->required($server, $name);
        } catch (ProviderException $e) {
            $this->logger->warning('{server} made client {name} but did not give its config links: {message}', ['server' => $server->name, 'name' => $name, 'message' => $e->getMessage()]);

            return [null, $e];
        }
        if ($configs === []) {
            $this->logger->warning('{server} made client {name} but gave no config links for it', ['server' => $server->name, 'name' => $name]);

            return [null, null];
        }

        return [$configs, null];
    }

    /**
     * Keep configs a change read onto its held row — through the model, whose cast writes the list as JSON: a lease's
     * write is a plain UPDATE (Lease::write()). Nothing is written when the row has them already.
     *
     * @param list<string>|null $configs
     */
    private static function keepConfigs(Subscription $subscription, ?array $configs): void
    {
        $subscription->configs = $configs;
        $subscription->save();
    }

    /**
     * Delete a client just made for something that fell through; a failure is never thrown over the reason — a move's
     * client is written down to be removed once that panel answers (`$left`), any other logged for the admin —, but
     * returned; null once the client is gone.
     *
     * @param (\Closure(Server, string): void)|null $left
     */
    private function takeBack(Server $server, string $name, ?\Closure $left = null): ?ProviderException
    {
        try {
            $this->providers->forServer($server)->deleteClient($name);
        } catch (NotFoundException) {
            // Gone from the panel already.
        } catch (ProviderException $e) {
            if ($left === null) {
                $this->logger->error($e->mayHaveBeenDone()
                    ? '{server} did not say whether it took back client {name}; delete it there by hand if it is still there: {message}'
                    : 'Could not take back client {name} on {server}; delete it by hand: {message}', ['name' => $name, 'server' => $server->name, 'message' => $e->getMessage()]);

                return $e;
            }
            $left($server, $name);
            $this->logger->warning('Could not take back client {name} on {server}; it is removed once that panel answers: {message}', ['name' => $name, 'server' => $server->name, 'message' => $e->getMessage()]);

            return $e;
        }

        return null;
    }

    /** The meter of «پرداخت به ازای مصرف» (Metering\Services\Meter), resolved when needed: it switches through this service. */
    private function meter(): Meter
    {
        $meter = $this->container->get(Meter::class);

        return $meter instanceof Meter ? $meter : throw new \LogicException('The container gave no meter.');
    }

    /**
     * The client of a service already sold (spec()): with these terms — a metered one with no cap and no end date,
     * whatever its panel or its row says: its customer's wallet is all that stops it.
     */
    private function specOf(Subscription $subscription, string $name, int $totalBytes, Expiry $expiry, int $ipLimit, bool $enabled): ClientSpec
    {
        return $subscription->isMetered()
            ? $this->spec(self::ownerOf($subscription), $name, 0, Expiry::never(), $ipLimit, $enabled)
            : $this->spec(self::ownerOf($subscription), $name, $totalBytes, $expiry, $ipLimit, $enabled);
    }

    /**
     * The held service's customer: read again when their account is gone since the row was read — merged into another, which
     * has the service now (AccountMerger holds no service).
     *
     * @throws ModelNotFoundException when the service is gone
     */
    private static function ownerOf(Subscription $subscription): User
    {
        $owner = $subscription->getRelationValue('user');
        if ($owner instanceof User) {
            return $owner;
        }
        $now = $subscription->newModelQuery()->whereKey($subscription->id)->value('user_id') ?? throw (new ModelNotFoundException())->setModel(Subscription::class, [$subscription->id]);
        $subscription->setAttribute('user_id', (int) $now)->syncOriginalAttribute('user_id')->unsetRelation('user');

        return $subscription->user;
    }

    /** The client a customer's service is on its panel: their Telegram id and comment, and what it is given. */
    private function spec(User $user, string $name, int $totalBytes, Expiry $expiry, int $ipLimit, bool $enabled = true): ClientSpec
    {
        return new ClientSpec(
            name: $name,
            totalBytes: $totalBytes,
            expiry: $expiry,
            ipLimit: $ipLimit,
            telegramId: $user->telegram_id,
            comment: $this->naming->comment($user),
            enabled: $enabled,
        );
    }
}
