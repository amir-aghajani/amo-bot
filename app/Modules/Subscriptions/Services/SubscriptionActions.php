<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Exceptions\ValidationException;
use App\Core\Security\RateLimiter;
use App\Modules\Agency\Exceptions\TrafficShortException;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Auth\Actor;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Auth\StaffGrant;
use App\Modules\Bots\Exceptions\SellingSuspendedException;
use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Exceptions\PanelFailedException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Subscriptions\DTO\Gift;
use App\Modules\Subscriptions\DTO\RefundQuote;
use App\Modules\Subscriptions\Enums\SubscriptionAction;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\MoveException;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Exceptions\TermTooLongException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Reports\ShopReports;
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
    public const TOO_MUCH_PANEL_WORK = 'درخواست زیادی به پنل سرورها فرستاده‌اید';

    /** Why a service is not deleted while an order of it is not finished with (%d: that order's number). */
    public const OPEN_ORDER = 'سفارش #%d این سرویس هنوز تمام نشده است (در انتظار پرداخت، در حال تحویل یا تحویل ناموفق)؛ اول آن را تحویل، لغو یا بازپرداخت کنید، بعد سرویس را حذف کنید.';

    /**
     * Refusals of money given back with a delete (`refund_amount`), the paid amount for each %s — and for QUOTE_STALE and
     * QUOTE_CHANGED, what was paid now and the amount worked out now —; and of one sent without the fingerprint of the
     * quote the amount was chosen from (`refund_fingerprint`).
     */
    public const REFUND_NOT_WHOLE = 'مبلغ بازگشت به کیف پول را به تومان و عدد صحیح بنویسید.';
    public const NOTHING_PAID = 'برای دوره فعلی این سرویس پرداختی از مشتری فعلی‌اش ثبت نشده است (سرویس‌هایی که با لینک اضافه شده یا از ربات دیگر منتقل شده‌اند، هدیه یا خرید صاحب قبلی)؛ چیزی به کیف پول برنمی‌گردد.';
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
     * @param array<string, mixed> $input {days, traffic_gb, note?, notify?}
     * @throws ActorRefusedException 403 a shop admin's own service
     * @throws ValidationException|PanelFailedException|ServiceBusyException|TooManyAttemptsException
     */
    public function extend(Subscription $subscription, Actor $actor, array $input): void
    {
        self::notTheirOwn($subscription, $actor);
        $this->allow($subscription, SubscriptionAction::Extend);
        // An agent's shop whose selling is suspended gives nothing from its pool by hand either — but the owner may.
        if (!$actor->isOwner() && !$subscription->shop()->sells()) {
            throw ValidationException::on('status', SellingSuspendedException::STAFF);
        }
        $gift = Gift::fromInput($input, 'note');
        $this->fits($subscription, $gift);
        $this->panelWork($subscription, $actor);

        $give = fn() => $this->onPanel($subscription, $actor, function () use ($subscription, $gift): void {
            // The grant adds to what the panel says right now, so the service must still take it after the read.
            $client = $this->provisioning->inspect($subscription);
            $this->allow($subscription, SubscriptionAction::Extend);
            // grant() sends the client switched on: one switched off on the panel itself is left alone.
            if ($client?->enabled !== true) {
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
        if ($subscription->shop()->isMain() || $gift->bytes === 0) {
            $give();
        } else {
            try {
                $this->pool->extending($subscription, $actor, $gift->bytes, $give);
            } catch (TrafficShortException $e) {
                throw ValidationException::on('traffic_gb', $e->getMessage());
            }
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
     * target hands over (its link, its configs). A refusal under `server_id` is about the target (no service can go there, so a batch stops); one under
     * `status` is about this service alone (a batch moves on) — except LEAVE_REFUSED, which is about the previous server.
     * Neither server may sell fixed packages: a package is the panel's to make, never carried over.
     *
     * @param bool $leavePrevious do not contact the previous server (out of reach): its client stays there, written down
     *                            to be removed once that panel answers (ProvisioningService::move())
     * @throws ActorRefusedException 403 a shop admin's own service (a client left behind would be a second one)
     * @throws ValidationException|NoServerAvailableException|MoveException|ServiceBusyException|TooManyAttemptsException
     */
    public function move(Subscription $subscription, Actor $actor, ?int $serverId, bool $leavePrevious): void
    {
        self::notTheirOwn($subscription, $actor);
        $this->allow($subscription, SubscriptionAction::Move);
        if ($leavePrevious) {
            $this->mayLeave($subscription, $actor);
        }
        $target = Server::query()->find($serverId ?? 0) ?? throw ValidationException::on('server_id', 'سرور مقصد را انتخاب کنید.');
        if ($this->providers->sellsPackages($target)) {
            throw ValidationException::on('server_id', sprintf('«%s»: %s', $target->name, self::PACKAGE_MOVE_TO));
        }
        // A server the owner keeps from the service's shop takes none of its staff's moves; the owner's own may go there.
        if (!$actor->isOwner() && $subscription->shop()->hidesServer($target->id)) {
            throw ValidationException::on('server_id', sprintf('«%s»: %s', $target->name, ServerSelector::HIDDEN_SERVER));
        }

        $this->panelWork($subscription, $actor);
        try {
            $this->provisioning->move($subscription, $target, $leavePrevious);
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
     * logged with the amount and who gave it. In full: docs/Internals-Commerce.md, «Payments».
     *
     * @param bool $leavePanel do not contact the panel (out of reach): the row goes and the client stays on the panel
     *                         for the admin to remove
     * @param Order|null $refunded the purchase whose refund takes the service back (RefundedDeliveries)
     * @param numeric-string|null $giveBack what to give back to the customer's wallet; null or 0 for nothing
     * @param string|null $fingerprint the fingerprint of the quote the amount was chosen from (`refund_fingerprint`,
     *                                 RefundQuotes::FINGERPRINT); asked with any `$giveBack` above 0
     * @throws ActorRefusedException 403 a shop admin's own service; money given back without `refunds`
     * @throws ValidationException 422 on `status` (OPEN_ORDER), on `leave_panel`, on `refund_amount`, on `refund_fingerprint`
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
        // A quote's fingerprint as RefundQuotes makes it — a button's data that is anything else is no quote's.
        if ($giveBack !== null && preg_match(RefundQuotes::FINGERPRINT, $fingerprint ?? '') !== 1) {
            throw ValidationException::on('refund_fingerprint', self::QUOTE_UNSEEN);
        }
        self::unlessOpen($this->db->transaction(static function () use ($subscription): ?int {
            $subscription->newModelQuery()->whereKey($subscription->id)->lockForUpdate()->value('id');

            return self::orderHolding($subscription, Order::OPEN);
        }));
        if ($giveBack !== null) {
            $refusal = self::refusal($giveBack, (string) $fingerprint, $this->quotes->quote($subscription));
            if ($refusal !== null) {
                throw $refusal;
            }
        }
        if ($leavePanel) {
            $this->mayLeave($subscription, $actor);
        }
        $this->panelWork($subscription, $actor);
        $running = $subscription->isActive();
        // A client the panel had lost already is left nowhere.
        $leftOnPanel = $leavePanel && $subscription->status !== SubscriptionStatus::Deleted;
        [$quote, $refused, $given] = [null, null, null];
        $kept = function (Subscription $held) use ($giveBack, $fingerprint, &$quote, &$refused): bool {
            if (self::orderHolding($held, Order::OPEN) !== null) {
                return true;
            }
            if ($giveBack === null) {
                return false;
            }
            // Worked out again under the lock, its orders still the service's: what is counted may have changed.
            $quote = $this->quotes->held($held);
            $refused = self::refusal($giveBack, (string) $fingerprint, $quote, removing: true);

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
    }

    /**
     * Why `$giveBack` may not go back by `$quote` — nothing paid, the service ended, the quote is not the one the admin saw
     * (`$fingerprint`: QUOTE_STALE, or QUOTE_CHANGED when found `$removing`, under the row lock), or more than was paid —,
     * under `refund_amount`; null when it may.
     */
    private static function refusal(string $giveBack, string $fingerprint, RefundQuote $quote, bool $removing = false): ?ValidationException
    {
        $words = match (true) {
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
     *   traffic (it has a quota) — on a server selling fixed packages, days alone, where its panel adds them;
     * - disable: an active one;
     * - move: an active one, on a server selling no fixed packages;
     * - enable: one switched off here — an ended one needs a renewal, not a switch;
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
            SubscriptionAction::Extend => $subscription->isActive() && ($panel->packages
                ? $panel->addDays && $subscription->hasTerm()
                : $subscription->hasTerm() || $subscription->traffic_limit_bytes > 0),
            SubscriptionAction::Disable => $subscription->isActive(),
            SubscriptionAction::Move => $subscription->isActive() && !$panel->packages,
            SubscriptionAction::Enable => $subscription->status === SubscriptionStatus::Disabled,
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
        $enabled ? $this->notifier->serviceEnabled($subscription) : $this->notifier->serviceDisabled($subscription, $note);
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
            $subscription->isActive() && $panel->packages && $action === SubscriptionAction::Move => self::PACKAGE_MOVE_FROM,
            $subscription->isActive() && $panel->packages && $action === SubscriptionAction::Extend => $panel->addDays
                ? 'این سرویس تاریخ پایان ندارد؛ روزی به آن اضافه نمی‌شود.'
                : self::PACKAGE_EXTEND,
            $subscription->isActive() => $action === SubscriptionAction::Enable
                ? 'این سرویس فعال است.'
                : 'این سرویس نه تاریخ پایان دارد نه سقف حجم؛ چیزی به آن اضافه نمی‌شود.',
            default => 'این سرویس غیرفعال شده است' . match ($action) {
                SubscriptionAction::Move => '؛ فقط سرویس فعال به سرور دیگری منتقل می‌شود.',
                SubscriptionAction::Extend => '؛ زمان و حجم فقط به سرویس فعال اضافه می‌شود.',
                default => '.',
            },
        });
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
            $errors['days'][] = 'این سرویس تاریخ پایان ندارد؛ روزی به آن اضافه نمی‌شود.';
        } elseif ($gift->days > 0 && ServiceTerms::daysLeft($subscription) < $gift->days) {
            $errors['days'][] = TermTooLongException::message();
        }
        if ($gift->bytes > 0 && $panel->packages) {
            $errors['traffic_gb'][] = self::PACKAGE_TRAFFIC;
        } elseif ($gift->bytes > 0 && $subscription->traffic_limit_bytes === 0) {
            $errors['traffic_gb'][] = 'حجم این سرویس نامحدود است؛ حجمی به آن اضافه نمی‌شود.';
        }
        ValidationException::ifAny($errors);
    }

    /**
     * Whether the service's client may be left on its panel (a move or delete that does not contact it): the owner's call
     * in the main shop; otherwise only while that panel is in backoff (the screen's first, failed try records that). A
     * client left on a panel that answers would be a second working service nobody paid for.
     *
     * @throws ValidationException 422 on `status`
     */
    private function mayLeave(Subscription $subscription, Actor $actor): void
    {
        if (self::ownersOwnShop($subscription, $actor) || $subscription->server->isBackingOff()) {
            return;
        }

        throw ValidationException::on('status', sprintf(self::LEAVE_REFUSED, $subscription->server->name));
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
     * Run one operation's panel work; a panel that fails it is a 502 worded for the reader (panelWords()).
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
