<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Settings\Services\Settings;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RefundBasis;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\RefundQuotes;
use App\Modules\Subscriptions\Services\RefundSettings;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Telegram\Admin\Sections\Sales\SubscriptionRefund;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\Reports\Customers\CustomerServices;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\GiftRows;

/**
 * «بازگشت وجه» with a service's delete in the bot's management (Sales\SubscriptionScreen) and its settings card: the
 * delete of a service with money paid for what it still has shows the server's breakdown and amount, then asks how much
 * goes back — that amount, none, or another typed within what was paid — before the delete's own question, the amount
 * carried through a note and a panel that does not answer; nothing paid is the plain delete with why; what was paid
 * coming to less meanwhile shows the refund afresh. «🔙 بازگشت وجه», reached from «کیف پول», sets the rule and the fee.
 */
final class SalesSubscriptionRefundsTest extends BotTestCase
{
    use GiftRows;

    private User $ali;
    private Server $server;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-01 12:00:00');
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->fakePanel();
        $this->withoutQr();
        $this->ali = $this->customer(['telegram_id' => 1001, 'first_name' => 'Ali', 'username' => 'ali_r']);
        $this->server = $this->fakeServer();
        $this->plan = $this->plan();
    }

    public function testTheDeleteShowsWhatWouldGoBackAndGivesItBack(): void
    {
        $this->owner();
        [$service, $purchase] = $this->paidFor();
        $fp = $this->fingerprint($service);
        $id = $service->id;

        $this->send($this->tap(Nav::to('sbv', 'de', $id), chat: self::OWNER));
        $screen = $this->said()[0];
        foreach (['پرداخت دوره فعلی: ۱۲۰٬۰۰۰ تومان', 'حجم پرداختی باقی‌مانده: ۵۰٪', 'زمان پرداختی باقی‌مانده: ۶۷٪', 'سهم برگشتی: ۵۰٪ · کمتر حجم و زمان باقی‌مانده', '▫️ ' . Fmt::id($purchase->id) . ' خرید: ۵۰٪ از ۱۲۰٬۰۰۰ تومان = ۶۰٬۰۰۰ تومان', 'کارمزد: ندارد', 'مبلغ محاسبه‌شده: <b>۶۰٬۰۰۰ تومان</b>', "</blockquote>\nℹ️ هر سفارش به اندازه باقی‌مانده آنچه خودش آورده حساب می‌شود؛ جمع مبلغ‌های بعد از «=» مبلغ برگشتی پیش از کسر کارمزد است."] as $fact) {
            self::assertStringContainsString($fact, $screen, $fact);
        }
        self::assertSame([Nav::to('sbv', 'der', $id, 60000, $fp), Nav::to('sbv', 'der', $id, 0, $fp), Nav::to('sbv', 'dea', $id), Nav::to('sbv', 'show', $id)], $this->callbacks(0), 'the amount, none too, carried with the quote\'s fingerprint');
        self::assertContains('🗑 حذف و بازگشت ۶۰٬۰۰۰ تومان به کیف پول', $this->buttonLabels(0));
        self::assertTrue(Subscription::query()->whereKey($id)->exists(), 'asked, not done');

        $this->send($this->tap(Nav::to('sbv', 'der', $id, 60000, $fp), chat: self::OWNER));
        self::assertStringContainsString('۶۰٬۰۰۰ تومان به کیف پول مشتری برمی‌گردد و در خبر حذف به او گفته می‌شود.', $this->said()[0]);
        self::assertContains(Nav::to('sbv', 'deg', $id, 60000, $fp), $this->callbacks(0));
        self::assertContains(Nav::to('sbv', 'den', $id, 60000, $fp), $this->callbacks(0));

        $this->send($this->tap(Nav::to('sbv', 'deg', $id, 60000, $fp), chat: self::OWNER));
        self::assertFalse(Subscription::query()->whereKey($id)->exists(), 'deleted through the panel\'s route');
        self::assertSame('60000.00', $this->ali->balance(), 'the amount the server worked out, in the customer\'s wallet');
        self::assertSame(sprintf(RefundQuotes::LINE, 'ali_r_1', Money::format('120000')), WalletTransaction::query()->where('user_id', $this->ali->id)->latest('id')->value('description'));
        self::assertSame('60000.00', $purchase->refresh()->refunded_amount);
        self::assertStringContainsString('۶۰٬۰۰۰ تومان به کیف پول مشتری برگشت', (string) $this->popup());
        self::assertSame([self::text(BotText::ServiceDeletedBySupport, ['client' => 'ali_r_1', 'note' => self::text(BotText::ServiceDeletedRefund, ['amount' => Money::format('60000')])])], $this->telegram()->sentTo(1001), 'the customer told, the amount in the notice');

        // The same yes again (a second tap, an old window): the service is gone, so nothing goes back twice.
        $this->send($this->tap(Nav::to('sbv', 'deg', $id, 60000, $fp), chat: self::OWNER));
        self::assertNotNull($this->popup(), 'refused, in the panel\'s words');
        self::assertSame('60000.00', $this->ali->balance(), 'given back once');
        self::assertSame([], $this->telegram()->sentTo(1001), 'the customer not told again');
    }

    public function testEachCountedOrderSaysItsOwnShareLeftAndWhatItIsWorth(): void
    {
        $this->owner();
        // R7's breakdown probe: 27 of the purchase's 30 GB used on day 3, then 30 GB of extra traffic paid 60,000.
        $this->extrasOnSale();
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1'));
        $purchase = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Fulfilled, 'subscription_id' => $service->id, 'amount' => $this->plan->price, 'fulfilled_at' => now(), 'delivered_bytes' => $this->plan->trafficBytes(), 'delivered_hours' => $this->plan->duration_hours]);
        Carbon::setTestNow(now()->addDays(3));
        $service->forceFill(['upload_bytes' => 0, 'download_bytes' => 27 * Traffic::GIGABYTE])->save();
        FakeProvider::mirror($service);
        $extra = $this->paidExtra($service->refresh(), ExtraKind::Traffic, 30, '60000');

        $this->send($this->tap(Nav::to('sbv', 'de', $service->id), chat: self::OWNER));

        self::assertStringContainsString(implode("\n", [
            'حجم پرداختی باقی‌مانده: ۵۵٪',
            'زمان پرداختی باقی‌مانده: ۹۰٪',
            'سهم برگشتی: ۴۰٪ · کمتر حجم و زمان باقی‌مانده',
            '▫️ ' . Fmt::id($purchase->id) . ' خرید: ۱۰٪ از ۱۲۰٬۰۰۰ تومان = ۱۲٬۰۰۰ تومان',
            '▫️ ' . Fmt::id($extra->id) . ' حجم اضافه: ۱۰۰٪ از ۶۰٬۰۰۰ تومان = ۶۰٬۰۰۰ تومان',
            'کارمزد: ندارد',
            'مبلغ محاسبه‌شده: <b>۷۲٬۰۰۰ تومان</b>',
        ]), $this->said()[0], 'the 40٪ follows from the orders listed, not from the two shares over them');
    }

    public function testAnotherAmountIsTypedWithinWhatWasPaidAndANoteGoesWithIt(): void
    {
        $this->owner();
        [$service] = $this->paidFor();
        $fp = $this->fingerprint($service);
        $id = $service->id;

        $this->send($this->tap(Nav::to('sbv', 'dea', $id), chat: self::OWNER));
        self::assertStringContainsString('مبلغ بازگشت به کیف پول', $this->said()[0]);
        self::assertStringContainsString('از ۰ تا ۱۲۰٬۰۰۰ تومان', $this->said()[0]);
        self::assertContains(Nav::to('sbv', 'de', $id), $this->callbacks(0), '«✖️ انصراف» back to the refund');

        $this->send($this->message('خیلی', chat: self::OWNER));
        self::assertStringContainsString('مبلغ را به تومان و عدد صحیح بنویسید', $this->lastSaid(), 'refused, the question kept');
        $this->send($this->message('۲۰۰ هزار تومان', chat: self::OWNER));
        self::assertStringContainsString('مبلغی بین ۰ تا ۱۲۰٬۰۰۰ تومان بنویسید', $this->lastSaid(), 'never above what was paid');
        self::assertTrue(Subscription::query()->whereKey($id)->exists());

        $this->send($this->message('۴۵٬۰۰۰', chat: self::OWNER));
        self::assertStringContainsString('۴۵٬۰۰۰ تومان به کیف پول مشتری برمی‌گردد', $this->lastSaid(), 'the delete asked with the amount typed');
        self::assertContains(Nav::to('sbv', 'den', $id, 45000, $fp), $this->callbacks($this->windowCall()), 'the fingerprint of the quote the question was asked from, carried');

        $this->send($this->tap(Nav::to('sbv', 'den', $id, 45000, $fp), chat: self::OWNER));
        self::assertStringContainsString('با خبر حذف سرویس و بازگشت وجه می‌بیند', $this->said()[0]);
        $this->send($this->message('درخواست خود مشتری', chat: self::OWNER));

        self::assertFalse(Subscription::query()->whereKey($id)->exists());
        self::assertSame('45000.00', $this->ali->balance());
        self::assertSame([self::text(BotText::ServiceDeletedBySupport, ['client' => 'ali_r_1', 'note' => self::text(BotText::AdminNote, ['comment' => 'درخواست خود مشتری']) . self::text(BotText::ServiceDeletedRefund, ['amount' => Money::format('45000')])])], $this->telegram()->sentTo(1001));
    }

    public function testAServiceThatEndedIsThePlainDeleteSayingWhy(): void
    {
        $this->owner();
        [$service] = $this->paidFor(usedGb: 30);
        $fp = $this->fingerprint($service);
        $id = $service->id;

        $this->send($this->tap(Nav::to('sbv', 'de', $id), chat: self::OWNER));
        self::assertStringContainsString('↩️ سرویس تمام شده است (زمانش گذشته یا حجمش تمام شده)؛ چیزی به کیف پول مشتری برنمی‌گردد.', $this->said()[0], 'all its traffic used: over, the quote\'s reason');
        self::assertContains(Nav::to('sbv', 'deg', $id, 0, $fp), $this->callbacks(0), 'nothing back, and by which quote');
        self::assertNotContains(Nav::to('sbv', 'dea', $id), $this->callbacks(0), 'no amount for a service that is over');

        // «✏️ مبلغ دیگر» on a window kept from before it ended: the delete as it now stands, nothing asked.
        $this->send($this->tap(Nav::to('sbv', 'dea', $id), chat: self::OWNER));
        self::assertStringContainsString('سرویس تمام شده است', $this->said()[0]);
        self::assertStringNotContainsString('مبلغ بازگشت به کیف پول', $this->said()[0]);
    }

    /** The gifts a counted order came with that do not go with the service («هدیه همراه خرید»): said before the amount is chosen. */
    public function testTheDeleteSaysTheGiftsThatStayWithTheCustomer(): void
    {
        $this->owner();
        [$service, $purchase] = $this->paidFor();
        $free = $this->subscription($this->ali, $this->plan, $this->server, 'ali_r_2');
        $freeOrder = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Fulfilled, 'amount' => '0.00', 'pricing' => OrderPricing::Gift, 'subscription_id' => $free->id, 'fulfilled_at' => now()]);
        $code = $this->discountCode('GIFT-ABC234', overrides: ['gifted' => true, 'user_id' => $this->ali->id]);
        $offer = $this->giftOfferRow('نوروز', [
            ['kind' => GiftKind::Days, 'amount' => '5'],
            ['kind' => GiftKind::Service, 'plan_id' => $this->plan->id],
            ['kind' => GiftKind::Code, 'amount' => '20', 'percent' => true],
            ['kind' => GiftKind::Wallet, 'amount' => '20000'],
        ]);
        [$days, $service2, $codes, $credit] = $offer->items->all();
        $this->orderGiftRow($purchase, $days);
        $this->orderGiftRow($purchase, $service2, columns: ['plan_name' => 'Basic', 'gift_order_id' => $freeOrder->id]);
        $this->orderGiftRow($purchase, $codes, columns: ['percent' => true, 'discount_code_id' => $code->id]);
        $this->orderGiftRow($purchase, $credit, OrderGiftStatus::Due);
        $this->orderGiftRow($purchase, $codes, OrderGiftStatus::Due, ['percent' => true, 'code_for_friend' => true]);

        $this->send($this->tap(Nav::to('sbv', 'de', $service->id), chat: self::OWNER));
        $screen = Fmt::plain($this->said()[0]);
        self::assertStringContainsString('پرداخت دوره فعلی: ۱۰۰٬۰۰۰ تومان', $screen, 'the wallet credit off what was paid');
        self::assertStringContainsString('🎁 سرویس رایگان «Basic» و کد ۲۰٪ تخفیف برای خرید یا تمدید بعدی که هدیه سفارش است با حذف سرویس پس گرفته نمی‌شود و برای مشتری می‌ماند.', $screen);
        self::assertStringContainsString('🎁 ۲۰٬۰۰۰ تومان شارژ کیف پول که هدیه سفارش است هنوز داده نشده و داده می‌شود؛ از مبلغ برگشتی کم شده است.', $screen);
        self::assertStringContainsString('🎁 اگر وجهی برگردد، کد ۲۰٪ تخفیف برای خرید اول یک دوست که هدیه سفارش است و هنوز داده نشده، دیگر داده نمی‌شود.', $screen);
        self::assertStringNotContainsString('۵ روز', $screen, 'the days go with the service');

        $this->send($this->tap($this->carrying(Nav::to('sbv', 'der', $service->id, 0)), chat: self::OWNER));
        $this->send($this->tap($this->carrying(Nav::to('sbv', 'deg', $service->id, 0)), chat: self::OWNER));
        self::assertFalse(Subscription::query()->whereKey($service->id)->exists());
        self::assertTrue(Subscription::query()->whereKey($free->id)->exists(), 'as said: the free service stays');
        self::assertTrue($code->refresh()->enabled, 'and the code');
    }

    public function testNothingComputedStillOffersAnotherAmountAndNothingTypedIsThePlainDelete(): void
    {
        $this->owner();
        // Only the traffic left counts, and the service's traffic is unlimited: the rule counts nothing of it.
        $this->service(Settings::class)->set('refunds.basis', 'traffic');
        [$service] = $this->paidFor();
        $fp = $this->fingerprint($service);
        $service->forceFill(['traffic_limit_bytes' => 0])->save();
        $id = $service->id;

        $this->send($this->tap(Nav::to('sbv', 'de', $id), chat: self::OWNER));
        self::assertStringContainsString('مبلغ محاسبه‌شده: <b>۰ تومان</b> · با قاعده بازگشت وجه فروشگاه، چیزی از پرداختی این سرویس حساب نمی‌شود', $this->said()[0], 'nothing, and why');
        self::assertStringContainsString('آخرین خواندن مصرف: هنوز از پنل خوانده نشده؛ با «📥 به‌روزرسانی از پنل» دقیق می‌شود', $this->said()[0]);
        self::assertSame([Nav::to('sbv', 'der', $id, 0, $fp), Nav::to('sbv', 'dea', $id), Nav::to('sbv', 'show', $id)], $this->callbacks(0), 'no «بازگشت ۰ تومان»');

        $this->send($this->tap(Nav::to('sbv', 'dea', $id), chat: self::OWNER));
        $this->send($this->message('0', chat: self::OWNER));
        self::assertStringNotContainsString('به کیف پول مشتری برمی‌گردد', $this->lastSaid());
        self::assertContains(Nav::to('sbv', 'deg', $id, 0, $fp), $this->callbacks($this->windowCall()));
        $this->send($this->tap(Nav::to('sbv', 'deg', $id, 0, $fp), chat: self::OWNER));

        self::assertFalse(Subscription::query()->whereKey($id)->exists());
        self::assertSame('0.00', $this->ali->balance(), 'nothing given back');
    }

    public function testAServiceWithNothingPaidIsThePlainDeleteSayingWhy(): void
    {
        $this->owner();
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1'));

        $this->send($this->tap(Nav::to('sbv', 'de', $service->id), chat: self::OWNER));
        self::assertStringContainsString('↩️ برای این سرویس پرداختی از مشتری فعلی‌اش ثبت نشده است؛ چیزی به کیف پول مشتری برنمی‌گردد.', $this->said()[0], 'the quote\'s reason');
        self::assertNotContains(Nav::to('sbv', 'dea', $service->id), $this->callbacks(0), 'nothing to give back, nothing to type');

        $this->send($this->tap($this->carrying(Nav::to('sbv', 'deg', $service->id, 0)), chat: self::OWNER));
        self::assertFalse(Subscription::query()->whereKey($service->id)->exists());
        self::assertSame('0.00', $this->ali->balance());
    }

    public function testAPanelThatDoesNotAnswerOffersTheDeleteFromTheShopAloneWithNothingGivenBackUnlessAskedApart(): void
    {
        $this->owner();
        [$service] = $this->paidFor();
        $fp = $this->fingerprint($service);
        $id = $service->id;

        FakeProvider::$down = [$this->server->id];
        $this->send($this->tap(Nav::to('sbv', 'deg', $id, 60000, $fp), chat: self::OWNER));
        self::assertStringContainsString('فقط از فروشگاه حذف شود؟', $this->said()[0]);
        self::assertStringContainsString('چون کلاینت کار می‌کند، این حذف وجهی برنمی‌گرداند. اگر با این حال باید ۶۰٬۰۰۰ تومان به کیف پول مشتری برگردد', $this->said()[0], 'the client stays: no refund by default, said why');
        self::assertSame([Nav::to('sbv', 'dex', $id, 0, $fp), Nav::to('sbv', 'dex', $id, 60000, $fp), Nav::to('sbv', 'show', $id)], $this->callbacks(0), 'the plain one first; the amount only apart');
        self::assertContains('🗑 فقط از فروشگاه و بازگشت وجه', $this->buttonLabels(0));
        self::assertSame('0.00', $this->ali->balance(), 'nothing given while the service stays');

        $this->send($this->tap(Nav::to('sbv', 'dex', $id, 60000, $fp), chat: self::OWNER));
        self::assertFalse(Subscription::query()->whereKey($id)->exists());
        self::assertSame('60000.00', $this->ali->balance(), 'asked apart: given');
        self::assertStringContainsString('باید خودتان حذفش کنید؛ ۶۰٬۰۰۰ تومان به کیف پول مشتری برگشت', (string) $this->popup());
    }

    public function testTheDeleteFromTheShopAloneGivesNothingBackUnlessAskedApart(): void
    {
        $this->owner();
        [$service] = $this->paidFor();
        $fp = $this->fingerprint($service);
        $service->forceFill(['claimed_at' => now()->subDays(5)])->save();
        $id = $service->id;

        $this->send($this->tap(Nav::to('sbv', 'der', $id, 60000, $fp), chat: self::OWNER));
        self::assertStringContainsString('«فقط از فروشگاه» وجهی برنمی‌گرداند، چون کلاینت روی پنل می‌ماند و کار می‌کند.', $this->said()[0]);
        self::assertContains(Nav::to('sbv', 'dek', $id, 0, $fp), $this->callbacks(0), 'the shop alone, nothing given back');
        self::assertContains(Nav::to('sbv', 'dek', $id, 60000, $fp), $this->callbacks(0), 'or the amount, asked apart');
        self::assertContains(Nav::to('sbv', 'deg', $id, 60000, $fp), $this->callbacks(0), 'the full delete keeps the amount picked');

        $this->send($this->tap(Nav::to('sbv', 'dek', $id, 0, $fp), chat: self::OWNER));
        self::assertFalse(Subscription::query()->whereKey($id)->exists());
        self::assertSame('0.00', $this->ali->balance());
    }

    public function testTheDeleteFromTheShopAloneGivesTheAmountWhenAskedApart(): void
    {
        $this->owner();
        [$service] = $this->paidFor();
        $fp = $this->fingerprint($service);
        $service->forceFill(['claimed_at' => now()->subDays(5)])->save();
        $id = $service->id;

        $this->send($this->tap(Nav::to('sbv', 'dek', $id, 60000, $fp), chat: self::OWNER));

        self::assertFalse(Subscription::query()->whereKey($id)->exists());
        self::assertSame([], FakeProvider::$deleted, 'its client kept on the panel');
        self::assertSame('60000.00', $this->ali->balance(), 'asked apart: given');
        self::assertStringContainsString('فقط از فروشگاه حذف شد', (string) $this->popup());
        self::assertStringContainsString('۶۰٬۰۰۰ تومان به کیف پول مشتری برگشت', (string) $this->popup());
    }

    public function testWhatWasPaidComingToLessMeanwhileShowsTheRefundAfresh(): void
    {
        $this->owner();
        [$service, $purchase] = $this->paidFor();
        $fp = $this->fingerprint($service);
        $id = $service->id;

        // Its purchase refunded in full since the amount was picked: nothing of it counts any more.
        $purchase->forceFill(['status' => OrderStatus::Refunded])->save();
        $this->send($this->tap(Nav::to('sbv', 'deg', $id, 60000, $fp), chat: self::OWNER));

        self::assertStringContainsString('پرداختی از مشتری فعلی‌اش ثبت نشده است', (string) $this->popup(), 'the server\'s refusal');
        self::assertTrue(Subscription::query()->whereKey($id)->exists(), 'nothing deleted');
        self::assertSame('0.00', $this->ali->balance());
        self::assertStringContainsString('برای این سرویس پرداختی از مشتری فعلی‌اش ثبت نشده است', $this->lastSaid(), 'the delete asked again, as it now stands');
        self::assertNotSame($this->carrying(Nav::to('sbv', 'deg', $id, 0)), Nav::to('sbv', 'deg', $id, 0, $fp), 'by the quote now');
    }

    public function testAnAmountChosenOfASumThatChangedSinceIsRefusedAndTheRefundShownAfresh(): void
    {
        $this->owner();
        [$service] = $this->paidFor();
        $fp = $this->fingerprint($service);
        $id = $service->id;

        // Picked of another quote (a renewal delivered since, say, or another order counted in place of one), or carrying none.
        foreach ([Nav::to('sbv', 'deg', $id, 50000, '0000000000') => sprintf(SubscriptionActions::QUOTE_STALE, Money::format('120000'), Money::format('60000')), Nav::to('sbv', 'deg', $id, 50000) => Words::CHANGED_SINCE] as $tap => $refusal) {
            $this->send($this->tap($tap, chat: self::OWNER));
            self::assertSame($refusal, $this->popup(), $tap);
            self::assertTrue(Subscription::query()->whereKey($id)->exists(), "{$tap}: nothing deleted");
            self::assertSame('0.00', $this->ali->balance(), "{$tap}: nothing given back");
            self::assertContains(Nav::to('sbv', 'der', $id, 60000, $fp), $this->callbacks($this->windowCall()), "{$tap}: the refund as it now stands");
        }
    }

    public function testAQuoteThatCannotBeReadIsSaidSoNeverAsAnAmountOfNothing(): void
    {
        $this->owner();
        [$service, $purchase] = $this->paidFor();
        $id = $service->id;

        // The question asked while the quote reads; then it no longer does (an order whose amount is no number: a 500).
        $this->send($this->tap(Nav::to('sbv', 'dea', $id), chat: self::OWNER));
        self::assertStringContainsString('از ۰ تا ۱۲۰٬۰۰۰ تومان', $this->said()[0]);
        Order::query()->whereKey($purchase->id)->toBase()->update(['amount' => 'x']);

        $this->send($this->message('۴۵٬۰۰۰', chat: self::OWNER));
        self::assertStringContainsString('مبلغ قابل بازگشت الان خوانده نشد؛ کمی بعد دوباره بفرستید، یا ۰ بنویسید تا بدون بازگشت وجه حذف شود.', $this->lastSaid());
        self::assertStringNotContainsString('پولی پرداخت نشده', $this->lastSaid(), 'something was paid: never said it was not');
        $this->send($this->message('0', chat: self::OWNER));
        self::assertNotSame('', $this->carrying(Nav::to('sbv', 'deg', $id, 0)), '0 still deletes without a refund');

        // «✏️ مبلغ دیگر» pressed now: the delete as it stands, why nothing goes back — never «از ۰ تا ۰ تومان».
        $this->send($this->tap(Nav::to('sbv', 'dea', $id), chat: self::OWNER));
        self::assertStringContainsString('↩️ مبلغ قابل بازگشت خوانده نشد؛ سرویس بدون بازگشت وجه حذف می‌شود.', $this->said()[0]);
        self::assertStringNotContainsString('از ۰ تا ۰', $this->said()[0]);
        self::assertContains(Nav::to('sbv', 'deg', $id, 0, '-'), $this->callbacks(0), 'asked by no quote, said as such');
        self::assertTrue(Subscription::query()->whereKey($id)->exists(), 'asked, not done');
    }

    public function testAnAmountIsWholeTomanRoundedDownByBcmath(): void
    {
        $whole = new \ReflectionMethod(CustomerServices::class, 'whole');
        foreach (['120000.99' => 120000, '120000.00' => 120000, '0.50' => 0, '-5.00' => 0, '9007199254740993.00' => 9007199254740993] as $amount => $toman) {
            self::assertSame($toman, SubscriptionRefund::toman((string) $amount), (string) $amount);
            self::assertSame($toman, $whole->invoke(null, (string) $amount), "the report group's card: {$amount}");
        }
        foreach ([null, '', 'x', '1e5'] as $none) {
            self::assertSame(0, SubscriptionRefund::toman($none), var_export($none, true));
        }
        self::assertSame([12, 120000], [SubscriptionRefund::toman(12.5), SubscriptionRefund::toman(120000)], 'a number the API answered');

        // A breakdown lists so many counted orders one by one, the rest in a number.
        // The rest with what they are worth together, so the worths on screen still add up to the share.
        $worths = array_fill(0, SubscriptionRefund::ORDERS_SHOWN, '1000.00');
        self::assertSame([null, 'و ۲ سفارش دیگر = ۳۰٬۰۰۰ تومان'], [SubscriptionRefund::moreOrders($worths), SubscriptionRefund::moreOrders([...$worths, '12000.00', '18000.00'])]);
        // Each share to one decimal, as the panel shows it.
        self::assertSame('حجم اضافه: ۳۳٫۳٪ از ۶۰٬۰۰۰ تومان = ۱۹٬۹۹۸ تومان', SubscriptionRefund::orderWorth('extra_traffic', '60000.00', '0.3333', '19998.00'));
        self::assertSame('خرید: ۱۶٫۷٪ از ۱۲۰٬۰۰۰ تومان = ۲۰٬۰۰۰ تومان', SubscriptionRefund::orderWorth('purchase', '120000.00', '0.1666', '20000.00'));
        self::assertSame('تمدید: ۱۰۰٪ از ۱۲۰٬۰۰۰ تومان = ۱۲۰٬۰۰۰ تومان', SubscriptionRefund::orderWorth('renewal', '120000.00', '1.0000', '120000.00'));
        foreach (['der', 'deg', 'den', 'dek', 'dex'] as $action) {
            self::assertLessThanOrEqual(64, strlen(Nav::to('sbv', $action, 9_999_999_999, 999_999_999_999, 'abcdefghij')), $action);
        }
    }

    public function testTheRefundCardIsReachedFromTheWalletCardAndSetsTheRuleAndTheFee(): void
    {
        $this->owner(UserRole::Admin);
        $settings = $this->service(RefundSettings::class);

        $this->send($this->tap(Nav::to('bsw'), chat: self::OWNER));
        self::assertContains(Nav::to('bsb'), $this->callbacks(0), 'the wallet section\'s second card, as the panel has it');

        $this->send($this->tap(Nav::to('bsb'), chat: self::OWNER));
        $card = $this->said()[0];
        foreach (['مبنای محاسبه', 'کمتر حجم و زمان باقی‌مانده', 'کسر کارمزد', 'بدون کارمزد'] as $word) {
            self::assertStringContainsString($word, $card, $word);
        }
        self::assertContains(Nav::to('bsw'), $this->callbacks(0), 'back to «کیف پول»');

        $this->send($this->tap(Nav::to('bsb', 'e', 0), chat: self::OWNER));
        self::assertStringContainsString('هر چقدر هم حجم مصرف شده باشد', $this->said()[0], 'each rule\'s meaning over its choices');
        self::assertSame(['✅ کمتر حجم و زمان باقی‌مانده', 'فقط زمان باقی‌مانده', 'فقط حجم باقی‌مانده'], array_slice($this->buttonLabels(0), 0, 3));
        $this->send($this->tap(Nav::to('bsb', 'c', 0, 1), chat: self::OWNER));
        self::assertSame(RefundBasis::Time, $settings->basis(), 'saved through the panel\'s route');

        $this->send($this->tap(Nav::to('bsb', 'e', 1), chat: self::OWNER));
        // The panel's hint in the bot's digits; its «حداکثر 100» is the question's own range line, as every number's.
        self::assertStringContainsString("این درصد از مبلغ محاسبه‌شده کم می‌شود؛ ۰ یعنی بدون کارمزد.\n", $this->said()[0]);
        self::assertStringContainsString('محدوده: از ۰ تا ۱۰۰ درصد', $this->said()[0], 'the fee\'s range in its question');
        $this->send($this->message('۱۵۰', chat: self::OWNER));
        self::assertSame(0, $settings->feePercent(), 'refused by the panel\'s rule: at most 100');
        $this->send($this->message('۳', chat: self::OWNER));
        self::assertSame(3, $settings->feePercent());
        self::assertStringContainsString('۳٪ از مبلغ محاسبه‌شده کم می‌شود', $this->lastSaid());
    }

    /** The fingerprint of what deleting the service would give back now, as the bot's buttons carry it. */
    private function fingerprint(Subscription $service): string
    {
        return $this->service(RefundQuotes::class)->quote($service->refresh())->fingerprint;
    }

    /**
     * A running service of Ali's bought ten days ago for the plan's 120,000 — `$usedGb` of its 30 GB used, twenty of its
     * thirty days left — and its purchase.
     *
     * @return array{Subscription, Order}
     */
    private function paidFor(int $usedGb = 15): array
    {
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_r_1', [
            'starts_at' => now()->subDays(10),
            'expires_at' => now()->addDays(20),
            'download_bytes' => $usedGb * Traffic::GIGABYTE,
        ]));
        $purchase = $this->purchaseOrder($this->ali, $this->plan, $this->server, [
            'status' => OrderStatus::Fulfilled,
            'subscription_id' => $service->id,
            'fulfilled_at' => now()->subDays(10),
        ]);

        return [$service, $purchase];
    }
}
