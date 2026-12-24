<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Telegram\Messages;

/**
 * A refund that must take back what the order added — a top-up's credit and its referrer's commission, an agent's
 * traffic, a purchase's service — and cannot: spent or sold since, held by another order, handed to another customer, or
 * on a panel that failed. Nothing was written (or refunded); the message says why and what to do.
 */
final class RefundRefusedException extends DomainRuleException
{
    /**
     * The purchase's service carries another order (a renewal, an extra) that is paid or still open: what to do with it
     * first, by its status. Only once that order is delivered may support delete the service by hand instead — the
     * services screen refuses while an order of it is open (Subscriptions\Services\SubscriptionActions::delete()).
     */
    public static function serviceInUse(Order $other): self
    {
        return new self(sprintf(match ($other->status) {
            OrderStatus::Pending => "سرویس این خرید سفارش پرداخت‌نشده دیگری دارد (سفارش \u{200E}#%d)؛ اول آن سفارش را لغو کنید، بعد دوباره بازپرداخت کنید.",
            OrderStatus::Paid, OrderStatus::Processing => "سفارش دیگری از سرویس این خرید در حال تحویل است (سفارش \u{200E}#%d)؛ وقتی تحویل شد، اول آن را بازپرداخت کنید، بعد این خرید را.",
            OrderStatus::Failed => "تحویل سفارش دیگری از سرویس این خرید ناموفق مانده است (سفارش \u{200E}#%d)؛ اول آن سفارش را بازپرداخت کنید، بعد این خرید را.",
            default => "سرویس این خرید سفارش دیگری هم دارد (سفارش \u{200E}#%d)؛ اول آن سفارش را بازپرداخت کنید، یا سرویس را خودتان از صفحه اشتراک‌ها حذف کنید و بعد دوباره بازپرداخت کنید.",
        }, $other->id));
    }

    /**
     * The order's service was handed to another customer since (a transfer): nothing of theirs goes for the buyer's
     * refund. Support takes it from them by hand — deletes it, or hands it back — and refunds again, or gives the money
     * back by the wallet.
     */
    public static function serviceChangedHands(): self
    {
        return new self('سرویس این سفارش به مشتری دیگری منتقل شده است و چیزی بازپرداخت نشد؛ سرویس را در صفحه اشتراک‌ها حذف کنید یا به همین مشتری برگردانید و دوباره بازپرداخت کنید، یا مبلغ را دستی به کیف پول او اضافه کنید.');
    }

    /**
     * The order's service could not be changed on its panel (`$panel`: the panel's failure, worded for the reader) — or
     * nobody can say whether it was (`$maybe`: no answer came), and refunding again finds out and takes nothing twice. A
     * purchase's service may be deleted from the shop alone, then refunded; anything else waits for the panel.
     */
    public static function servicePanel(string $panel, bool $purchase, bool $maybe): self
    {
        if ($maybe) {
            return new self(sprintf('شاید سرویس این سفارش روی پنلش تغییر کرده باشد، ولی چیزی بازپرداخت نشد: %s سرویس را روی پنل نگاه کنید و بعد دوباره بازپرداخت کنید؛ چیزی دو بار کم نمی‌شود.%s', rtrim($panel), $purchase
                ? ' اگر پنل در دسترس نیست، اول سرویس را در صفحه اشتراک‌ها با «حذف فقط از فروشگاه» حذف کنید.'
                : ''));
        }

        return new self(sprintf('سرویس این سفارش روی پنلش تغییر نکرد و چیزی بازپرداخت نشد: %s %s', rtrim($panel), $purchase
            ? 'اگر پنل در دسترس نیست، سرویس را در صفحه اشتراک‌ها با «حذف فقط از فروشگاه» حذف کنید و دوباره بازپرداخت کنید.'
            : 'وقتی پنل جواب داد، دوباره بازپرداخت کنید.'));
    }

    /**
     * A free service the order came with («هدیه همراه خرید») is being delivered now: a moment later it is taken back with
     * the refund.
     */
    public static function giftRunning(int $order): self
    {
        return new self(sprintf("سرویس رایگانی که هدیه این سفارش است همین حالا در حال تحویل است (سفارش \u{200E}#%d)؛ چیزی بازپرداخت نشد. چند لحظه دیگر دوباره بازپرداخت کنید.", $order));
    }

    /** The free service the order came with has an order still open: that one first. */
    public static function giftInUse(Order $other): self
    {
        return new self(sprintf($other->status === OrderStatus::Pending
            ? "سرویس رایگانی که هدیه این سفارش است سفارش پرداخت‌نشده‌ای دارد (سفارش \u{200E}#%d)؛ اول آن سفارش را لغو کنید، بعد دوباره بازپرداخت کنید."
            : "سرویس رایگانی که هدیه این سفارش است سفارش ناتمامی دارد (سفارش \u{200E}#%d)؛ وقتی تمام شد، دوباره بازپرداخت کنید.", $other->id));
    }

    /**
     * The free service the order came with could not be deleted from its panel (`$panel`: the failure, worded), or may
     * have been (`$maybe`), as servicePanel() says it.
     */
    public static function giftPanel(string $service, string $panel, bool $maybe): self
    {
        if ($maybe) {
            return new self(sprintf("شاید سرویس رایگان \u{2068}%s\u{2069} که هدیه این سفارش است از پنلش حذف شده باشد، ولی چیزی بازپرداخت نشد: %s آن را روی پنل نگاه کنید و بعد دوباره بازپرداخت کنید. اگر پنل در دسترس نیست، اول آن سرویس را در صفحه اشتراک‌ها با «حذف فقط از فروشگاه» حذف کنید.", $service, rtrim($panel)));
        }

        return new self(sprintf("سرویس رایگان \u{2068}%s\u{2069} که هدیه این سفارش است از پنلش حذف نشد و چیزی بازپرداخت نشد: %s اگر پنل در دسترس نیست، آن سرویس را در صفحه اشتراک‌ها با «حذف فقط از فروشگاه» حذف کنید و دوباره بازپرداخت کنید.", $service, rtrim($panel)));
    }

    /**
     * The wallet holds less than the top-up, which its refund would take back no further than the customer's floor: spent
     * — or, a wallet in debt (support's debit by hand may leave one, an agent's credit too), held no more. No way round it
     * is offered: a debit by hand with the payment left paid would let a later refund take the money back twice.
     */
    public static function topUpSpent(string $balance): self
    {
        return new self(Messages::isDebt($balance)
            ? sprintf('موجودی کیف پول مشتری %s است، کمتر از مبلغ این شارژ؛ برای همین مبلغ شارژ از آن پس گرفته نمی‌شود و چیزی بازپرداخت نشد.', Messages::balance($balance))
            : sprintf('این شارژ خرج شده است: موجودی کیف پول مشتری %s است و مبلغ شارژ از آن کم نمی‌شود.', Messages::balance($balance)));
    }

    /**
     * The commission the top-up earned the customer's referrer is no longer in their wallet: its refund takes it back, by
     * the same rule — worded as topUpSpent() words it.
     */
    public static function commissionSpent(string $balance): self
    {
        return new self(Messages::isDebt($balance)
            ? sprintf('موجودی کیف پول معرف مشتری %s است، کمتر از پورسانتی که این شارژ برایش آورد؛ برای همین پورسانت از آن پس گرفته نمی‌شود و چیزی بازپرداخت نشد.', Messages::balance($balance))
            : sprintf('پورسانتی که این شارژ برای معرف مشتری آورد خرج شده است: موجودی کیف پول معرف %s است و پورسانت از آن کم نمی‌شود.', Messages::balance($balance)));
    }

    public static function trafficSold(int $left): self
    {
        return new self(sprintf('حجم این خرید فروخته شده است: حجم باقی‌مانده نماینده %s است و حجم این سفارش از آن کم نمی‌شود.', Messages::bytes($left)));
    }
}
