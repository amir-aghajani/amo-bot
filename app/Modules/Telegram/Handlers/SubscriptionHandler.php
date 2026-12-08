<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Core\Exceptions\DomainRuleException;
use App\Core\Exceptions\ValidationException;
use App\Modules\Orders\Services\Pricing;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\AutoRenewUnavailableException;
use App\Modules\Subscriptions\Exceptions\ServiceNotReadException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\AutoRenewal;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\RenewalSettings;
use App\Modules\Subscriptions\Services\ServiceConfigs;
use App\Modules\Subscriptions\Services\ServiceTransfers;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Handler;
use App\Modules\Telegram\Keyboard\Buttons;
use App\Modules\Telegram\Keyboard\InlineKeyboard;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\Html;
use App\Modules\Telegram\Update\CallbackData;
use App\Support\Money;
use App\Support\Persian;
use Psr\Log\LoggerInterface;

/**
 * One of the customer's services, opened from «سرویس‌های من»:
 *   sub:{id}            → the service as its panel sees it now (the row's last numbers, flagged, when the panel is out
 *                         of reach), with the username and password to copy while its server hands them over
 *   sub:{id}:refresh    → the same from the panel only: out of reach, a popup says so and the screen stays
 *   sub:{id}:link       → «لینک اشتراک»: the kept link (QR card or text) in place of the screen, no panel asked
 *   sub:{id}:configs    → «📄 کانفیگ‌ها», for a server delivering configs: the kept configs in place of the screen —
 *                         read from the panel once when none are kept (ServiceConfigs::refresh())
 *   sub:{id}:qr         → «کد QR کانفیگ‌ها», under a configs message: a QR card of each config, in the chat
 *   sub:{id}:rotate     → «تغییر لینک» asks first; `rotate:yes` claims that confirmation once, so a second tap
 *                         cannot kill the link just delivered
 *   sub:{id}:autorenew:{on|off} → «تمدید خودکار» set to what the button says (a button drawn before it said, without
 *                         one, flips it); only the buttons are redrawn
 *   sub:{id}:renew      → the renewal's checkout, or the plans to pick for one without a plan (RenewalHandler)
 *   sub:{id}:report     → «ارسال گزارش اختلال»: a support ticket about the service (TicketHandler::report())
 * «🔁 انتقال سرویس», while the shop lets customers hand a service on, is ServiceTransferHandler's.
 * Showing the screen leaves whatever step the chat was at, so nothing typed next is taken as an old step's answer.
 */
final class SubscriptionHandler implements Handler
{
    public const PREFIX = 'sub:';

    /** «کد QR کانفیگ‌ها»'s action: `sub:{id}:qr` (ServiceCard draws the button under a configs message). */
    public const QR = 'qr';

    /** «📄 کانفیگ‌ها»'s action: `sub:{id}:configs`. */
    private const CONFIGS = 'configs';

    /** The conversation's state while «تغییر لینک» waits for its confirmation, the service's id after it. */
    private const ROTATING = 'sub.rotate.';

    /** What a «تمدید خودکار» button sets the switch to: `sub:{id}:autorenew:{on|off}`. */
    private const ON = 'on';
    private const OFF = 'off';

    public function __construct(
        private readonly ProvisioningService $provisioning,
        private readonly RenewalHandler $renewal,
        private readonly TicketHandler $tickets,
        private readonly AutoRenewal $autoRenewal,
        private readonly RenewalSettings $renewalSettings,
        private readonly ExtrasHandler $extras,
        private readonly ServiceTransferHandler $transfer,
        private readonly Pricing $pricing,
        private readonly ServiceCard $card,
        private readonly ServiceConfigs $configs,
        private readonly CustomerServices $services,
        private readonly Buttons $buttons,
        private readonly BotTexts $texts,
        private readonly LoggerInterface $logger,
    ) {}

    /** The service's screen; `$action` one of its buttons (refresh, link, rotate…). */
    public static function serviceCallback(int $subscriptionId, string ...$action): string
    {
        return CallbackData::build(self::PREFIX, $subscriptionId, ...$action);
    }

    /** The «تمدید خودکار» button that sets the service's switch `$on`. */
    public static function autoRenewCallback(int $subscriptionId, bool $on): string
    {
        return self::serviceCallback($subscriptionId, 'autorenew', $on ? self::ON : self::OFF);
    }

    public function handle(Context $ctx): void
    {
        $args = $ctx->update->callbackArgs(self::PREFIX) ?? [];
        $action = $args[1] ?? 'show';

        $subscription = CustomerServices::of($ctx->user)->find((int) ($args[0] ?? 0));
        if ($subscription === null) {
            $this->notFound($ctx);

            return;
        }

        match (true) {
            $action === 'refresh' => $this->show($ctx, $subscription, refresh: true),
            $action === 'rotate' && ($args[2] ?? null) === 'yes' => $this->rotate($ctx, $subscription),
            $action === 'rotate' => $this->confirmRotate($ctx, $subscription),
            $action === 'link' => $this->link($ctx, $subscription),
            $action === self::CONFIGS => $this->configs($ctx, $subscription),
            $action === self::QR => $this->qrCards($ctx, $subscription),
            $action === 'autorenew' => $this->setAutoRenew($ctx, $subscription, match ($args[2] ?? null) {
                self::ON => true,
                self::OFF => false,
                default => !$subscription->auto_renew,
            }),
            $action === 'renew' => $this->renewal->checkout($ctx, $subscription),
            $action === 'report' => $this->tickets->report($ctx, $subscription),
            default => $this->show($ctx, $subscription),
        };
    }

    /**
     * The screen, read from the panel with presence (ProvisioningService::look(), which skips a panel in backoff so the
     * customer never waits out its timeout). Unread, it shows the row's last numbers, flagged — but a `$refresh` promises
     * the panel's numbers, so then a popup says the panel was not reached and the screen stays as it was. A service the
     * panel turns out to have lost (look() marks it deleted) shows what it was with the way back alone: any other button
     * of it would find nothing.
     */
    private function show(Context $ctx, Subscription $subscription, bool $refresh = false): void
    {
        $ctx->session->clear();
        $client = null;
        $live = false;
        try {
            $client = $this->provisioning->look($subscription);
            $live = true;
        } catch (ServiceNotReadException) {
            // The row's last known numbers, flagged.
        }
        if (!$live && $refresh) {
            $ctx->answer($this->texts->get(BotText::ServiceRefreshFailed), alert: true);

            return;
        }

        $gone = $subscription->status === SubscriptionStatus::Deleted;
        $rotates = !$gone && $this->provisioning->rotates($subscription);
        if ($refresh) {
            $ctx->answer($this->texts->get(BotText::ServiceRefreshed));
        }
        $keyboard = $gone ? InlineKeyboard::make()->row($this->backToList(MenuHandler::subscriptionsCallbackFor($subscription)))->build() : $this->keyboard($subscription, $rotates);
        $ctx->edit($this->details($subscription, $client, $live, $rotates), ['reply_markup' => $keyboard]);
    }

    /**
     * «لینک اشتراک»: the kept link in place of the screen, with «بازگشت» to it — no panel asked, so it works while one is
     * down. A button drawn before the service stopped handing a link over (its server's «تحویل سرویس» changed) redraws
     * the screen.
     */
    private function link(Context $ctx, Subscription $subscription): void
    {
        if ($subscription->deliverable()->link === null) {
            $this->show($ctx, $subscription);

            return;
        }
        $this->card->show($ctx, $subscription, BotText::LinkRequested, ['reply_markup' => $this->buttons->backOnly(self::serviceCallback($subscription->id))]);
    }

    /**
     * «📄 کانفیگ‌ها»: the configs in place of the screen, with «بازگشت» to it (and their QR button) — or, none to be had,
     * that they are not available now. A button drawn before its server stopped delivering configs redraws the screen
     * (one of a service gone since is not found: handle()).
     */
    private function configs(Context $ctx, Subscription $subscription): void
    {
        if (!$subscription->deliverable()->delivery->configs()) {
            $this->show($ctx, $subscription);

            return;
        }
        $back = $this->buttons->backOnly(self::serviceCallback($subscription->id));
        $configs = $this->configsOf($subscription);
        if ($configs === null) {
            $ctx->edit($this->texts->get(BotText::ConfigsUnavailable), ['reply_markup' => $back]);

            return;
        }
        $this->card->showConfigs($ctx, $subscription, $configs, $back);
    }

    /**
     * «کد QR کانفیگ‌ها»: a QR card of each config, under the message it was tapped on — the tap answered first, as the
     * cards take a moment to draw. None to be had says so; none drawn (each too long for a code) says something went
     * wrong. A button left from before the QR card was switched off does nothing; one from before its server stopped
     * delivering configs says so in a popup — there is no later to try them in.
     */
    private function qrCards(Context $ctx, Subscription $subscription): void
    {
        $offered = $this->card->qrOffered();
        $stale = $offered && !$subscription->deliverable()->delivery->configs();
        $ctx->answer($stale ? $this->texts->get(BotText::ConfigsNotHandedOver) : null, alert: $stale);
        if (!$offered || $stale) {
            return;
        }
        $configs = $this->configsOf($subscription);
        if ($configs === null) {
            $ctx->reply($this->texts->get(BotText::ConfigsUnavailable));

            return;
        }
        if ($this->card->sendConfigQrs($ctx->chatId(), $subscription, $configs) === 0) {
            $ctx->reply($this->texts->message(BotText::Error));
        }
    }

    /**
     * The configs the customer is handed now: the row's, read from the panel once when none are kept (ServiceConfigs::
     * refresh(), which asks only while that is due); null when its server delivers none, or none could be had.
     *
     * @return non-empty-list<string>|null
     */
    private function configsOf(Subscription $subscription): ?array
    {
        if (!$subscription->deliverable()->delivery->configs() || $subscription->status === SubscriptionStatus::Deleted) {
            return null;
        }
        $configs = $subscription->deliverable()->configs ?? [];
        if ($configs === []) {
            $this->configs->refresh($subscription);
            $configs = $subscription->deliverable()->configs ?? [];
        }

        return $configs === [] ? null : $configs;
    }

    /**
     * «تمدید خودکار» set `$on`, as the button tapped says — so a second tap of it before the buttons were redrawn sets
     * the same again —: only the buttons are redrawn. Turning it on says when it renews and what the wallet pays.
     * Refused, the popup says so: the buttons are redrawn without the switch — or, the service handed to someone else
     * meanwhile, nothing of it is drawn: the screen says it was not found, as any of its buttons would.
     */
    private function setAutoRenew(Context $ctx, Subscription $subscription, bool $on): void
    {
        try {
            $this->autoRenewal->set($subscription, $on);
        } catch (AutoRenewUnavailableException) {
            $ctx->answer($this->texts->get(BotText::AutoRenewUnavailable), alert: true);
            $still = CustomerServices::of($ctx->user)->find($subscription->id);
            $still === null ? $this->notFound($ctx) : $ctx->editKeyboard($this->keyboard($still, $this->provisioning->rotates($still)));

            return;
        }

        $ctx->answer($on ? $this->texts->render(BotText::AutoRenewEnabled, [
            'renews' => Messages::autoRenews($this->renewalSettings->defaultMethod(), $this->renewalSettings->autoRenewDays()),
            'days' => Persian::digits($this->renewalSettings->autoRenewDays()),
            // The customer's renewal price: an agent's at the agent price, less the automatic discount.
            'amount' => Money::format($subscription->plan === null ? 0 : $this->pricing->renewal($ctx->user, $subscription, $subscription->plan)->amount()),
        ]) : $this->texts->get(BotText::AutoRenewDisabled), alert: $on);
        $ctx->editKeyboard($this->keyboard($subscription, $this->provisioning->rotates($subscription)));
    }

    /** «تغییر لینک» asks first; the chat waits on that one confirmation, which rotate() claims. */
    private function confirmRotate(Context $ctx, Subscription $subscription): void
    {
        if (!$subscription->isActive()) {
            $ctx->edit($this->texts->message(BotText::ServiceInactive), ['reply_markup' => $this->buttons->backOnly(self::serviceCallback($subscription->id))]);

            return;
        }

        $ctx->session->enter(self::ROTATING . $subscription->id);
        $ctx->edit($this->texts->render(BotText::ServiceRotateConfirm, ['client' => $subscription->shownAs()]), [
            'reply_markup' => $this->buttons->confirmChange($subscription->id, BotText::ServiceRotateYes, self::serviceCallback($subscription->id, 'rotate', 'yes')),
        ]);
    }

    /**
     * The confirmed change: new credentials on the panel, then the new link — or configs, the username and password, or
     * the link and them, as its server delivers (ServiceCard::deliver()) — sent like a delivery in place of the
     * confirmation. The confirmation is claimed first, so a second tap (or one after the chat moved on) changes nothing.
     * If the panel changed the link but Telegram refused the delivery, the customer gets a word and the buttons to get it
     * again (the service's screen, for the username and password).
     */
    private function rotate(Context $ctx, Subscription $subscription): void
    {
        if (!$ctx->session->claim(self::ROTATING . $subscription->id)) {
            $ctx->answer($this->texts->get(BotText::ServiceRotateExpired), alert: true);

            return;
        }
        if (!$subscription->isActive()) {
            $ctx->answer($this->texts->get(BotText::ServiceInactive), alert: true);

            return;
        }

        try {
            $this->provisioning->rotateLink($subscription);
        } catch (ProviderException | DomainRuleException $e) {
            if ($e instanceof ValidationException && ($e->errors()['status'][0] ?? null) === ServiceTransfers::MOVED_ON) {
                // Handed to another account since the screen was drawn: said so, as a renewal or an extra says it.
                $this->services->movedOn($ctx, $e);

                return;
            }
            $this->logger->warning('Could not rotate the link of subscription {id} on {server}: {message}', ['id' => $subscription->id, 'server' => $subscription->server->name, 'message' => $e->getMessage()]);
            $ctx->edit($this->texts->get(BotText::ServiceRotateFailed), ['reply_markup' => $this->buttons->backOnly(self::serviceCallback($subscription->id))]);

            return;
        }

        $ctx->answer($this->texts->get(BotText::ServiceRotated));
        $ctx->delete();
        try {
            $this->card->deliver($ctx->chatId(), $subscription, BotText::LinkRotated);
        } catch (TelegramApiException $e) {
            $this->logger->warning('Rotated the link of subscription {id} but could not send it: {message}', ['id' => $subscription->id, 'message' => $e->getMessage()]);
            // The username and password are on the service's screen: «مشاهده سرویس» opens it.
            $buttons = $this->deliveryButtons($subscription);
            if ($subscription->deliverable()->delivery->credentials()) {
                $buttons[] = InlineKeyboard::callback($this->texts->get(BotText::ReminderOpenService), self::serviceCallback($subscription->id), 'primary');
            }
            $ctx->reply($this->texts->get(BotText::ServiceRotatedUnsent), ['reply_markup' => InlineKeyboard::make()->row(...$buttons)->build()]);
        }
    }

    private function details(Subscription $subscription, ?ClientInfo $client, bool $live, bool $rotates): string
    {
        $limit = $subscription->traffic_limit_bytes;
        $used = $subscription->usedBytes();
        $remaining = $subscription->remainingBytes();

        $text = $this->texts->render(BotText::ServiceDetails, array_intersect_key($this->card->values($subscription), array_flip(['client', 'plan', 'server', 'traffic', 'expires'])) + [
            'status' => $this->status($subscription, $client),
            // With the devices bought on top («کاربر اضافه»): the screen is where the customer sees them.
            'devices' => Messages::devices($subscription->ip_limit),
            'used' => $used > 0 ? Messages::bytes($used) : $this->texts->part(BotText::ServiceUnused),
            'remaining' => $remaining === null
                ? Messages::UNLIMITED
                : Messages::bytes($remaining) . ' (' . Messages::percent($remaining, $limit) . ')',
            'last_online' => match (true) {
                $client === null => $this->texts->part(BotText::ServiceUnknown),
                $client->lastOnlineAt === null => $this->texts->part(BotText::ServiceNeverConnected),
                default => Persian::date($client->lastOnlineAt, withTime: true),
            },
            'connection' => $this->texts->part(match ($client?->online) {
                null => BotText::ServiceUnknown,
                true => BotText::ServiceOnline,
                false => BotText::ServiceOffline,
            }),
        ]);

        // The username and password the customer signs in with, while its server hands them over; the traffic that
        // expires with the current period, when the shop removes the service, the link-change hint, and the stale flag.
        $deliverable = $subscription->deliverable();

        return BotTexts::paragraphs(
            $text,
            $deliverable->delivery->credentials() && $subscription->status !== SubscriptionStatus::Deleted
                ? $this->texts->part(BotText::ServiceCredentials, ['credentials' => $this->card->credentials($deliverable->credentials)])
                : '',
            $this->card->periodNote($subscription),
            $this->card->removal($subscription),
            $rotates ? $this->texts->part(BotText::ServiceRotateHint) : '',
            $live ? '' : $this->texts->part(BotText::ServiceStale),
        );
    }

    /** The service's status word: the row's state first, then the panel's own switch. */
    private function status(Subscription $subscription, ?ClientInfo $client): Html
    {
        return $this->texts->part(match (true) {
            $subscription->status === SubscriptionStatus::Deleted => BotText::ServiceStatusDeleted,
            $subscription->status === SubscriptionStatus::Disabled => BotText::ServiceStatusDisabled,
            $subscription->isExpiredByTraffic() => BotText::ServiceStatusDepleted,
            $subscription->isExpiredByTime(), $subscription->status === SubscriptionStatus::Expired => BotText::ServiceStatusExpired,
            $client !== null && !$client->enabled => BotText::ServiceStatusDisabled,
            default => BotText::ServiceStatusActive,
        });
    }

    /**
     * The screen's buttons (Telegram lays a row out left to right, so a row's first button sits on the left): refresh;
     * renew (none for a free test; one without a plan picks it there) | what it hands over (deliveryButtons(): the link,
     * the configs — both on a row of their own, renew under them); the extras; the «تمدید خودکار» switch while offered —
     * or while it is on, to switch it off —, each button carrying what it sets (autoRenewCallback()); report | change
     * link (when the panel can); «انتقال سرویس» while offered; back to the list page the service is on.
     *
     * @return array<string, mixed>
     */
    private function keyboard(Subscription $subscription, bool $rotates): array
    {
        $id = $subscription->id;
        $report = InlineKeyboard::callback($this->texts->get(BotText::ServiceReport), self::serviceCallback($id, 'report'));
        $autoRenew = $subscription->auto_renew
            ? InlineKeyboard::callback($this->texts->get(BotText::ServiceAutoRenewOn), self::autoRenewCallback($id, false), 'success')
            : InlineKeyboard::callback($this->texts->get(BotText::ServiceAutoRenewOff), self::autoRenewCallback($id, true));
        $renew = $subscription->is_test ? [] : [InlineKeyboard::callback($this->texts->get(BotText::ServiceRenew), self::serviceCallback($id, 'renew'), 'success')];
        $delivery = $this->deliveryButtons($subscription);
        $both = count($delivery) > 1;

        return InlineKeyboard::make()
            ->row(InlineKeyboard::callback($this->texts->get(BotText::ServiceRefresh), self::serviceCallback($id, 'refresh'), 'primary'))
            ->row(...$both ? $delivery : [...$delivery, ...$renew])
            ->row(...$both ? $renew : [])
            ->row(...$this->extras->buttons($subscription))
            ->row(...$subscription->auto_renew || $this->autoRenewal->offeredFor($subscription) ? [$autoRenew] : [])
            ->row(...$rotates ? [InlineKeyboard::callback($this->texts->get(BotText::ServiceRotate), self::serviceCallback($id, 'rotate')), $report] : [$report])
            ->row(...$this->transfer->buttons($subscription))
            ->row($this->backToList(MenuHandler::subscriptionsCallbackFor($subscription)))
            ->build();
    }

    /**
     * What the service hands over, as its server delivers it (Subscription::deliverable()): «لینک اشتراک» while it has a
     * link, «📄 کانفیگ‌ها» while its server delivers configs — none kept yet included: the button reads them. On the
     * screen, and under a new link Telegram would not take.
     *
     * @return list<array<string, mixed>>
     */
    private function deliveryButtons(Subscription $subscription): array
    {
        $deliverable = $subscription->deliverable();
        $buttons = [];
        if ($deliverable->link !== null) {
            $buttons[] = InlineKeyboard::callback($this->texts->get(BotText::ServiceLink), self::serviceCallback($subscription->id, 'link'), 'primary');
        }
        if ($deliverable->delivery->configs() && $subscription->status !== SubscriptionStatus::Deleted) {
            $buttons[] = InlineKeyboard::callback($this->texts->get(BotText::ServiceConfigsButton), self::serviceCallback($subscription->id, self::CONFIGS), 'primary');
        }

        return $buttons;
    }

    /** The service is not the customer's (any more): it was not found, with the way back to the list's first page. */
    private function notFound(Context $ctx): void
    {
        $ctx->edit($this->texts->get(BotText::ServiceNotFound), ['reply_markup' => InlineKeyboard::make()->row($this->backToList(MenuHandler::subscriptionsCallback(1)))->build()]);
    }

    /** @return array<string, mixed> The red «بازگشت به لیست سرویس‌ها» button. */
    private function backToList(string $screen): array
    {
        return InlineKeyboard::callback($this->texts->get(BotText::ServiceBack), $screen, 'danger');
    }
}
