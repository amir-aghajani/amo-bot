<?php

declare(strict_types=1);

namespace App\Modules\Store\Services;

use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Exceptions\ValidationException;
use App\Core\Security\RateLimiter;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Store\Contracts\Door;
use App\Modules\Store\Models\MiniApp;
use App\Modules\Telegram\Channels\ChannelMembership;
use App\Modules\Telegram\Gates\PhoneMoment;
use App\Modules\Telegram\Gates\PhoneRequirement;
use App\Modules\Telegram\Models\BotChannel;
use App\Modules\Users\Models\User;
use App\Support\Money;

/**
 * What the bot asks of a customer before it gives anything for free (Telegram\Gates: their own number while the shop asks
 * it — before everything, or at the moment they are at —, the shop's channels joined), asked the same on the website
 * and in the mini app before a free test or a spin of the wheel — and a Telegram account, which the bot's quotas count
 * people by (refusal()). Through the mini app — the bot's own door, where the bot answers nothing at all before its
 * gates — the number and the channels are asked before an order, a gift code or a service claimed by its link too
 * (holdBack()), and the number asked at a card-to-card payment once the order's price says there is something to pay
 * (holdBackPayment()). Bot admins pass, as in the bot; a customer excused from the number is never asked it
 * (PhoneRequirement).
 *
 * The channels are asked of Telegram, one call a channel, unless a membership it confirmed a few minutes ago still holds
 * (ChannelMembership): a customer's requests that do ask Telegram are held to CHANNEL_CHECKS per CHANNEL_WINDOW —
 * counted just before it is called, so a trusted membership, or a seat of the management that is never asked, counts
 * nothing —, so no customer drives the shop's bot into Telegram's own limits, which would hold up every chat of the
 * bot's.
 */
final class CustomerGates
{
    public const NO_TELEGRAM = 'این بخش برای حساب‌هایی است که به تلگرام وصل‌اند؛ اول حساب تلگرام خود را به حسابتان وصل کنید.';
    public const NO_PHONE = 'اول در ربات فروشگاه شماره موبایل خود را تایید کنید و بعد دوباره امتحان کنید.';
    /** A number on file of another country, while the shop takes Iranian numbers alone. */
    public const NO_IRANIAN_PHONE = "این فروشگاه فقط شماره‌های ایران (\u{200E}+98) را می‌پذیرد؛ در ربات فروشگاه یک شماره ایرانی تایید کنید یا با پشتیبانی تماس بگیرید.";
    public const CHANNELS = 'اول در %s عضو شوید و بعد دوباره امتحان کنید.';

    /** Requests of a customer's that ask Telegram about the shop's channels, per CHANNEL_WINDOW seconds. */
    public const CHANNEL_CHECKS = 20;
    public const CHANNEL_WINDOW = 60;

    public function __construct(
        private readonly PhoneRequirement $phone,
        private readonly ChannelMembership $membership,
        private readonly RateLimiter $limiter,
    ) {}

    /**
     * Why the bot would hold the customer back now, about to do what is one of `$moments` (a free test; none: a spin of
     * the wheel, which only the number asked before everything waits for), in their words; null when it would not.
     *
     * @throws TooManyAttemptsException 429: past CHANNEL_CHECKS
     */
    public function refusal(User $customer, PhoneMoment ...$moments): ?string
    {
        if ($customer->isAdmin()) {
            return null;
        }
        if ($customer->telegram_id === null) {
            return self::NO_TELEGRAM;
        }

        return $this->gates($customer, ...$moments);
    }

    /**
     * Refuse what the customer asks through the mini app — an order (a purchase, a renewal, an extra, a top-up, a service
     * built), a gift code redeemed, a service claimed by its link — while the bot's gates would hold them back: in the
     * bot, a customer without their number (while the shop asks it before everything, or at one of `$moments`) or
     * outside the shop's channels gets nothing but the ask, whatever they send, and the mini app must not be the way
     * around it. The website asks neither: it is no door of the bot's, and its customers need no Telegram account.
     *
     * @throws ValidationException 422 on `status`
     * @throws TooManyAttemptsException 429: past CHANNEL_CHECKS
     */
    public function holdBack(Door $door, User $customer, PhoneMoment ...$moments): void
    {
        $held = $door instanceof MiniApp && !$customer->isAdmin() ? $this->gates($customer, ...$moments) : null;
        if ($held !== null) {
            throw ValidationException::on('status', $held);
        }
    }

    /**
     * holdBack() for an order of `$type`, before anything else of the request is judged: the moments the order itself is
     * (PhoneMoment::ofOrder() — a purchase or a renewal). How it is paid waits for its price (holdBackPayment()).
     *
     * @throws ValidationException 422 on `status`
     * @throws TooManyAttemptsException 429: past CHANNEL_CHECKS
     */
    public function holdBackOrder(Door $door, User $customer, OrderType $type): void
    {
        $this->holdBack($door, $customer, ...PhoneMoment::ofOrder($type, null));
    }

    /**
     * The number asked through the mini app at the moment of how an order of `$type` priced `$amount` is paid with
     * `$method` — a card-to-card payment —, once its price is known: as the bot asks it (CheckoutScreen::buy()), only
     * while there is something to pay — nothing to pay is no card payment, whichever way settles it. The order's own
     * moments and the channels were asked first (holdBackOrder()), and are not asked again.
     *
     * @throws ValidationException 422 on `status`
     */
    public function holdBackPayment(Door $door, User $customer, OrderType $type, PaymentMethod $method, string $amount): void
    {
        if (!$door instanceof MiniApp || $customer->isAdmin()) {
            return;
        }
        $ordering = PhoneMoment::ofOrder($type, null);
        $paying = array_values(array_filter(
            PhoneMoment::ofOrder($type, Money::isPositive($amount) ? $method : null),
            static fn(PhoneMoment $moment): bool => !in_array($moment, $ordering, true),
        ));
        if ($paying !== [] && $this->phone->asks($customer, ...$paying)) {
            throw ValidationException::on('status', $this->noPhone($customer));
        }
    }

    /**
     * Why the bot's gates would hold the customer back, about to do what is one of `$moments` — their number, then the
     * shop's channels (counted against CHANNEL_CHECKS only when ChannelMembership::missingFor() asks Telegram); null when
     * they would not.
     *
     * @throws TooManyAttemptsException 429: the customer's requests asked Telegram about the channels CHANNEL_CHECKS times
     *                                  already
     */
    private function gates(User $customer, PhoneMoment ...$moments): ?string
    {
        if ($this->phone->asks($customer, ...$moments)) {
            return $this->noPhone($customer);
        }
        $missing = $this->membership->missingFor($customer, fn() => $this->limiter->enforce([['gates|channels|' . $customer->id, self::CHANNEL_CHECKS, self::CHANNEL_WINDOW]], 'درخواست زیادی فرستاده‌اید'));

        return $missing === [] ? null : sprintf(self::CHANNELS, implode('، ', array_map(static fn(BotChannel $channel): string => "«{$channel->title}»", $missing)));
    }

    /** Why the customer is held back for their number: none verified, or one of another country while the shop takes Iranian ones alone. */
    private function noPhone(User $customer): string
    {
        return $this->phone->foreign($customer) ? self::NO_IRANIAN_PHONE : self::NO_PHONE;
    }
}
