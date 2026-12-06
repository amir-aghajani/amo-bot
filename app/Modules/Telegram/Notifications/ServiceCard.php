<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Notifications;

use App\Modules\Orders\Enums\OrderFailure;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\RenewalSettings;
use App\Modules\Subscriptions\Services\ServiceCleanup;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Api\Limits;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\BotSettings;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Qr\QrCard;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\Html;
use App\Modules\Telegram\Texts\PremiumText;
use App\Modules\Telegram\Texts\TelegramHtml;
use App\Support\Persian;
use Psr\Log\LoggerInterface;

/**
 * A service as the bot shows it: the values every service text is filled with, and the QR card of its link with the
 * text as caption. send() is the one place a service goes out (a delivery, a new link, a move) and show() puts it in
 * place of a tapped message. The card is used when the setting is on, GD can draw it and the text fits a caption;
 * otherwise — or when Telegram will not take the card — the text goes alone: a missing picture never costs the customer
 * their link.
 */
final class ServiceCard
{
    /** What the QR card is called in Telegram's upload. */
    private const FILENAME = 'service.jpg';

    public function __construct(
        private readonly BotApi $api,
        private readonly BotSettings $settings,
        private readonly RenewalSettings $renewal,
        private readonly ServiceCleanup $cleanup,
        private readonly QrCard $qr,
        private readonly BotTexts $texts,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * What every text about one service is filled with — the service by its client name, the username the panel knows it
     * by and support asks for (the customer's own name for it is for the screens they open, Subscription::shownAs(), never
     * a card's line to copy); a free test, which has no plan, is named as one, a service its
     * customer built as one, and one added by its link and not renewed on a plan as having none. Its end says its traffic
     * ran out, in place of the days left, once it did (Messages::expiry()). The link is the one subscription link the row
     * keeps, never the per-inbound config links (a panel with thirty inbounds would make a wall of them; the link carries
     * them all).
     *
     * @return array{client: string, plan: string|Html|PremiumText, server: PremiumText, duration: string, expires: string, traffic: string, remaining: string, subscription: string}
     */
    public function values(Subscription $subscription): array
    {
        $remaining = $subscription->remainingBytes();

        return [
            'client' => $subscription->remote_name,
            'plan' => match (true) {
                $subscription->is_test => $this->texts->part(BotText::TestPlanName),
                $subscription->plan !== null => PremiumText::plan($subscription->plan),
                // Built by its customer («سرویس دلخواه»): neither added by its link nor ever on a plan.
                $subscription->plan_id === null && $subscription->claimed_at === null => $this->texts->part(BotText::CustomPlanName),
                // Added by its link and not renewed on a plan.
                default => $this->texts->part(BotText::NoPlanName),
            },
            'server' => PremiumText::server($subscription->server),
            'duration' => Messages::duration($subscription->duration_hours),
            'expires' => Messages::expiry($subscription->expires_at, $subscription->duration_hours, $subscription->isExpiredByTraffic()),
            'traffic' => Messages::traffic($subscription->traffic_limit_bytes),
            'remaining' => $remaining === null ? Messages::UNLIMITED : Messages::bytes($remaining),
            'subscription' => $subscription->subscription_url,
        ];
    }

    /**
     * A text about the service: its values and the text's own (`$extra`).
     *
     * @param array<string, scalar|Html> $extra
     */
    public function text(Subscription $subscription, BotText $text, array $extra = []): string
    {
        return $this->texts->render($text, $this->values($subscription) + $extra);
    }

    /**
     * Send the service to a chat as its QR card with `$text` as caption, or the text alone — also when Telegram refuses
     * the card for anything but being out of reach or asking to wait (cardRefused()), which the caller hears of as of
     * any message. `$text` is a BotText to render with the service's values, or words made already (a notice keeps the
     * very words it sent).
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed> The message sent
     */
    public function send(int|string $chatId, Subscription $subscription, BotText|string $text, array $options = []): array
    {
        $caption = $text instanceof BotText ? $this->text($subscription, $text) : $text;
        $card = $this->card($subscription, $caption);
        if ($card !== null) {
            try {
                return $this->api->sendPhoto($chatId, $card, self::FILENAME, ['caption' => $caption] + $options);
            } catch (TelegramApiException $e) {
                $this->cardRefused($e, $subscription);
            }
        }

        return $this->api->sendMessage($chatId, $caption, $options + BotApi::NO_LINK_PREVIEW);
    }

    /**
     * The same in place of the tapped message: the text edited in, or the QR card (Context::editPhoto()) — the card
     * refused as send() says, the text in its place as a new message (the tapped one may be gone by then).
     *
     * @param array<string, mixed> $options
     */
    public function show(Context $ctx, Subscription $subscription, BotText $text, array $options = []): void
    {
        $caption = $this->text($subscription, $text);
        $card = $this->card($subscription, $caption);
        if ($card === null) {
            $ctx->edit($caption, $options + BotApi::NO_LINK_PREVIEW);

            return;
        }

        try {
            $ctx->editPhoto($card, self::FILENAME, ['caption' => $caption] + $options);
        } catch (TelegramApiException $e) {
            $this->cardRefused($e, $subscription);
            $ctx->replace($caption, $options + BotApi::NO_LINK_PREVIEW);
        }
    }

    /**
     * Send what a fulfilled order brought: a new service as its card, anything else (whose link did not change) as text.
     * `$text` replaces settledText() when the caller made it already (a notice).
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed> The message sent
     */
    public function sendSettled(int|string $chatId, Order $order, array $options = [], ?string $text = null): array
    {
        $text ??= $this->settledText($order);
        if ($order->type === OrderType::Purchase) {
            return $this->send($chatId, self::subscriptionOf($order), $text, $options);
        }

        return $this->api->sendMessage($chatId, $text, $options);
    }

    /**
     * What a fulfilled order brought, in words: the new service, the renewed one, the extra traffic, time or devices on
     * it, the wallet's new balance, an agent's traffic.
     */
    public function settledText(Order $order): string
    {
        return match ($order->type) {
            OrderType::Purchase => $this->text(self::subscriptionOf($order), BotText::PaySuccess),
            OrderType::Renewal => $this->renewalText($order, BotText::Renewed),
            OrderType::ExtraTraffic => $this->text(self::subscriptionOf($order), BotText::ExtraTrafficAdded, ['extra_traffic' => self::extraOf($order)]),
            OrderType::ExtraTime => $this->text(self::subscriptionOf($order), BotText::ExtraTimeAdded, ['extra_time' => self::extraOf($order)]),
            OrderType::ExtraDevices => $this->text(self::subscriptionOf($order), BotText::ExtraDevicesAdded, ['extra_devices' => self::extraOf($order), 'devices' => Messages::devices(self::subscriptionOf($order)->ip_limit)]),
            OrderType::WalletTopUp => $this->texts->render(BotText::WalletCharged, ['balance' => Messages::balance($order->user->balance())]),
            OrderType::Traffic => $this->texts->render(BotText::AgencyTrafficAdded, [
                'traffic' => Messages::bytes((int) $order->traffic_bytes),
                'remaining' => Messages::bytes(max(0, $order->user->ownBot?->trafficBalance() ?? 0)),
            ]),
        };
    }

    /**
     * The order was paid but not delivered: support finishes it, nothing to pay again — or, no longer the customer's
     * first purchase by the time it was paid, or its service no longer theirs (OrderFailure), it is never delivered:
     * support settles its payment with them.
     */
    public function failedText(Order $order): string
    {
        $failure = OrderFailure::of($order);
        if ($failure === OrderFailure::FirstPurchaseUsed) {
            return $this->texts->render(BotText::PayFirstPurchaseUsed, ['order' => $order->id]);
        }
        if ($failure === OrderFailure::ServiceChangedHands) {
            // No longer theirs: its new owner's own name for it is not theirs to read.
            return $this->texts->render(BotText::PayServiceChangedHands, ['order' => $order->id, 'client' => self::subscriptionOf($order)->remote_name]);
        }

        return match ($order->type) {
            OrderType::Purchase => $this->texts->get(BotText::PayProvisionFailed),
            OrderType::Renewal => $this->texts->render(BotText::RenewFailed, ['client' => self::subscriptionOf($order)->shownAs()]),
            OrderType::ExtraTraffic, OrderType::ExtraTime, OrderType::ExtraDevices => $this->texts->render(BotText::ExtraFailed, ['client' => self::subscriptionOf($order)->shownAs(), 'extra' => self::extraOf($order)]),
            OrderType::WalletTopUp => $this->texts->get(BotText::TopupFailed),
            OrderType::Traffic => $this->texts->get(BotText::AgencyTrafficFailed),
        };
    }

    /**
     * A renewal's text (Renewed, AutoRenewed) with `%leftover%`: what becomes of the traffic left — expiring with the
     * current period, or carried over.
     *
     * @param array<string, scalar|Html> $extra The text's own values
     */
    public function renewalText(Order $renewal, BotText $text, array $extra = []): string
    {
        $subscription = self::subscriptionOf($renewal);
        $leftover = $this->periodNote($subscription);
        if ($leftover === '' && $this->carried($renewal, $subscription)) {
            $leftover = $this->texts->part(BotText::RenewalLeftoverCarried);
        }

        return $this->text($subscription, $text, ['leftover' => $leftover] + $extra);
    }

    /**
     * With a renewal queued behind the current period: how much traffic expires when that period ends and what the next
     * one starts with; '' when nothing expires.
     */
    public function periodNote(Subscription $subscription): Html|string
    {
        $expiring = $subscription->expiringBytes();
        if ($expiring === 0 || $subscription->period_ends_at === null) {
            return '';
        }

        return $this->texts->part(BotText::RenewalLeftoverUntil, [
            'expiring' => Messages::bytes($expiring),
            'date' => Persian::date($subscription->period_ends_at),
            'next' => Messages::bytes($subscription->next_period_bytes ?? 0),
        ]);
    }

    /**
     * A renewal's device limit as the customer gets it (`$after`, ServiceTerms::preview()): the one queued behind the
     * period in use, else the one it sets at once.
     */
    public static function devicesAfter(Subscription $after): string
    {
        return Messages::devices($after->next_period_ip_limit ?? $after->ip_limit);
    }

    /**
     * With a renewal's device limit queued behind the period in use and other than the limit now: from when it holds
     * (the devices bought until then stay); '' otherwise.
     */
    public function devicesFrom(Subscription $after): Html|string
    {
        if ($after->next_period_ip_limit === null || $after->period_ends_at === null || $after->next_period_ip_limit === $after->ip_limit) {
            return '';
        }

        return $this->texts->part(BotText::RenewalDevicesFrom, ['date' => Persian::date($after->period_ends_at)]);
    }

    /**
     * The line saying when the shop removes the service by itself (ServiceCleanup::removesAt()): an ended service unless
     * it is renewed first, a free test by the test accounts' rule. For its screen and its renewal's checkout; '' when the
     * shop does not remove it — nor one its panel lost: gone already.
     */
    public function removal(Subscription $subscription): Html|string
    {
        $at = $subscription->status === SubscriptionStatus::Deleted ? null : $this->cleanup->removesAt($subscription);
        if ($at === null) {
            return '';
        }

        return $this->texts->part($subscription->is_test ? BotText::ServiceTestRemoval : BotText::ServiceRemoval, ['date' => Persian::date($at, withTime: true)]);
    }

    /**
     * Whether the renewal carried the traffic left into the renewed period: its method carries it (a reset of the time
     * always, a reset of the traffic never, an extension as the shop does) and more is left than it gave — the traffic
     * delivered, else its package's (a plan's, or one built), as the renewal reads it (ProvisioningService::renew()).
     */
    private function carried(Order $renewal, Subscription $subscription): bool
    {
        $given = $renewal->given_bytes ?? $renewal->package()->bytes ?? $subscription->plan?->trafficBytes() ?? 0;
        $carries = match ($renewal->renewal_method ?? RenewalMethod::Extend) {
            RenewalMethod::Extend => $this->renewal->carriesTraffic(),
            RenewalMethod::ResetTraffic => false,
            RenewalMethod::ResetTime => true,
        };

        return $carries && $given > 0 && ($subscription->remainingBytes() ?? 0) > $given;
    }

    /**
     * A QR card Telegram refused: thrown on when Telegram was out of reach or asked to wait — the text would fare no
     * better now, and the caller's retry sends the card again —; any other refusal (a picture it would not take) is
     * logged, and the caller sends the text with the link in its place.
     *
     * @throws TelegramApiException
     */
    private function cardRefused(TelegramApiException $e, Subscription $subscription): void
    {
        if ($e->refusal()->isTransient()) {
            throw $e;
        }
        $this->logger->warning('Telegram refused the QR card of subscription {id}, its text goes alone: {message}', ['id' => $subscription->id, 'message' => $e->getMessage()]);
    }

    /** The QR card's JPEG, or null when it is off, GD cannot draw it, or the text is too long for a caption. */
    private function card(Subscription $subscription, string $caption): ?string
    {
        if (!$this->settings->qrEnabled() || TelegramHtml::visibleLength($caption) > Limits::CAPTION) {
            return null;
        }

        return $this->qr->render($subscription->subscription_url);
    }

    private static function subscriptionOf(Order $order): Subscription
    {
        return $order->subscription ?? throw new \LogicException("Order #{$order->id} has no subscription.");
    }

    /** What an order of extra traffic, time or devices brings, in words: «۱۰ گیگابایت», «۷ روز», «۲ کاربر». */
    private static function extraOf(Order $order): string
    {
        $kind = ExtraKind::of($order->type) ?? throw new \LogicException("Order #{$order->id} buys no extra.");

        return $kind->words($kind->quantityOf($order));
    }
}
