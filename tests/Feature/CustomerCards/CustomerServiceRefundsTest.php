<?php

declare(strict_types=1);

namespace Tests\Feature\CustomerCards;

use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\RefundQuotes;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\Support\GiftRows;

/**
 * «🗑 حذف» on the report group's customer card with money paid for what the service still has: what would go back to
 * the customer's wallet (the same quote the panel reads) and the choice — that amount, none, or another typed in reply
 * within what was paid, then asked again on the card — the delete made through SubscriptionActions under the presser's
 * name, given once, the customer told with the amount.
 */
final class CustomerServiceRefundsTest extends CustomerCardTestCase
{
    use GiftRows;

    /** The customer's Telegram chat, where the bot tells them. */
    private const ALI = 7070;

    private User $ali;
    private Server $server;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-01 12:00:00');
        $this->ali = $this->customer(['telegram_id' => self::ALI, 'username' => 'ali']);
        $this->server = $this->sellingServer();
        $this->plan = $this->plan();
    }

    public function testTheDeleteShowsWhatWouldGoBackAndGivesItBackOnce(): void
    {
        [$service, $purchase] = $this->paidFor();
        $fp = $this->service(RefundQuotes::class)->quote($service)->fingerprint;
        $id = $this->ali->id;
        $s = $service->id;

        $this->send($this->press("us:r:{$id}:{$s}"));

        $text = $this->params(0)['text'];
        self::assertStringContainsString(implode("\n", [
            '💰 <b>بازگشت وجه</b>',
            '💳 پرداخت دوره فعلی: ۱۲۰٬۰۰۰ تومان',
            '📶 حجم پرداختی باقی‌مانده: ۵۰٪ · ⏳ زمان پرداختی باقی‌مانده: ۶۷٪',
            '📐 سهم برگشتی: ۵۰٪ (کمتر حجم و زمان باقی‌مانده) · کارمزد: ندارد',
            "▫️ \u{200E}#{$purchase->id} خرید: ۵۰٪ از ۱۲۰٬۰۰۰ تومان = ۶۰٬۰۰۰ تومان",
            'ℹ️ هر سفارش به اندازه باقی‌مانده آنچه خودش آورده حساب می‌شود؛ جمع مبلغ‌های بعد از «=» مبلغ برگشتی پیش از کسر کارمزد است.',
            '↩️ مبلغ محاسبه‌شده: <b>۶۰٬۰۰۰ تومان</b>',
            '🕘 آخرین خواندن مصرف: هنوز از پنل خوانده نشده؛ با «🔄 همگام‌سازی» دقیق می‌شود',
        ]), $text, 'and when the usage it comes from was read: never yet');
        self::assertStringEndsWith('چه مقدار به کیف پول مشتری برگردد؟ مبلغ همان لحظه حذف به کیف پولش می‌رود. مشتری خبردار می‌شود.', $text, 'a running service: told whatever goes back');
        self::assertSame([['🗑 حذف و بازگشت ۶۰٬۰۰۰ تومان به کیف پول'], ['🗑 حذف بدون بازگشت وجه'], ['✏️ مبلغ دیگر'], ['⬅️ انصراف']], $this->labels(0));
        self::assertSame(["us:rg:{$id}:{$s}:60000:{$fp}", "us:rs:{$id}:{$s}:{$fp}", "us:rt:{$id}:{$s}", "us:v:{$id}:{$s}"], $this->callbacks(0), 'the amount, none too, carries this quote\'s fingerprint');
        self::assertSame([], FakeProvider::$deleted, 'asked, not made');

        $this->send($this->press("us:rg:{$id}:{$s}:60000:{$fp}"));

        self::assertFalse(Subscription::query()->whereKey($s)->exists(), 'gone for good');
        self::assertSame('60000.00', $this->ali->balance());
        self::assertSame('60000.00', $purchase->refresh()->refunded_amount);
        self::assertSame('🗑 سرویس ali_1 حذف شد و ۶۰٬۰۰۰ تومان به کیف پول مشتری برگشت.', $this->popup());
        self::assertSame([self::text(BotText::ServiceDeletedBySupport, ['client' => 'ali_1', 'note' => self::text(BotText::ServiceDeletedRefund, ['amount' => Money::format('60000')])])], $this->telegram()->sentTo(self::ALI));

        // Pressed again — a double tap, or another admin on the same card —: the service is none, nothing more given.
        $this->send($this->press("us:rg:{$id}:{$s}:60000:{$fp}"));
        self::assertSame('این سرویس پیدا نشد.', $this->popup());
        self::assertSame('60000.00', $this->ali->balance());
    }

    /** The gifts its orders came with that stay with the customer («هدیه همراه خرید»), in the management's words. */
    public function testTheDeleteSaysTheGiftsThatStayWithTheCustomer(): void
    {
        [$service, $purchase] = $this->paidFor();
        $offer = $this->giftOfferRow('نوروز', [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Code, 'amount' => '20', 'percent' => true]]);
        [$days, $code] = $offer->items->all();
        $made = $this->discountCode('GIFT-ABC234', overrides: ['gifted' => true, 'user_id' => $this->ali->id]);
        $this->orderGiftRow($purchase, $days);
        $this->orderGiftRow($purchase, $code, columns: ['percent' => true, 'discount_code_id' => $made->id]);

        $this->send($this->press("us:r:{$this->ali->id}:{$service->id}"));
        $text = $this->params(0)['text'];
        self::assertStringContainsString("\n🎁 کد ۲۰٪ تخفیف برای خرید یا تمدید بعدی که هدیه سفارش است با حذف سرویس پس گرفته نمی‌شود و برای مشتری می‌ماند.\n\n❓", $text);
        self::assertStringNotContainsString('۵ روز', $text, 'the days go with the service');
    }

    public function testEachCountedOrderSaysItsOwnShareLeftAndWhatItIsWorth(): void
    {
        [$service, $purchase, $extra] = $this->boughtThenTopped();

        $this->send($this->press("us:r:{$this->ali->id}:{$service->id}"));

        self::assertStringContainsString(implode("\n", [
            '💳 پرداخت دوره فعلی: ۱۸۰٬۰۰۰ تومان',
            '📶 حجم پرداختی باقی‌مانده: ۵۵٪ · ⏳ زمان پرداختی باقی‌مانده: ۹۰٪',
            '📐 سهم برگشتی: ۴۰٪ (کمتر حجم و زمان باقی‌مانده) · کارمزد: ندارد',
            "▫️ \u{200E}#{$purchase->id} خرید: ۱۰٪ از ۱۲۰٬۰۰۰ تومان = ۱۲٬۰۰۰ تومان",
            "▫️ \u{200E}#{$extra->id} حجم اضافه: ۱۰۰٪ از ۶۰٬۰۰۰ تومان = ۶۰٬۰۰۰ تومان",
            'ℹ️ هر سفارش به اندازه باقی‌مانده آنچه خودش آورده حساب می‌شود؛ جمع مبلغ‌های بعد از «=» مبلغ برگشتی پیش از کسر کارمزد است.',
            '↩️ مبلغ محاسبه‌شده: <b>۷۲٬۰۰۰ تومان</b>',
        ]), $this->params(0)['text'], 'the 40٪ follows from the orders listed, not from the two shares over them');
    }

    public function testAnotherAmountIsTypedInReplyThenAskedAgainOnTheCard(): void
    {
        [$service] = $this->paidFor();
        $fp = $this->service(RefundQuotes::class)->quote($service)->fingerprint;
        $id = $this->ali->id;
        $s = $service->id;

        $this->send($this->press("us:rt:{$id}:{$s}"));

        self::assertSame("چند تومان از پرداخت سرویس ali_1 به کیف پول مشتری برگردد؟ عددی از ۰ تا ۱۲۰٬۰۰۰ تومان بنویسید؛ ۰ یعنی بدون بازگشت وجه. بعد، حذف روی کارت یک بار دیگر پرسیده می‌شود. \u{200E}@boss", $this->params(0)['text']);
        self::assertSame("ask:us:rt:{$id}:" . self::CARD . ":{$s}:{$fp}", $this->question()?->ref, 'the quote\'s fingerprint carried with the question');
        $prompt = $this->prompt();

        $this->send($this->reply($prompt, 'زیاد'));
        self::assertSame('مبلغ را به تومان و عدد صحیح بنویسید، مثل ۵۰۰۰۰ یا «۵۰ هزار تومان»؛ ۰ یعنی بدون بازگشت وجه.', $this->params(0)['text']);
        $this->send($this->reply($prompt, '۲۰۰٬۰۰۰'));
        self::assertSame('مبلغی بین ۰ تا ۱۲۰٬۰۰۰ تومان بنویسید؛ بیشتر از پرداخت دوره فعلی برنمی‌گردد.', $this->params(0)['text'], 'never above what was paid; the question kept');

        $this->send($this->reply($prompt, '۴۵ هزار تومان'));

        self::assertSame(['editMessageText', 'deleteMessage', 'sendMessage'], $this->calls(), 'the card rewritten, the question gone, a word under the reply');
        self::assertStringEndsWith("\n\n❓ <b>سرویس <code>ali_1</code> حذف شود و ۴۵٬۰۰۰ تومان به کیف پول مشتری برگردد؟</b> کلاینتش از پنل سرور هم پاک می‌شود و این کار برگشت ندارد. مشتری خبردار می‌شود.", $this->params(0)['text']);
        self::assertSame(["us:v:{$id}:{$s}", "us:rg:{$id}:{$s}:45000:{$fp}"], $this->callbacks(0));
        self::assertSame('✏️ مبلغ ثبت شد؛ برای حذف، «✔️ بله» را روی کارت بزنید.', $this->params(2)['text']);
        self::assertTrue(Subscription::query()->whereKey($s)->exists(), 'asked again, not made');

        $this->send($this->press("us:rg:{$id}:{$s}:45000:{$fp}"));
        self::assertFalse(Subscription::query()->whereKey($s)->exists());
        self::assertSame('45000.00', $this->ali->balance());
    }

    public function testNothingTypedIsThePlainDeleteAndAnAmountAboveWhatWasPaidIsRefused(): void
    {
        [$service] = $this->paidFor();
        $fp = $this->service(RefundQuotes::class)->quote($service)->fingerprint;
        $id = $this->ali->id;
        $s = $service->id;
        $this->send($this->press("us:rt:{$id}:{$s}"));

        $this->send($this->reply($this->prompt(), '0'));
        self::assertSame(["us:v:{$id}:{$s}", "us:rs:{$id}:{$s}:{$fp}"], $this->callbacks(0), '0: the plain delete');

        // A forged amount above what was paid: refused by the delete's own rule, nothing done — the choice shown afresh.
        $this->send($this->press("us:rg:{$id}:{$s}:500000:{$fp}"));
        self::assertSame('مبلغ بازگشت به کیف پول از پرداختی دوره فعلی این سرویس (۱۲۰٬۰۰۰ تومان) بیشتر است.', $this->popup());
        self::assertTrue(Subscription::query()->whereKey($s)->exists());
        self::assertContains("us:rg:{$id}:{$s}:60000:{$fp}", $this->callbacks(0), 'the delete asked again, as it now stands');

        // One carrying no fingerprint (a card drawn before 0.11.1): refused by the same rule.
        $this->send($this->press("us:rg:{$id}:{$s}:60000"));
        self::assertSame(SubscriptionActions::QUOTE_UNSEEN, $this->popup());
        self::assertTrue(Subscription::query()->whereKey($s)->exists());

        // The plain delete of a card drawn before it carried one: asked again.
        $this->send($this->press("us:rs:{$id}:{$s}"));
        self::assertSame('این دکمه قدیمی است و دیگر کاری نمی‌کند؛ دوباره از اول انتخاب کنید.', $this->popup());
        self::assertTrue(Subscription::query()->whereKey($s)->exists());

        $this->send($this->press("us:rs:{$id}:{$s}:{$fp}"));
        self::assertFalse(Subscription::query()->whereKey($s)->exists());
        self::assertSame('0.00', $this->ali->balance(), 'nothing given back');
    }

    public function testAnAmountChosenOfASumThatChangedSinceIsRefusedAndTheChoiceShownAfresh(): void
    {
        [$service] = $this->paidFor();
        $fp = $this->service(RefundQuotes::class)->quote($service)->fingerprint;
        $service->forceFill(['last_synced_at' => now()->subHour()])->save();
        $id = $this->ali->id;
        $s = $service->id;

        // Chosen of another quote (a renewal delivered since, say, or another order counted in place of one): refused.
        $this->send($this->press("us:rg:{$id}:{$s}:50000:0000000000"));

        self::assertSame(sprintf(SubscriptionActions::QUOTE_STALE, Money::format('120000'), Money::format('60000')), $this->popup());
        self::assertTrue(Subscription::query()->whereKey($s)->exists(), 'nothing deleted');
        self::assertSame('0.00', $this->ali->balance(), 'nothing given back');
        self::assertStringContainsString('💳 پرداخت دوره فعلی: ۱۲۰٬۰۰۰ تومان', $this->params(0)['text'], 'the refund as it now stands');
        self::assertStringContainsString("\n🕘 آخرین خواندن مصرف: " . Persian::date(now()->subHour(), withTime: true), $this->params(0)['text'], 'when the usage it comes from was read');
        self::assertContains("us:rg:{$id}:{$s}:60000:{$fp}", $this->callbacks(0));
    }

    public function testAServiceThatEndedGivesNothingBackAndSaysWhy(): void
    {
        [$service] = $this->paidFor();
        $service->forceFill(['expires_at' => now()->subDay()])->save();
        $fp = $this->service(RefundQuotes::class)->quote($service)->fingerprint;
        $id = $this->ali->id;
        $s = $service->id;

        $this->send($this->press("us:r:{$id}:{$s}"));
        self::assertStringEndsWith("کلاینتش از پنل سرور هم پاک می‌شود و این کار برگشت ندارد. مشتری خبردار می‌شود.\n💰 سرویس تمام شده است (زمانش گذشته یا حجمش تمام شده)؛ چیزی به کیف پول مشتری برنمی‌گردد.", $this->params(0)['text'], 'the plain delete with the quote\'s reason (told: its panel has not marked it ended yet)');
        self::assertSame(["us:v:{$id}:{$s}", "us:rs:{$id}:{$s}:{$fp}"], $this->callbacks(0), 'no amount offered, none to type');

        // «✏️ مبلغ دیگر» on a card drawn before it ended: the delete as it now stands, nothing asked.
        $this->send($this->press("us:rt:{$id}:{$s}"));
        self::assertSame('💰 سرویس تمام شده است (زمانش گذشته یا حجمش تمام شده)؛ چیزی به کیف پول مشتری برنمی‌گردد.', $this->popup());
        self::assertNull($this->question());
    }

    public function testOfAServiceSwitchedOffTheCustomerIsToldOnlyWithMoneyGoingBack(): void
    {
        [$service] = $this->paidFor();
        $fp = $this->service(RefundQuotes::class)->quote($service)->fingerprint;
        $service->forceFill(['status' => SubscriptionStatus::Disabled])->save();
        $id = $this->ali->id;
        $s = $service->id;

        $this->send($this->press("us:r:{$id}:{$s}"));
        self::assertStringEndsWith('چه مقدار به کیف پول مشتری برگردد؟ مبلغ همان لحظه حذف به کیف پولش می‌رود. اگر مبلغی برگردد مشتری خبردار می‌شود؛ بدون بازگشت وجه به او چیزی گفته نمی‌شود.', $this->params(0)['text']);

        $this->send($this->press("us:rs:{$id}:{$s}:{$fp}"));
        self::assertFalse(Subscription::query()->whereKey($s)->exists());
        self::assertSame([], $this->telegram()->sentTo(self::ALI), 'nothing given back: nobody told, as the card said');
    }

    public function testTheirOwnServiceIsNeitherQuotedNorRefunded(): void
    {
        $boss = $this->boss;
        $mine = $this->mirrored($this->subscription($boss, $this->plan, $this->server, 'boss_1'));
        $this->purchaseOrder($boss, $this->plan, $this->server, ['status' => OrderStatus::Fulfilled, 'subscription_id' => $mine->id, 'fulfilled_at' => now()]);

        foreach (["us:r:{$boss->id}:{$mine->id}", "us:rt:{$boss->id}:{$mine->id}", "us:rg:{$boss->id}:{$mine->id}:60000"] as $press) {
            $this->send($this->press($press));
            self::assertSame(ActorRefusedException::OWN_ACCOUNT, $this->popup(), $press);
        }
        self::assertTrue(Subscription::query()->whereKey($mine->id)->exists());
        self::assertSame('0.00', $boss->balance());
    }

    /**
     * A service bought for the plan's 120,000 — 27 of its 30 GB used on day 3 —, then 30 GB of extra traffic paid 60,000:
     * the purchase has a tenth left, the extra all of it, together 40٪ of the 180,000 paid though the service's own shares
     * read 55٪ of the traffic and 90٪ of the time (R7's breakdown probe).
     *
     * @return array{Subscription, Order, Order}
     */
    private function boughtThenTopped(): array
    {
        $this->extrasOnSale();
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_1'));
        $purchase = $this->purchaseOrder($this->ali, $this->plan, $this->server, [
            'status' => OrderStatus::Fulfilled,
            'subscription_id' => $service->id,
            'amount' => $this->plan->price,
            'fulfilled_at' => now(),
            'delivered_bytes' => $this->plan->trafficBytes(),
            'delivered_hours' => $this->plan->duration_hours,
        ]);
        Carbon::setTestNow(now()->addDays(3));
        $service->forceFill(['upload_bytes' => 0, 'download_bytes' => 27 * Traffic::GIGABYTE])->save();
        FakeProvider::mirror($service);
        $extra = $this->paidExtra($service->refresh(), ExtraKind::Traffic, 30, '60000');

        return [$service->refresh(), $purchase, $extra];
    }

    /**
     * A running service of Ali's bought ten days ago for the plan's 120,000 — 15 of its 30 GB used, twenty of its thirty
     * days left — and its purchase.
     *
     * @return array{Subscription, Order}
     */
    private function paidFor(): array
    {
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_1', [
            'starts_at' => now()->subDays(10),
            'expires_at' => now()->addDays(20),
            'download_bytes' => 15 * Traffic::GIGABYTE,
        ]));
        $purchase = $this->purchaseOrder($this->ali, $this->plan, $this->server, [
            'status' => OrderStatus::Fulfilled,
            'subscription_id' => $service->id,
            'fulfilled_at' => now()->subDays(10),
        ]);

        return [$service, $purchase];
    }
}
