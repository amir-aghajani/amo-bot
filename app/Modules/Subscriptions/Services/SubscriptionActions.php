<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Core\Database\KeyedRequest;
use App\Core\Database\KeyedRequests;
use App\Core\Exceptions\DomainRuleException;
use App\Core\Exceptions\KeyReusedException;
use App\Core\Exceptions\RequestUnderWayException;
use App\Core\Exceptions\RequestUnsureException;
use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Exceptions\ValidationException;
use App\Core\Security\RateLimiter;
use App\Modules\Accounts\Models\AccountMerge;
use App\Modules\Agency\Exceptions\TrafficShortException;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Auth\Actor;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Auth\StaffGrant;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Exceptions\SellingSuspendedException;
use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Metering\Enums\MeterState;
use App\Modules\Metering\MeteredGates;
use App\Modules\Metering\Services\MeteringSettings;
use App\Modules\Metering\Services\UsageRollup;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Exceptions\ServiceChangedHandsException;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Exceptions\PanelFailedException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Providers\Services\ServerReadiness;
use App\Modules\Subscriptions\DTO\Gift;
use App\Modules\Subscriptions\DTO\RefundQuote;
use App\Modules\Subscriptions\Enums\SubscriptionAction;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ChangeUnsureException;
use App\Modules\Subscriptions\Exceptions\MoveException;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Exceptions\TermTooLongException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Users\Models\User;
use App\Support\Money;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Log\LoggerInterface;

/**
 * The subscriptions screen's operations on one service — both panels, and the website's admin API: read the panel
 * again, add days and traffic, switch off or on, move to another server, delete (with part of what was paid given back
 * to the wallet, RefundQuotes). Each is allowed by the service's state (allowed()) and by who asks (the Actor), done on
 * the panel by ProvisioningService, and told to the customer here (a switch always; an extension unless the admin says
 * not to; a move with its new link; a delete of a service that still ran, or with money given back; a sync never).
 *
 * Rules by who asks:
 * - A panel's failure is a 502 worded for the reader: the owner gets the diagnosis, anyone else the summary.
 * - Leaving a client on an unreachable panel (a move or delete without contacting it) is the owner's call in the main
 *   shop; elsewhere — an agent's shop, or the website's admins — only while that panel is in backoff (mayLeave()).
 * - Traffic added to a service of an agent's shop comes out of the agent's pool (extend()); while the shop's selling is
 *   suspended only the owner extends one, and only the owner moves one onto a server they keep from the shop.
 * - A shop admin never changes their own service (notTheirOwn()).
 * - Panel work from an agent's shop or the website's admins is rate-limited (PANEL_WORK per PANEL_WORK_WINDOW, per
 *   shop); the owner in the main shop is not.
 *
 * On a server that sells fixed packages (Capabilities::$packages) a service takes no traffic, days only where its panel
 * adds them (Capabilities::$addDays), and no move to or from it.
 *
 * A service the wallet pays as it is used («پرداخت به ازای مصرف», MeteredGates) takes no days nor traffic, goes to no
 * other customer, gives nothing back with its delete and never leaves its client on its panel — and is the one service
 * its own customer deletes (deleteOwn()). Whoever deletes one, what it used last is read and charged first
 * (ProvisioningService::delete()), and once it was its customer's last, their charges are gathered into their usage order
 * at once (UsageRollup::closeFor()).
 */
final class SubscriptionActions
{
    /** Refusal of mayLeave(): the panel answers, so its client may not be left on it. */
    public const LEAVE_REFUSED = 'پنل سرور «%s» در دسترس است؛ کلاینت این سرویس فقط وقتی روی پنل می‌ماند که پنل جواب ندهد.';

    /**
     * Panel operations a shop may run from this screen per PANEL_WORK_WINDOW seconds (the owner in the main shop is not
     * counted): enough for a move batch, never a flood that would put a panel out of reach for every shop.
     */
    public const PANEL_WORK = 60;
    public const PANEL_WORK_WINDOW = 60;

    /** The refusal past PANEL_WORK; TooManyAttemptsException::wait() adds the wait. */
    public const TOO_MUCH_PANEL_WORK = 'درخواست‌های زیادی به پنل سرورها فرستاده‌اید';

    /** Why a service is not deleted while an order of it is not finished with (%d: that order's number). */
    public const OPEN_ORDER = 'سفارش #%d این سرویس هنوز تمام نشده است (در انتظار پرداخت، در حال تحویل یا تحویل ناموفق)؛ اول آن را تحویل، لغو یا بازپرداخت کنید، بعد سرویس را حذف کنید.';

    /**
     * Refusals of money given back with a delete (`refund_amount`), the paid amount for each %s — and for QUOTE_STALE and
     * QUOTE_CHANGED, what was paid now and the amount worked out now —; of one sent without the fingerprint of the quote
     * the amount was chosen from (`refund_fingerprint`); and of a delete that gives nothing back, asked while other orders
     * counted (DELETE_STALE: a renewal paid since would go with nothing given back; the same two amounts).
     */
    public const DELETE_STALE = 'بعد از این سوال، سفارش‌ها یا وضعیت سرویس عوض شده است؛ برای همین سرویس حذف نشد. پرداختی دوره فعلی الان %s و مبلغ محاسبه‌شده برای بازگشت وجه %s است؛ دوباره بررسی کنید.';
    public const REFUND_NOT_WHOLE = 'مبلغ بازگشت به کیف پول را به تومان و عدد صحیح بنویسید.';
    public const NOTHING_PAID = 'برای دوره فعلی این سرویس پرداختی از مشتری فعلی‌اش ثبت نشده است (مثلا سرویس با لینک اضافه شده، از ربات دیگری آمده، هدیه بوده یا صاحب قبلی‌اش آن را خریده است)؛ چیزی به کیف پول برنمی‌گردد.';
    public const ENDED = 'این سرویس تمام شده است (زمانش گذشته یا حجمش تمام شده)؛ برای سرویس تمام‌شده چیزی به کیف پول برنمی‌گردد.';
    public const ABOVE_PAID = 'مبلغ بازگشت به کیف پول از پرداختی دوره فعلی این سرویس (%s) بیشتر است.';
    public const QUOTE_STALE = 'محاسبه بازگشت وجه این سرویس از وقتی مبلغ را دیدید تغییر کرده است: پرداختی دوره فعلی الان %s و مبلغ محاسبه‌شده %s است. مبلغ را دوباره بررسی کنید.';
    public const QUOTE_CHANGED = 'محاسبه بازگشت وجه این سرویس همین حالا تغییر کرد و سرویس هنوز در فروشگاه است: پرداختی دوره فعلی الان %s و مبلغ محاسبه‌شده %s است. مبلغ را دوباره بررسی کنید.';
    public const QUOTE_UNSEEN = 'همراه مبلغ بازگشت، شناسه محاسبه‌ای که مبلغ از آن انتخاب شده هم باید فرستاده شود؛ محاسبه بازگشت وجه را دوباره باز کنید.';

    /**
     * Refusals on a server that sells fixed packages (Capabilities::$packages), here and in the bulk work of the servers'
     * pages (Grants, ServerMigrations): a move from it and onto it (the move's own refusal, ServerSelector::moveTarget()),
     * traffic, days where its panel adds none, both.
     */
    public const PACKAGE_MOVE_FROM = 'این سرور پکیجی است؛ سرویسی از آن منتقل نمی‌شود.';
    public const PACKAGE_MOVE_TO = ServerSelector::NO_MOVE_TO_PACKAGES;
    public const PACKAGE_TRAFFIC = 'این سرور پکیجی است؛ حجم به سرویس‌هایش اضافه نمی‌شود.';
    public const PACKAGE_DAYS = 'این سرور پکیجی است؛ زمان به سرویس‌هایش اضافه نمی‌شود.';
    public const PACKAGE_EXTEND = 'این سرور پکیجی است؛ زمان و حجم به سرویس‌هایش اضافه نمی‌شود.';

    /**
     * Traffic for the services of a server whose panel holds no client to a limit (Capabilities::$quota), here, in a
     * server's grant and on the bot's form of one. The panels' copy (lib/quota.ts) is held to it.
     */
    public const NO_QUOTA_TRAFFIC = 'پنل این سرور حجم را محدود نمی‌کند؛ حجم به سرویس‌هایش اضافه نمی‌شود.';

    /** A move to such a server while a renewal by a plan with a traffic limit is not finished with (limitedRenewals()): the order's number. */
    public const NO_QUOTA_OPEN_RENEWAL = "پنل این سرور حجم را محدود نمی‌کند و تمدید این سرویس با پلن حجم‌دار هنوز تمام نشده است (سفارش \u{200E}#%d)؛ اول آن سفارش را تمام یا لغو کنید، بعد سرویس را منتقل کنید.";

    /** After a panel's failure, when the switch or the delete it was asked for may have been made: either is safe to ask again. */
    public const MAYBE_DONE = 'معلوم نیست این کار روی پنل انجام شده باشد؛ چند دقیقه دیگر دوباره امتحان کنید تا وضعیتش مشخص شود.';

    /** What an extension's Idempotency-Key came to once it was given (extend()): no more to say, the service shows it. */
    private const EXTENDED = 'extended';

    /** Days for a service that never ends. */
    private const NO_END = 'این سرویس تاریخ پایان ندارد؛ نمی‌شود به آن روز اضافه کرد.';

    /** One with neither an end nor a traffic limit: nothing to extend. */
    private const NO_LIMITS = 'این سرویس نه تاریخ پایان دارد نه سقف حجم؛ نمی‌شود چیزی به آن اضافه کرد.';

    /** A switch asked of a service frozen with its server, and «فعال‌کردن» of one switched off on a server frozen now. */
    public const FROZEN = 'این سرویس همراه سرورش متوقف شده است و با راه افتادن دوباره سرویس‌های سرور، خودش فعال می‌شود.';
    public const SERVER_FROZEN = 'سرویس‌های این سرور متوقف‌اند؛ بعد از راه افتادن دوباره آن‌ها می‌شود این سرویس را فعال کرد.';

    /**
     * Services a customer deletes themselves (deleteOwn()) per CUSTOMER_DELETE_WINDOW seconds: each asks its panel, and a
     * new one may be bought for nothing but its creation fee.
     */
    public const CUSTOMER_DELETES = 10;
    public const CUSTOMER_DELETE_WINDOW = 3600;

    /** The refusal past CUSTOMER_DELETES; TooManyAttemptsException::wait() adds the wait. */
    private const TOO_MANY_DELETES = 'سرویس‌های زیادی را حذف کرده‌اید';

    /** The column withOpenOrder() reads a service with: the number of its open order, or null. */
    private const OPEN_ORDER_COLUMN = 'open_order_id';

    public function __construct(
        private readonly ProvisioningService $provisioning,
        private readonly ServiceConfigs $configs,
        private readonly CustomerNotifier $notifier,
        private readonly ShopReports $reports,
        private readonly TrafficPool $pool,
        private readonly RefundQuotes $quotes,
        private readonly RateLimiter $limiter,
        private readonly ProviderRegistry $providers,
        private readonly ServerReadiness $readiness,
        private readonly MeteringSettings $metering,
        private readonly UsageRollup $rollup,
        private readonly KeyedRequests $requests,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Read the client again from its panel (counters, quota, term, link) — and its configs, where its server delivers them
     * (ServiceConfigs::refresh(): a panel that fails them leaves the last ones kept); a client the panel no longer has
     * marks the service deleted.
     *
     * @throws ValidationException|PanelFailedException|TooManyAttemptsException
     */
    public function sync(Subscription $subscription, Actor $actor): void
    {
        $this->allow($subscription, SubscriptionAction::Sync);
        $this->panelWork($subscription, $actor);
        $this->onPanel($subscription, $actor, fn() => $this->provisioning->inspect($subscription));
        $this->configs->refresh($subscription);
    }

    /**
     * «افزایش زمان و حجم»: days and traffic on top of what the service has — exactly what a grant gives
     * (ProvisioningService::grant()) — checked against the panel right now: a service the panel ended or switched off
     * takes nothing, one on a server selling fixed packages days alone, where its panel adds them (fits()) — days such a
     * panel may have sold though its answer was lost are a 502 saying so (ProvisioningService::PACKAGE_MAYBE_BOUGHT).
     * In an agent's shop the traffic is drawn from the agent's pool before any panel is asked (refused under
     * `traffic_gb` when short) and given back if the extension fails (TrafficPool::extending()); days cost nothing. The
     * customer is notified, with the note, unless `notify` is off.
     *
     * Under the request's Idempotency-Key `$key`, when it sent one, the same extension asked again finds it given: nothing
     * added, drawn or said again (KeyedRequests::once()). One whose panel gave no answer may have been given
     * (mayHaveGiven()), and is refused under its key rather than added on top.
     *
     * @param array<string, mixed> $input {days, traffic_gb, note?, notify?}
     * @throws ActorRefusedException 403 a shop admin's own service
     * @throws KeyReusedException 422 on `idempotency_key`: the key was another request's
     * @throws RequestUnderWayException|RequestUnsureException 409: the first try is still at work, or may have been given
     * @throws ValidationException|PanelFailedException|ServiceBusyException|TooManyAttemptsException
     */
    public function extend(Subscription $subscription, Actor $actor, array $input, ?string $key = null): void
    {
        self::notTheirOwn($subscription, $actor);
        $gift = Gift::fromInput($input, 'note');
        $request = KeyedRequest::of($key, $subscription->shop()->id, 'extend', ['service' => $subscription->id, 'days' => $gift->days, 'bytes' => $gift->bytes, 'note' => $gift->note, 'notify' => $gift->notify]);
        // Asked before the service's state: what the key gave it may be why it would take no more.
        if ($this->requests->answered($request) !== null) {
            return;
        }
        $this->allow($subscription, SubscriptionAction::Extend);
        // An agent's shop whose selling is suspended gives nothing from its pool by hand either — but the owner may.
        if (!$actor->isOwner() && !$subscription->shop()->sells()) {
            throw ValidationException::on('status', SellingSuspendedException::STAFF);
        }
        $this->fits($subscription, $gift);
        $this->panelWork($subscription, $actor);

        $give = fn() => $this->onPanel($subscription, $actor, function () use ($subscription, $gift): void {
            // The grant adds to what the panel says right now, so the service must still take it after the read — a read
            // that gets no answer has given nothing (mayHaveGiven()).
            $client = ProviderException::readBefore(fn(): ?ClientInfo => $this->provisioning->inspect($subscription));
            $this->allow($subscription, SubscriptionAction::Extend);
            // grant() sends the client switched on: one switched off on the panel itself is left alone. One frozen with its
            // server is off there by the freeze, and stays so.
            if ($client === null || !($client->enabled || $subscription->isFrozen())) {
                throw ValidationException::on('status', 'این سرویس روی پنل غیرفعال شده است؛ زمان و حجم فقط به سرویس فعال اضافه می‌شود.');
            }
            $this->fits($subscription, $gift);
            try {
                $this->provisioning->grant($subscription, $gift->days, $gift->bytes);
            } catch (ProviderException $e) {
                // Days a package panel may have sold the shop though its answer was lost: never sent again unasked.
                if ($e->mayHaveBeenDone() && $this->providers->sellsPackages($subscription->server)) {
                    throw new PanelFailedException("پنل «{$subscription->server->name}»: " . ProvisioningService::PACKAGE_MAYBE_BOUGHT, $e);
                }

                throw $e;
            }
        });
        $earlier = $this->requests->once($request, function () use ($subscription, $actor, $gift, $give): string {
            if ($subscription->shop()->isMain() || $gift->bytes === 0) {
                $give();
            } else {
                try {
                    $this->pool->extending($subscription, $actor, $gift->bytes, $give);
                } catch (TrafficShortException $e) {
                    throw ValidationException::on('traffic_gb', $e->getMessage());
                }
            }

            return self::EXTENDED;
        }, self::mayHaveGiven(...));
        if ($earlier !== null) {
            return;
        }

        $this->logger->info('Subscription {id} ({name}) extended by {reviewer}: {days} days and {bytes} bytes', [
            'id' => $subscription->id,
            'name' => $subscription->remote_name,
            'reviewer' => $actor->reviewer,
            'days' => $gift->days,
            'bytes' => $gift->bytes,
        ]);
        if ($gift->notify) {
            $this->notifier->serviceGranted($subscription, $gift->days, $gift->bytes, $gift->note);
        }
    }

    /**
     * Whether an extension that failed so may have been given all the same: its panel may have taken the change though no
     * answer came (ProviderException::mayHaveBeenDone()), or something of the shop's own failed after it. A refusal, or a
     * service gone, gave nothing.
     */
    private static function mayHaveGiven(\Throwable $failure): bool
    {
        if ($failure instanceof PanelFailedException) {
            $panel = $failure->getPrevious();

            return $panel instanceof ProviderException && $panel->mayHaveBeenDone();
        }

        return !$failure instanceof DomainRuleException && !$failure instanceof ModelNotFoundException;
    }

    /**
     * Switch the client off; the customer is notified, with the admin's note.
     *
     * @throws ActorRefusedException 403 a shop admin's own service
     * @throws ValidationException|PanelFailedException|ServiceBusyException|TooManyAttemptsException
     */
    public function disable(Subscription $subscription, Actor $actor, ?string $note): void
    {
        $this->switchClient($subscription, $actor, false, $note);
    }

    /**
     * Switch the client back on; the customer is notified.
     *
     * @throws ActorRefusedException 403 a shop admin's own service
     * @throws ValidationException|PanelFailedException|ServiceBusyException|TooManyAttemptsException
     */
    public function enable(Subscription $subscription, Actor $actor): void
    {
        $this->switchClient($subscription, $actor, true);
    }

    /**
     * Move the service to another server with what is left of it (ProvisioningService::move()); the customer gets what the
     * target hands over (its link, its configs). A refusal under `server_id` is about the target (no service can go
     * there, so a batch stops), one under `leave_previous` about the previous server (LEAVE_REFUSED: it answers, so no
     * service on it leaves its client there; a batch stops too), one under `status` about this service alone (a batch
     * moves on). Neither server may sell fixed packages: a package is the panel's to make, never carried over. What the
     * target cannot take of this service is the service's own refusal: a traffic limit it has, or an open renewal brings
     * (unheld()), where the panel holds none; a meter where the panel does not switch clients; a plan with nothing to
     * sell there (aboutTarget()). The service's own server is a target only after a move cut short that cannot be
     * finished: its client is made anew there (`$leavePrevious`), whoever keeps that server from the shop.
     *
     * @param bool $leavePrevious do not contact the previous server (out of reach): its client stays there, written down
     *                            to be removed once that panel answers (ProvisioningService::move()) — the server a move
     *                            cut short was to counts as it (waitsForSilentServer())
     * @throws ActorRefusedException 403 a shop admin's own service (a client left behind would be a second one)
     * @throws ValidationException|NoServerAvailableException|MoveException|ServiceBusyException|TooManyAttemptsException
     */
    public function move(Subscription $subscription, Actor $actor, ?int $serverId, bool $leavePrevious): void
    {
        self::notTheirOwn($subscription, $actor);
        $this->allow($subscription, SubscriptionAction::Move);
        if ($leavePrevious && !ProvisioningService::waitsForSilentServer($subscription)) {
            $this->mayLeave($subscription, $actor, 'leave_previous');
        }
        $target = Server::query()->find($serverId ?? 0);
        // A server the owner keeps from the service's shop takes none of its staff's moves, and answers them as one that
        // does not exist, before anything else about it: its name is not theirs to read. The owner's own may go there.
        $hidden = $target !== null && !$actor->isOwner() && $target->id !== $subscription->server_id && $subscription->shop()->hidesServer($target->id);
        if ($target === null || $hidden) {
            throw ValidationException::on('server_id', 'سرور مقصد را انتخاب کنید.');
        }
        if ($this->providers->sellsPackages($target)) {
            throw ValidationException::on('server_id', sprintf('«%s»: %s', $target->name, self::PACKAGE_MOVE_TO));
        }
        $unheld = $this->unheld($subscription, $target);
        if ($unheld !== null) {
            throw ValidationException::on('status', sprintf('«%s»: %s', $target->name, $unheld));
        }

        $this->panelWork($subscription, $actor);
        try {
            $this->provisioning->move($subscription, $target, $leavePrevious, tells: true);
        } catch (NoServerAvailableException $e) {
            throw $this->aboutTarget($target) ? $e : ValidationException::on('status', $e->getMessage());
        } catch (MoveException $e) {
            throw $e->worded(static fn(ProviderException $panel): string => self::panelWords($actor, $panel));
        }
        $this->notifier->serviceMoved($subscription);
    }

    /**
     * Delete the service for good: its client off the panel and its row gone (ProvisioningService::delete()). Refused
     * while an order of it is not finished with (Order::OPEN) — asked under the service's row lock before its panel is,
     * and again as the row is removed. The report group hears every one; the customer when a running service was taken
     * away, or money given back — not for a refund, which says it in its own message.
     *
     * With `$giveBack` above 0 («بازگشت به کیف پول», whole Toman), that much goes to the customer's wallet (RefundQuotes):
     * asked of an actor who holds `refunds`, with the fingerprint of the quote the amount was chosen from, refused
     * (refusal()) before the panel is asked and again under the row lock with the orders locked; the credit and what goes
     * with it (RefundQuotes::give()) are written in the transaction that removes the row, never for a service kept, and
     * logged with the amount and who gave it. In full: docs/Internals-Commerce.md, «Payments». A delete that gives nothing
     * back is held to the fingerprint alike when one is sent: what its question said of the service's orders still holds.
     *
     * @param bool $leavePanel do not contact the panel (out of reach): the row goes and the client stays on the panel
     *                         for the admin to remove
     * @param Order|null $refunded the purchase whose refund takes the service back (RefundedDeliveries)
     * @param numeric-string|null $giveBack what to give back to the customer's wallet; null or 0 for nothing
     * @param string|null $fingerprint the fingerprint of the quote the question showed (`refund_fingerprint`,
     *                                 RefundQuotes::FINGERPRINT); asked with any `$giveBack` above 0
     * @throws ActorRefusedException 403 a shop admin's own service; money given back without `refunds`
     * @throws ValidationException 422 on `status` (OPEN_ORDER, mayLeave()), on `leave_panel` (a metered service's:
     *                             MeteredGates::LEAVE_ON_PANEL), on `refund_amount` (refusal(); a metered service's:
     *                             MeteredGates::PRORATED_REFUND), on `refund_fingerprint`
     * @throws PanelFailedException|ServiceBusyException|TooManyAttemptsException
     * @throws ModelNotFoundException when the service is gone meanwhile
     */
    public function delete(Subscription $subscription, Actor $actor, ?string $note, bool $leavePanel, ?Order $refunded = null, ?string $giveBack = null, ?string $fingerprint = null): void
    {
        self::notTheirOwn($subscription, $actor);
        $giveBack = $giveBack !== null && Money::isPositive($giveBack) ? Money::normalize($giveBack) : null;
        if ($giveBack !== null && $refunded !== null) {
            throw new \LogicException('A refund of its purchase gives a service\'s money back by itself.');
        }
        if ($giveBack !== null && !$actor->holds(StaffGrant::Refunds)) {
            throw ActorRefusedException::refundsNotGranted();
        }
        if ($giveBack !== null && $subscription->isMetered()) {
            throw ValidationException::on('refund_amount', MeteredGates::PRORATED_REFUND);
        }
        // A quote's fingerprint as RefundQuotes makes it — a button's data that is anything else is no quote's.
        if (($giveBack !== null || ($fingerprint ?? '') !== '') && preg_match(RefundQuotes::FINGERPRINT, $fingerprint ?? '') !== 1) {
            throw ValidationException::on('refund_fingerprint', self::QUOTE_UNSEEN);
        }
        // Its client gone from the panel already leaves nothing there to read.
        if ($leavePanel && $subscription->isMetered() && $subscription->status !== SubscriptionStatus::Deleted) {
            throw ValidationException::on('leave_panel', MeteredGates::LEAVE_ON_PANEL);
        }
        $seen = (string) $fingerprint;
        [$open, $refusal] = $this->db->transaction(function () use ($subscription, $giveBack, $seen): array {
            // Its customer's of now: the quote counts their own orders, which a merge of their account moves.
            $subscription->belongsNow();

            return [
                self::orderHolding($subscription, Order::OPEN),
                $seen === '' ? null : self::refusal($giveBack, $seen, $this->quotes->quote($subscription)),
            ];
        });
        self::unlessOpen($open);
        if ($refusal !== null) {
            throw $refusal;
        }
        if ($leavePanel) {
            $this->mayLeave($subscription, $actor, 'status');
        }
        $this->panelWork($subscription, $actor);
        $running = $subscription->isInForce();
        // A client the panel had lost already is left nowhere.
        $leftOnPanel = $leavePanel && $subscription->status !== SubscriptionStatus::Deleted;
        [$quote, $refused, $given] = [null, null, null];
        $kept = function (Subscription $held) use ($giveBack, $seen, &$quote, &$refused): bool {
            if (self::orderHolding($held, Order::OPEN) !== null) {
                return true;
            }
            if ($seen === '') {
                return false;
            }
            // Worked out again under the lock, its orders still the service's: what is counted may have changed.
            $quote = $this->quotes->held($held);
            $refused = self::refusal($giveBack, $seen, $quote, removing: true);

            return $refused !== null;
        };
        $removed = function (Subscription $gone) use ($actor, $note, $refunded, $leftOnPanel, $giveBack, &$quote, &$given): void {
            $this->reports->serviceDeleted($gone, $actor, $note, $refunded, $leftOnPanel, $giveBack !== null && $quote !== null ? $giveBack : null);
            $given = null;
            if ($giveBack !== null && $quote !== null) {
                $this->quotes->give($gone, $quote, $giveBack, $actor->reviewer, $leftOnPanel);
                $given = $giveBack;
            }
        };
        if (!$this->onPanel($subscription, $actor, fn(): bool => $this->provisioning->delete($subscription, $leavePanel, kept: $kept, removed: $removed))) {
            if ($refused !== null) {
                throw $refused;
            }
            self::unlessOpen(self::orderHolding($subscription, Order::OPEN));

            return;
        }
        if ($given !== null) {
            $this->logger->info('Gave {amount} back to the wallet of user {user} with the delete of subscription {id} ({name}), by {actor}', [
                'amount' => $given,
                'user' => $subscription->user_id,
                'id' => $subscription->id,
                'name' => $subscription->remote_name,
                'actor' => $actor->label(),
            ]);
        }
        if (($running && $refunded === null) || $given !== null) {
            $this->notifier->serviceDeleted($subscription, $note, $given);
        }
        if ($subscription->isMetered()) {
            $this->rollup->closeFor($subscription->user);
        }
    }

    /**
     * «🗑 حذف سرویس»: the customer deletes a service of their own — only one the wallet pays as it is used; any other is
     * support's to delete —, from the bot, the website or the mini app: its client off its panel and its row gone. A panel
     * that does not answer the read of its last usage keeps it, metered still. Refused while an order of it is not finished
     * with — asked under the row's lock before its panel is, and again as the row is removed —, and as gone for one no
     * longer theirs. The report group hears it; the customer is answered where they did it, nothing sent. Counted per
     * customer once past the refusals it can see first: CUSTOMER_DELETES per CUSTOMER_DELETE_WINDOW — one refused at its
     * panel (out of reach, busy, an order opened meanwhile) is given back, so only a delete made, or one whose panel took
     * it, counts.
     *
     * @throws ValidationException 422 on `status`: not metered (MeteredGates::NOT_DELETABLE), an order of it open
     *                             (MeteredGates::DELETE_OPEN_ORDER), or its panel in its backoff or not answering the
     *                             read of its last usage (MeteredGates::PANEL_DOWN_CUSTOMER)
     * @throws PanelFailedException 502 its panel failed the delete itself (MeteredGates::PANEL_DOWN_CUSTOMER), or gave no
     *                              answer and may have made it (MeteredGates::DELETE_UNSURE_CUSTOMER)
     * @throws ServiceBusyException 409 another change of it under way
     * @throws TooManyAttemptsException 429
     * @throws ModelNotFoundException 404: gone, or no longer theirs
     */
    public function deleteOwn(Subscription $subscription, User $customer): void
    {
        if ((int) $subscription->user_id !== $customer->id) {
            throw (new ModelNotFoundException())->setModel(Subscription::class, [$subscription->id]);
        }
        if (!$subscription->isMetered()) {
            throw ValidationException::on('status', MeteredGates::NOT_DELETABLE);
        }
        // Its panel left alone after a failure: what it used last could not be read (ProvisioningService::delete()).
        if ($subscription->status !== SubscriptionStatus::Deleted && $subscription->server->isBackingOff()) {
            throw ValidationException::on('status', MeteredGates::PANEL_DOWN_CUSTOMER);
        }
        // Theirs still, and no order of it open, before its panel is asked.
        [$owner, $open] = $this->db->transaction(static fn(): array => [
            $subscription->newModelQuery()->whereKey($subscription->id)->lockForUpdate()->value('user_id'),
            self::orderHolding($subscription, Order::OPEN),
        ]);
        if ($owner === null || (int) $owner !== $customer->id) {
            throw (new ModelNotFoundException())->setModel(Subscription::class, [$subscription->id]);
        }
        if ($open !== null) {
            throw ValidationException::on('status', MeteredGates::DELETE_OPEN_ORDER);
        }
        $limit = 'subscriptions|delete|' . $customer->id;
        $this->limiter->enforce([[$limit, self::CUSTOMER_DELETES, self::CUSTOMER_DELETE_WINDOW]], self::TOO_MANY_DELETES);

        $actor = Actor::customer($customer);
        [$handedOn, $ordered] = [false, false];
        // Under the row's lock as it is removed: an order opened meanwhile, or the service no longer theirs, keeps it —
        // which of the two is what its customer is told, whatever became of that order since. Their account merged into
        // another meanwhile, it is theirs still.
        $kept = static function (Subscription $held) use ($customer, &$handedOn, &$ordered): bool {
            $handedOn = (int) $held->user_id !== $customer->id && AccountMerge::survivorOf($customer->id)?->id !== (int) $held->user_id;
            $ordered = !$handedOn && self::orderHolding($held, Order::OPEN) !== null;

            return $handedOn || $ordered;
        };
        $removed = fn(Subscription $gone) => $this->reports->serviceDeleted($gone, $actor, null, null, false);
        try {
            $deleted = $this->provisioning->delete($subscription, kept: $kept, removed: $removed);
        } catch (ProviderException $e) {
            $this->limiter->release($limit);
            $this->logger->warning('Subscription {id} ({name}) was not deleted for its customer: its panel {server} failed: {message}', ['id' => $subscription->id, 'name' => $subscription->remote_name, 'server' => $subscription->server->name, 'message' => $e->getMessage()]);

            throw new PanelFailedException($e instanceof ChangeUnsureException ? MeteredGates::DELETE_UNSURE_CUSTOMER : MeteredGates::PANEL_DOWN_CUSTOMER, $e);
        } catch (ValidationException $e) {
            $this->limiter->release($limit);
            // Its panel did not answer the read of its last usage: in the customer's words.
            throw ($e->errors()['status'] ?? null) === [MeteredGates::PANEL_DOWN] ? ValidationException::on('status', MeteredGates::PANEL_DOWN_CUSTOMER) : $e;
        } catch (ServiceBusyException|ModelNotFoundException $e) {
            $this->limiter->release($limit);

            throw $e;
        }
        if (!$deleted) {
            $this->limiter->release($limit);
            if ($handedOn) {
                throw (new ModelNotFoundException())->setModel(Subscription::class, [$subscription->id]);
            }
            if ($ordered) {
                throw ValidationException::on('status', MeteredGates::DELETE_OPEN_ORDER);
            }

            // Its row went another way in the same moment, which gathers their charges: gone, as they asked.
            return;
        }
        $this->logger->info('Subscription {id} ({name}) deleted by its customer, user {user}', ['id' => $subscription->id, 'name' => $subscription->remote_name, 'user' => $subscription->user_id]);
        $this->rollup->closeFor($subscription->user);
    }

    /**
     * Why `$giveBack` may not go back by `$quote` — nothing paid, the service ended, the quote is not the one the admin saw
     * (`$fingerprint`: QUOTE_STALE, or QUOTE_CHANGED when found `$removing`, under the row lock), or more than was paid —,
     * or why the service may not go with nothing given back (`$giveBack` null: DELETE_STALE), under `refund_amount`; null
     * when it may.
     */
    private static function refusal(?string $giveBack, string $fingerprint, RefundQuote $quote, bool $removing = false): ?ValidationException
    {
        $words = match (true) {
            $giveBack === null => $quote->seenAs($fingerprint) ? null : sprintf(self::DELETE_STALE, Money::format($quote->paid), Money::format($quote->amount)),
            !$quote->hasPaid() => self::NOTHING_PAID,
            $quote->ended() => self::ENDED,
            !$quote->seenAs($fingerprint) => sprintf($removing ? self::QUOTE_CHANGED : self::QUOTE_STALE, Money::format($quote->paid), Money::format($quote->amount)),
            Money::compare($giveBack, $quote->paid) > 0 => sprintf(self::ABOVE_PAID, Money::format($quote->paid)),
            default => null,
        };

        return $words !== null ? ValidationException::on('refund_amount', $words) : null;
    }

    /**
     * Refuse the delete while the order `$open` (its number) is not finished with.
     *
     * @throws ValidationException 422 on `status`
     */
    private static function unlessOpen(?int $open): void
    {
        if ($open !== null) {
            throw ValidationException::on('status', sprintf(self::OPEN_ORDER, $open));
        }
    }

    /**
     * Take back what a refunded renewal or extra gave the service (ProvisioningService::undo(), once), under the
     * panel-work limit; a panel that fails it is a 502 worded for the reader. False when nothing was taken back: nothing
     * of it left on the service, or its panel no longer has the client.
     *
     * @throws PanelFailedException|ServiceBusyException|TooManyAttemptsException
     * @throws ServiceChangedHandsException when it was handed to another customer meanwhile
     * @throws ModelNotFoundException when the service is gone meanwhile
     */
    public function takeBack(Order $order, Subscription $subscription, Actor $actor): bool
    {
        $this->panelWork($subscription, $actor);

        return $this->onPanel($subscription, $actor, fn(): bool => $this->provisioning->undo($order, $subscription));
    }

    /**
     * What the modal may do with the service right now, by its state:
     * - sync: anything whose client the panel still had last time;
     * - extend: an active one (running, or waiting for its first connection) that can take days (it ends some day) or
     *   traffic (it has a quota) — on a server selling fixed packages, days alone, where its panel adds them —, and that
     *   the wallet does not pay as it is used;
     * - disable: an active one — one frozen with its server is off already;
     * - move: an active or a frozen one, on a server selling no fixed packages;
     * - enable: one switched off here, while its server's services are not frozen — an ended one needs a renewal, not a
     *   switch;
     * - transfer: one that may change hands (ServiceTransfers::transferable(): no free test, its client still on its panel);
     * - delete: anything, including one whose client is gone from the panel — while no order of it is open (delete(),
     *   openOrderOf()).
     *
     * @return array<string, bool> By SubscriptionAction value
     */
    public function allowed(Subscription $subscription): array
    {
        $panel = $this->providers->capabilities($subscription->server);
        $actions = [];
        foreach (SubscriptionAction::cases() as $action) {
            $actions[$action->value] = self::may($subscription, $action, $panel);
        }

        return $actions;
    }

    /** Whether the service's state, on a panel that can do what `$panel` says, allows `$action` now (allowed()). */
    private static function may(Subscription $subscription, SubscriptionAction $action, Capabilities $panel): bool
    {
        return match ($action) {
            SubscriptionAction::Sync => $subscription->status !== SubscriptionStatus::Deleted,
            SubscriptionAction::Extend => $subscription->isInForce() && !$subscription->isMetered() && ($panel->packages
                ? $panel->addDays && $subscription->hasTerm()
                : $subscription->hasTerm() || $subscription->traffic_limit_bytes > 0),
            SubscriptionAction::Disable => $subscription->isActive(),
            SubscriptionAction::Move => $subscription->isInForce() && !$panel->packages,
            SubscriptionAction::Enable => $subscription->status === SubscriptionStatus::Disabled && !$subscription->server->isFrozen(),
            SubscriptionAction::Transfer => ServiceTransfers::transferable($subscription),
            SubscriptionAction::Delete => self::openOrderOf($subscription) === null,
        };
    }

    /**
     * `$services` each read with the number of its order that holds it from being deleted (orderHolding() of Order::OPEN),
     * in the same query: a page of them asks nothing more for openOrderOf().
     *
     * @param Builder<Subscription> $services
     * @return Builder<Subscription>
     */
    public static function withOpenOrder(Builder $services): Builder
    {
        return $services->addSelect([self::OPEN_ORDER_COLUMN => Order::query()
            ->select('id')
            ->whereColumn('orders.subscription_id', 'subscriptions.id')
            ->whereIn('status', Order::OPEN)
            ->orderBy('id')
            ->limit(1)]);
    }

    /**
     * The number of the service's open order (Order::OPEN, the first by id) — as withOpenOrder() read it, or asked now —;
     * null for none.
     */
    public static function openOrderOf(Subscription $subscription): ?int
    {
        if (!array_key_exists(self::OPEN_ORDER_COLUMN, $subscription->getAttributes())) {
            return self::orderHolding($subscription, Order::OPEN);
        }
        $id = $subscription->getAttribute(self::OPEN_ORDER_COLUMN);

        return $id !== null ? (int) $id : null;
    }

    /**
     * Switch the client off or on; the customer is notified only when this call made the switch (not when another tab just
     * did).
     *
     * @throws ActorRefusedException|ValidationException|PanelFailedException|ServiceBusyException|TooManyAttemptsException
     */
    private function switchClient(Subscription $subscription, Actor $actor, bool $enabled, ?string $note = null): void
    {
        self::notTheirOwn($subscription, $actor);
        $this->allow($subscription, $enabled ? SubscriptionAction::Enable : SubscriptionAction::Disable);
        $this->panelWork($subscription, $actor);
        if (!$this->onPanel($subscription, $actor, fn(): bool => $this->provisioning->setEnabled($subscription, $enabled))) {
            return;
        }
        if ($enabled) {
            $this->notifier->serviceEnabled($subscription, wallet: $this->offForWallet($subscription));
        } else {
            $this->notifier->serviceDisabled($subscription, $note);
        }
    }

    /**
     * Whether the service, metered, is off for its customer's wallet, a top-up away, by its shop's rules: whose it is once
     * its panel took the switch (Subscription::belongsNow()).
     */
    private function offForWallet(Subscription $subscription): bool
    {
        return $subscription->isMetered() && $subscription->belongsNow()
            && CurrentBot::run($subscription->shop(), fn(): bool => $this->metering->stateOf($subscription, $subscription->user->spendable()) === MeterState::OffForBalance);
    }

    /**
     * Refuse the action unless the service's state allows it, worded by that state (most often changed elsewhere a moment
     * ago: switched off, ended, gone from its panel) — or by its server's selling fixed packages.
     *
     * @throws ValidationException 422 on `status`
     */
    private function allow(Subscription $subscription, SubscriptionAction $action): void
    {
        $panel = $this->providers->capabilities($subscription->server);
        if (self::may($subscription, $action, $panel)) {
            return;
        }

        throw ValidationException::on('status', match (true) {
            $subscription->status === SubscriptionStatus::Deleted => 'کلاینت این سرویس دیگر روی پنل نیست؛ فقط می‌شود حذفش کرد.',
            $subscription->status === SubscriptionStatus::Expired => 'این سرویس منقضی شده است و تمدید لازم دارد.',
            $action === SubscriptionAction::Extend && $subscription->isMetered() => MeteredGates::EXTEND,
            $subscription->isFrozen() && $action === SubscriptionAction::Extend => self::NO_LIMITS,
            $subscription->isFrozen() => self::FROZEN,
            $action === SubscriptionAction::Enable && $subscription->status === SubscriptionStatus::Disabled => self::SERVER_FROZEN,
            $subscription->isActive() && $panel->packages && $action === SubscriptionAction::Move => self::PACKAGE_MOVE_FROM,
            $subscription->isActive() && $panel->packages && $action === SubscriptionAction::Extend => $panel->addDays
                ? self::NO_END
                : self::PACKAGE_EXTEND,
            $subscription->isActive() => $action === SubscriptionAction::Enable
                ? 'این سرویس فعال است.'
                : self::NO_LIMITS,
            default => 'این سرویس غیرفعال شده است' . match ($action) {
                SubscriptionAction::Move => '؛ فقط سرویس فعال به سرور دیگری منتقل می‌شود.',
                SubscriptionAction::Extend => '؛ زمان و حجم فقط به سرویس فعال اضافه می‌شود.',
                default => '.',
            },
        });
    }

    /**
     * Whether a move the target refused was refused for the target as it stands now, so for every service: deleted,
     * selling fixed packages, not ready (ServerReadiness), or with no inbound left on (one on but not marked for sale
     * may still be some plan's own: PlanServer::sellableInbounds()). Else it was for what the service itself needs.
     */
    private function aboutTarget(Server $target): bool
    {
        $now = Server::query()->find($target->id);

        return $now === null
            || $this->providers->sellsPackages($now)
            || $this->readiness->problem($now) !== null
            || ($this->providers->capabilities($now)->inbounds && !$now->inbounds()->where('enabled', true)->exists());
    }

    /**
     * The orders not finished with (Order::OPEN) that renew a service by a package with a traffic limit, any shop's: once
     * delivered — a receipt approved, a failed one tried again — each puts a limit on its service, so meanwhile the
     * service goes to no server whose panel holds none (move(), ServerMigrations). One a previous owner left is not among
     * them: it is never delivered while the service is another's (Order::serviceChangedHands()).
     *
     * @return Builder<Order>
     */
    public static function limitedRenewals(): Builder
    {
        return Order::query()->withoutGlobalScope(CurrentBot::SCOPE)
            ->where('type', OrderType::Renewal->value)
            ->whereIn('status', Order::OPEN)
            ->whereHas('subscription', static fn(Builder $service) => $service->withoutGlobalScope(CurrentBot::SCOPE)->whereColumn('subscriptions.user_id', 'orders.user_id'))
            ->where(static fn(Builder $gives) => $gives
                ->whereIn('plan_id', Plan::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('traffic_gb', '>', 0)->select('id'))
                ->orWhere(static fn(Builder $built) => $built->whereNull('plan_id')->where('traffic_bytes', '>', 0)));
    }

    /**
     * Why the service does not go to `$target` for a traffic limit its panel would not hold it to (Capabilities::$quota):
     * limitRefusal(); null when it may — always on the server it is on already, where a move cut short makes it anew.
     */
    public function unheld(Subscription $subscription, Server $target): ?string
    {
        return $target->id === (int) $subscription->server_id || $this->providers->holdsQuota($target) ? null : self::limitRefusal($subscription);
    }

    /**
     * Why the service lives on no server whose panel holds no traffic limit: it has one, or an order of it brings one
     * (limitedRenewals()), by its number; null when neither — a metered one never has.
     */
    public static function limitRefusal(Subscription $subscription): ?string
    {
        if ($subscription->isMetered()) {
            return null;
        }
        if ($subscription->traffic_limit_bytes > 0) {
            return ServerSelector::NO_QUOTA_MOVE;
        }
        $order = self::limitedRenewals()->where('subscription_id', $subscription->id)->min('id');

        return $order === null ? null : sprintf(self::NO_QUOTA_OPEN_RENEWAL, (int) $order);
    }

    /**
     * The number of the service's first order (by id) in `$statuses`, `$except` aside — one that holds the service from
     * being removed (delete(), a refund's removal: RefundedDeliveries) —; null for none.
     *
     * @param list<string> $statuses OrderStatus values
     */
    public static function orderHolding(Subscription $subscription, array $statuses, ?Order $except = null): ?int
    {
        $orders = Order::query()->where('subscription_id', $subscription->id)->whereIn('status', $statuses);
        if ($except !== null) {
            $orders->whereKeyNot($except->id);
        }
        $id = $orders->orderBy('id')->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Refuse a shop admin (who is also a customer) changing their own service: another admin or a panel decides that.
     * Reading its panel again decides nothing, so sync() does not ask.
     *
     * @throws ActorRefusedException
     */
    private static function notTheirOwn(Subscription $subscription, Actor $actor): void
    {
        if ($actor->is($subscription->user_id)) {
            throw ActorRefusedException::ownService();
        }
    }

    /**
     * Refuse days for a service that never ends, or more than end it by the last day the shop keeps
     * (ServiceTerms::daysLeft()), and traffic for an unlimited one, each under its field — and on a server selling fixed
     * packages, traffic, and days where its panel adds none.
     *
     * @throws ValidationException
     */
    private function fits(Subscription $subscription, Gift $gift): void
    {
        $panel = $this->providers->capabilities($subscription->server);
        $errors = [];
        if ($gift->days > 0 && $panel->packages && !$panel->addDays) {
            $errors['days'][] = self::PACKAGE_DAYS;
        } elseif ($gift->days > 0 && !$subscription->hasTerm()) {
            $errors['days'][] = self::NO_END;
        } elseif ($gift->days > 0 && ServiceTerms::daysLeft($subscription) < $gift->days) {
            $errors['days'][] = TermTooLongException::message();
        }
        if ($gift->bytes > 0 && $panel->packages) {
            $errors['traffic_gb'][] = self::PACKAGE_TRAFFIC;
        } elseif ($gift->bytes > 0 && $subscription->traffic_limit_bytes === 0) {
            $errors['traffic_gb'][] = 'حجم این سرویس نامحدود است؛ نمی‌شود به آن حجم اضافه کرد.';
        } elseif ($gift->bytes > 0 && !$panel->quota) {
            $errors['traffic_gb'][] = self::NO_QUOTA_TRAFFIC;
        }
        ValidationException::ifAny($errors);
    }

    /**
     * Whether the service's client may be left on its panel (a move or delete that does not contact it): the owner's call
     * in the main shop; otherwise only while that panel is in backoff (the screen's first, failed try records that). A
     * client left on a panel that answers would be a second working service nobody paid for.
     *
     * @param 'leave_previous'|'status' $field where the refusal is said: a move's under its own field, since it holds for
     *                                         every service of that server (move()); a delete's with the service's state
     * @throws ValidationException 422 on `$field`
     */
    private function mayLeave(Subscription $subscription, Actor $actor, string $field): void
    {
        if (self::ownersOwnShop($subscription, $actor) || $subscription->server->isBackingOff()) {
            return;
        }

        throw ValidationException::on($field, sprintf(self::LEAVE_REFUSED, $subscription->server->name));
    }

    /**
     * Count one more panel operation against the shop's limit (PANEL_WORK per PANEL_WORK_WINDOW); the owner in the main
     * shop is not counted.
     *
     * @throws TooManyAttemptsException 429 with the wait
     */
    private function panelWork(Subscription $subscription, Actor $actor): void
    {
        if (self::ownersOwnShop($subscription, $actor)) {
            return;
        }

        $this->limiter->enforce([['subscriptions|panel|' . $subscription->shop()->id, self::PANEL_WORK, self::PANEL_WORK_WINDOW]], self::TOO_MUCH_PANEL_WORK);
    }

    /**
     * Run one operation's panel work; a panel that fails it is a 502 worded for the reader (panelWords()) — with
     * MAYBE_DONE after it for a switch or a delete nobody can say of whether the panel made it.
     *
     * @template T
     * @param \Closure(): T $work
     * @param-immediately-invoked-callable $work
     * @return T
     * @throws PanelFailedException
     */
    private function onPanel(Subscription $subscription, Actor $actor, \Closure $work): mixed
    {
        try {
            return $work();
        } catch (ChangeUnsureException $e) {
            throw new PanelFailedException("پنل «{$subscription->server->name}»: " . self::panelWords($actor, $e->why) . ' ' . self::MAYBE_DONE, $e);
        } catch (ProviderException $e) {
            throw new PanelFailedException("پنل «{$subscription->server->name}»: " . self::panelWords($actor, $e), $e);
        }
    }

    /**
     * A panel's failure for whoever asked: the owner, who runs the servers, gets the diagnosis (whichever shop is open);
     * an agent or a website admin gets the summary — never the panel's address or answers.
     */
    private static function panelWords(Actor $actor, ProviderException $e): string
    {
        return $actor->isOwner() ? ProviderErrorPresenter::describe($e) : ProviderErrorPresenter::summary($e);
    }

    /** The owner working in the main shop: the limits and the leave rule for everyone else do not apply. */
    private static function ownersOwnShop(Subscription $subscription, Actor $actor): bool
    {
        return $subscription->shop()->isMain() && !$actor->isStaff();
    }
}
