<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\Cashback;
use App\Modules\Rewards\Services\GiftRefunds;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Users\Models\User;
use Tests\BotTestCase;
use Tests\Support\GiftRows;

/**
 * An order priced exactly in another currency and a payment asked in one, in the bot's management: the order's card says
 * what it came to in each (`priced`), the payment's what its gateway was asked, at what rate and what that was worth in
 * Toman; and the refund's question says what goes back — what the payment was worth, never the order's Toman, less the
 * cashback the order earned and the wallet credit its gifts gave — before anything is refunded.
 */
final class SalesForeignPaymentsTest extends BotTestCase
{
    use GiftRows;

    private User $ali;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
        $this->ali = $this->customer(['first_name' => 'Ali']);
    }

    public function testTheOrderThePaymentAndTheRefundSayTheDollarsAndWhatTheyWereWorth(): void
    {
        $server = $this->sellingServer();
        $plan = $this->plan(['price' => '500000.00', 'fixed_prices' => ['USD' => '3.00']], $server);
        $order = $this->purchaseOrder($this->ali, $plan, $server, ['status' => OrderStatus::Failed, 'priced' => '{"USD":"3.00"}', 'notes' => 'پنل جواب نداد']);
        $payment = $this->cardPayment($order, $this->nowPaymentsMethod(rate: 0), [
            'status' => PaymentStatus::Paid,
            'paid_at' => now(),
            'currency' => Currency::USD,
            'currency_amount' => '3.00',
            'currency_rate' => '90000',
            'worth' => '270000.00',
        ]);

        $this->tapAs(Nav::to('orv', 'show', $order->id));
        self::assertStringContainsString("قیمت ارزی: <b>\u{2068}3.00 USD\u{2069}</b>", $this->said()[0], 'what the order came to in dollars');

        $this->tapAs(Nav::to('pyv', 'show', $payment->id));
        $card = $this->said()[0];
        self::assertStringContainsString('مبلغ: <b>۵۰۰٬۰۰۰ تومان</b>', $card, 'its amount is the order\'s Toman');
        self::assertStringContainsString("مبلغ ارزی: <b>\u{2068}3.00 USD\u{2069} · هر دلار آمریکا ۹۰٬۰۰۰ تومان</b>", $card);
        self::assertStringContainsString('ارزش به تومان: <b>۲۷۰٬۰۰۰ تومان</b>', $card);

        $this->tapAs(Nav::to('pyv', 'rf', $payment->id));
        $question = $this->said()[0];
        self::assertStringContainsString(Fmt::e("این پرداخت \u{2068}3.00 USD\u{2069} بوده، هر دلار آمریکا ۹۰٬۰۰۰ تومان، و ارزش آن ۲۷۰٬۰۰۰ تومان است، کمتر از مبلغ سفارش (۵۰۰٬۰۰۰ تومان)."), $question);
        self::assertStringContainsString('با بازپرداخت، ۲۷۰٬۰۰۰ تومان به کیف پول مشتری برمی‌گردد — نه مبلغ سفارش.', $question, 'no cashback held: what it was worth, its figure');
        self::assertStringContainsString('این سفارش تحویل نشده است، پس چیزی از مشتری پس گرفته نمی‌شود', $question, 'then what else it does: nothing, never delivered');
        self::assertStringNotContainsString('مبلغ به کیف پول مشتری برمی‌گردد', $question, 'never the order\'s Toman said after it');
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status, 'nothing done before the yes');

        $this->tapAs($this->carrying(Nav::to('pyv', 'rfg', $payment->id)));
        self::assertSame(PaymentStatus::Refunded, $payment->refresh()->status);
        self::assertSame('270000.00', $this->ali->refresh()->balance(), 'what the dollars were worth, as the question said');
    }

    public function testTheCashbackItsOrderHoldsIsTakenFromWhatGoesBackWithTheFigures(): void
    {
        $server = $this->sellingServer();
        $plan = $this->plan(['price' => '500000.00'], $server);
        $order = $this->purchaseOrder($this->ali, $plan, $server, ['status' => OrderStatus::Failed, 'notes' => 'پنل جواب نداد']);
        $payment = $this->cardPayment($order, $this->cardMethod(), ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        Cashback::query()->create(['order_id' => $order->id, 'user_id' => $this->ali->id, 'percent' => 5, 'amount' => '25000.00']);

        $this->tapAs(Nav::to('pyv', 'rf', $payment->id));
        $question = $this->said()[0];
        self::assertStringContainsString('با بازپرداخت، مبلغ پرداخت (۵۰۰٬۰۰۰ تومان) منهای کش‌بکی که سفارشش گرفته (۲۵٬۰۰۰ تومان)، یعنی ۴۷۵٬۰۰۰ تومان، به کیف پول مشتری برمی‌گردد.', $question, 'worth − cashback = what goes back');
        self::assertStringNotContainsString('مبلغ به کیف پول مشتری برمی‌گردد', $question);

        $this->tapAs($this->carrying(Nav::to('pyv', 'rfg', $payment->id)));
        self::assertSame('475000.00', $this->ali->refresh()->balance(), 'as the question said');
    }

    /** The wallet credit an order's gifts gave comes off what goes back, beside its cashback, and each gift says what becomes of it. */
    public function testTheWalletCreditItsGiftsGaveIsTakenTooAndEachGiftSaysWhatComesOfIt(): void
    {
        $server = $this->sellingServer();
        $plan = $this->plan(['price' => '100000.00'], $server);
        $order = $this->purchaseOrder($this->ali, $plan, $server, ['status' => OrderStatus::Failed, 'notes' => 'پنل جواب نداد']);
        $payment = $this->cardPayment($order, $this->cardMethod(), ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        Cashback::query()->create(['order_id' => $order->id, 'user_id' => $this->ali->id, 'percent' => 10, 'amount' => '10000.00']);
        $used = $this->discountCode('GIFT-ABC234', overrides: ['gifted' => true]);
        $this->purchaseOrder($this->ali, $plan, $server, ['status' => OrderStatus::Fulfilled, 'discount_code_id' => $used->id]);
        $offer = $this->giftOfferRow('نوروز', [['kind' => GiftKind::Wallet, 'amount' => '20000'], ['kind' => GiftKind::Code, 'amount' => '10', 'percent' => true]]);
        [$wallet, $code] = $offer->items->all();
        $credit = $this->orderGiftRow($order, $wallet);
        $this->orderGiftRow($order, $code, columns: ['percent' => true, 'discount_code_id' => $used->id]);
        $this->orderGiftRow($order, null, OrderGiftStatus::Promised, ['mode' => GiftMode::Random, 'offer_name' => 'جعبه نوروزی']);

        $this->tapAs(Nav::to('pyv', 'rf', $payment->id));
        $question = $this->said()[0];
        self::assertStringContainsString('با بازپرداخت، مبلغ پرداخت (۱۰۰٬۰۰۰ تومان) منهای کش‌بکی که سفارشش گرفته (۱۰٬۰۰۰ تومان) و شارژ کیف پولی که هدیه گرفته بود (۲۰٬۰۰۰ تومان)، یعنی ۷۰٬۰۰۰ تومان، به کیف پول مشتری برمی‌گردد.', $question, 'worth − cashback − wallet gifts');
        self::assertStringContainsString("🎁 هدیه‌های این سفارش</b>\n• ۲۰٬۰۰۰ تومان شارژ کیف پول: پس گرفته می‌شود\n• ", $question);
        self::assertStringContainsString('برای خرید یا تمدید بعدی: ' . GiftRefunds::quotes([$order->id])[$order->id]->items[1]->stands, $question, 'a code used already stays used, said why');
        self::assertStringContainsString('• جعبه نوروزی: دیگر داده نمی‌شود', $question, 'not given yet: nothing to take back');

        $this->tapAs($this->carrying(Nav::to('pyv', 'rfg', $payment->id)));
        self::assertSame('70000.00', $this->ali->refresh()->balance(), 'as the question said');
        self::assertSame(OrderGiftStatus::TakenBack, $credit->refresh()->status);
    }

    /** Gifts worth as much as was paid leave nothing to give back: said so. */
    public function testGiftsWorthWhatWasPaidLeaveNothingToGiveBack(): void
    {
        $server = $this->sellingServer();
        $order = $this->purchaseOrder($this->ali, $this->plan(['price' => '20000.00'], $server), $server, ['status' => OrderStatus::Failed, 'notes' => 'پنل جواب نداد']);
        $payment = $this->cardPayment($order, $this->cardMethod(), ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        $this->orderGiftRow($order, $this->giftOfferRow('نوروز', [['kind' => GiftKind::Wallet, 'amount' => '20000']])->items->sole());

        $this->tapAs(Nav::to('pyv', 'rf', $payment->id));
        self::assertStringContainsString('با بازپرداخت، از مبلغ پرداخت (۲۰٬۰۰۰ تومان) منهای شارژ کیف پولی که هدیه گرفته بود (۲۰٬۰۰۰ تومان) چیزی نمی‌ماند و پولی به کیف پول مشتری برنمی‌گردد.', $this->said()[0]);
    }

    public function testAForeignTopUpsRefundSaysWhatLeavesTheWalletAndWhatToGiveBackOutside(): void
    {
        $order = $this->topUpOrder($this->ali, '300000.00', ['status' => OrderStatus::Fulfilled]);
        $payment = $this->cardPayment($order, $this->nowPaymentsMethod(rate: 0), [
            'status' => PaymentStatus::Paid,
            'paid_at' => now(),
            'currency' => Currency::USD,
            'currency_amount' => '3.00',
            'currency_rate' => '90000',
            'worth' => '270000.00',
        ]);

        $this->tapAs(Nav::to('pyv', 'rf', $payment->id));
        $question = $this->said()[0];
        self::assertStringContainsString("با بازپرداخت، همین ۲۷۰٬۰۰۰ تومان از کیف پول مشتری کم می‌شود و \u{2068}3.00 USD\u{2069} را خودتان بیرون از فروشگاه به او برگردانید.", $question);
        self::assertStringNotContainsString('همین مبلغ از کیف پولش کم می‌شود', $question, 'never the top-up\'s Toman');
    }

    /** The Star is no currency of the catalog, and a payment's all the same: said as Telegram calls it, never by its code. */
    public function testAPaymentInStarsSaysTheStarsOnItsCardAndInItsRefundsQuestion(): void
    {
        $order = $this->topUpOrder($this->ali, '51000.00', ['status' => OrderStatus::Fulfilled]);
        $payment = $this->cardPayment($order, $this->starsMethod(), [
            'status' => PaymentStatus::Paid,
            'paid_at' => now(),
            'currency' => Currency::XTR,
            'currency_amount' => '39',
            'currency_rate' => '1300',
            'worth' => '50700.00',
        ]);

        $this->tapAs(Nav::to('pyv', 'show', $payment->id));
        $card = $this->said()[0];
        self::assertStringContainsString("مبلغ ارزی: <b>\u{2068}39 Stars\u{2069} · هر ستاره تلگرام ۱٬۳۰۰ تومان</b>", $card);
        self::assertStringContainsString('ارزش به تومان: <b>۵۰٬۷۰۰ تومان</b>', $card);
        self::assertStringNotContainsString('XTR', $card);

        $this->tapAs(Nav::to('pyv', 'rf', $payment->id));
        $question = $this->said()[0];
        self::assertStringContainsString("این پرداخت \u{2068}39 Stars\u{2069} بوده، هر ستاره تلگرام ۱٬۳۰۰ تومان، و ارزش آن ۵۰٬۷۰۰ تومان است", $question);
        self::assertStringContainsString("\u{2068}39 Stars\u{2069} را خودتان بیرون از فروشگاه به او برگردانید.", $question);
    }

    public function testAPaymentInTomanSaysNothingOfACurrency(): void
    {
        $payment = $this->receipt($this->cardPayment($this->topUpOrder($this->ali, '50000.00'), $this->cardMethod()));

        $this->tapAs(Nav::to('pyv', 'show', $payment->id));
        self::assertStringNotContainsString('مبلغ ارزی', implode("\n", $this->said()));
        self::assertStringNotContainsString('ارزش به تومان', implode("\n", $this->said()));
        self::assertNull(Payment::query()->sole()->currency);
    }
}
