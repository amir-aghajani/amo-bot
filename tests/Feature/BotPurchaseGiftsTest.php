<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Enums\ManualPayment;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\ManualOrders;
use App\Modules\Orders\Services\OrderActions;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Tasks\ResumeDeliveriesTask;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Rewards\DTO\GiftDeal;
use App\Modules\Rewards\DTO\GiftLine;
use App\Modules\Rewards\DTO\GiftPromise;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Enums\GiftVoid;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Tasks\GiveGiftsTask;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ServiceReminders;
use App\Modules\Subscriptions\Tasks\AutoRenewTask;
use App\Modules\Telegram\Api\Limits;
use App\Modules\Telegram\Handlers\DiscountCodeHandler;
use App\Modules\Telegram\Handlers\GiftChoiceHandler;
use App\Modules\Telegram\Handlers\PurchaseHandler;
use App\Modules\Telegram\Handlers\RenewalHandler;
use App\Modules\Telegram\Handlers\SubscriptionHandler;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Models\TelegramSession;
use App\Modules\Telegram\Notifications\GiftLines;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Telegram\Notifications\ServiceDelivery;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Texts\TelegramHtml;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Users\Models\User;
use App\Support\Prices\PriceStyle;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Tests\BotTestCase;
use Tests\Fakes\FakePackageDriver;
use Tests\Fakes\FakeProvider;
use Tests\Support\FakeTelegram;
use Tests\Support\GiftRows;

/**
 * «هدیه همراه خرید» as the bot's customer meets it: the plan's button marked, its details and its checkout saying what comes
 * with it — a gift of a choice picked there by a tap and kept while the checkout is —, nothing ordered on gifts it did not
 * show, the renewal's the same, an early renewal's told where it is decided; then what was given, under the delivery, and a
 * free service by its own card after the order's, once, whichever way the order was paid and delivered.
 */
final class BotPurchaseGiftsTest extends BotTestCase
{
    use GiftRows;

    private const DAYS = ['kind' => GiftKind::Days, 'amount' => '5'];
    private const TRAFFIC = ['kind' => GiftKind::Traffic, 'amount' => '10'];
    private const DEVICES = ['kind' => GiftKind::Devices, 'amount' => '1'];
    private const WALLET = ['kind' => GiftKind::Wallet, 'amount' => '20000'];
    private const CODE = ['kind' => GiftKind::Code, 'amount' => '20', 'percent' => true, 'max_amount' => '50000', 'code_days' => 14, 'code_for_friend' => true];

    private User $ali;
    private Server $server;
    private Plan $plan;
    /** The free service's: a week, 5 GB. */
    private Plan $week;
    private PaymentMethod $wallet;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-01 12:00:00');
        $this->withoutQr();
        $this->server = $this->sellingServer();
        $this->plan = $this->plan([], $this->server);
        $this->week = $this->plan(['name' => 'یک‌هفته‌ای', 'price' => '40000.00', 'duration_hours' => 168, 'traffic_gb' => 5], $this->server);
        $this->ali = $this->wallet($this->customer(['username' => 'ali']), '500000');
        $this->wallet = $this->walletMethod();
    }

    public function testAPlanThatSurelyBringsAGiftIsMarkedAtTheEndOfItsButtonWhateverItsWording(): void
    {
        $this->offer([self::DAYS]);

        $this->send($this->tap(MainMenu::PLANS));
        [$month, $week] = array_column(array_merge(...$this->inlineKeyboard(0)), 'text');
        self::assertStringEndsWith('تومان 🎁', $month);
        self::assertStringEndsWith('تومان', $week, 'no offer names it');

        $this->service(BotTexts::class)->save(BotText::PlanButton, '%plan%');
        $this->service(BotTexts::class)->save(BotText::GiftMark, '<b>هدیه</b>');
        $this->send($this->tap(MainMenu::PLANS));
        self::assertSame('یک‌ماهه هدیه', $this->inlineKeyboard(0)[0][0]['text'], 'a button is plain text');

        $this->service(BotTexts::class)->save(BotText::GiftMark, '');
        $this->send($this->tap(MainMenu::PLANS));
        self::assertSame('یک‌ماهه', $this->inlineKeyboard(0)[0][0]['text'], 'the mark emptied');
    }

    public function testWhatOnlySomeServersBringIsSaidSoAndDoesNotMarkThePlan(): void
    {
        $registry = $this->service(ProviderRegistry::class);
        $registry->register(new FakePackageDriver());
        try {
            $packages = $this->fakeServer('هلند', ['driver' => FakePackageDriver::KEY]);
            $plan = $this->plan(['name' => 'دو‌سروره'], $this->server);
            $this->planEntry($plan, $packages, [$this->inbound($packages, 'gold', ['package_bytes' => 30 * Traffic::GIGABYTE, 'package_days' => 30, 'package_ip_limit' => 1])->id]);
            $this->giftOfferRow('هدیه روز', [self::DAYS], ['plan_ids' => [$plan->id]]);

            $this->send($this->tap(MainMenu::PLANS));
            self::assertStringNotContainsString('🎁', $this->inlineKeyboard(0)[2][0]['text']);
            $this->send($this->tap(PurchaseHandler::planCallback($plan->id)));
            self::assertStringContainsString("🎁 هدیه فقط روی بعضی سرورها:\n• هدیه روز: ۵ روز زمان اضافه\n\n", $this->lastSaid());
            self::assertStringNotContainsString('هدیه همراه این خرید', $this->lastSaid());

            $this->giftOfferRow('هدیه اعتبار', [self::WALLET, self::TRAFFIC], ['plan_ids' => [$plan->id]]);
            $this->send($this->tap(MainMenu::PLANS));
            self::assertStringEndsWith('🎁', $this->inlineKeyboard(0)[2][0]['text'], 'one on every server is enough');
            $this->send($this->tap(PurchaseHandler::planCallback($plan->id)));
            self::assertStringContainsString("🎁 <b>هدیه همراه این خرید:</b>\n• هدیه اعتبار: ۲۰٬۰۰۰ تومان شارژ کیف پول\n\n🎁 هدیه فقط روی بعضی سرورها:\n• هدیه روز: ۵ روز زمان اضافه\n• هدیه اعتبار: ۱۰ گیگابایت حجم اضافه\n\n", $this->lastSaid(), 'an offer that gives all its gifts, each where it belongs');

            GiftOffer::query()->update(['mode' => GiftMode::Random->value]);
            $this->send($this->tap(PurchaseHandler::planCallback($plan->id)));
            self::assertStringContainsString("🎁 هدیه فقط روی بعضی سرورها:\n• هدیه روز: ۵ روز زمان اضافه\n• 🎲 هدیه اعتبار، یکی از این‌ها به قید قرعه: ۲۰٬۰۰۰ تومان شارژ کیف پول یا ۱۰ گیگابایت حجم اضافه\n• هدیه اعتبار: ۲۰٬۰۰۰ تومان شارژ کیف پول\n\n", $this->lastSaid(), 'a lucky box as each server has it');
        } finally {
            $registry->unregister(FakePackageDriver::KEY);
        }
    }

    public function testThePlansDetailsSayEachOfferByItsNameItsFirstPurchaseAndItsEnd(): void
    {
        $this->week->forceFill(['name' => '1 Week'])->save();
        $this->offer([self::DAYS, self::CODE]);
        $this->offer([self::TRAFFIC, $this->free()], 'هدیه <انتخابی>', ['mode' => GiftMode::Choice, 'first_purchase_only' => true, 'ends_at' => '2026-11-10 12:00:00']);
        $this->offer([self::TRAFFIC, self::WALLET], 'Nowruz box', ['mode' => GiftMode::Random]);

        $this->send($this->tap(PurchaseHandler::planCallback($this->plan->id)));

        self::assertStringContainsString(implode("\n", [
            '🎁 <b>هدیه همراه این خرید:</b>',
            '• هدیه نوروز: ۵ روز زمان اضافه و کد ۲۰٪ تخفیف تا سقف ۵۰٬۰۰۰ تومان برای خرید اول یک دوست با ۱۴ روز مهلت',
            "• هدیه &lt;انتخابی&gt;، یکی به انتخاب شما: ۱۰ گیگابایت حجم اضافه یا سرویس رایگان «\u{200F}\u{2068}1 Week\u{2069}» (فقط برای خرید اول، تا ۱۹ آبان ۱۴۰۵، ۱۵:۳۰)",
            "• 🎲 \u{200F}\u{2068}Nowruz box\u{2069}، یکی از این‌ها به قید قرعه: ۱۰ گیگابایت حجم اضافه یا ۲۰٬۰۰۰ تومان شارژ کیف پول",
        ]) . "\n\n", $this->lastSaid());
    }

    public function testManyGiftsNeverMakeAMessageTelegramWouldNotTake(): void
    {
        $this->plan->forceFill(['description' => str_repeat('توضیح ', 300), 'checkout_note' => str_repeat('یادداشت ', 60)])->save();
        $this->week->forceFill(['name' => trim(str_repeat('پلن ', 15))])->save();
        foreach (range(1, 7) as $n) {
            $this->offer(array_fill(0, 10, $this->free()), str_repeat('بهاره ', 8) . $n, ['ends_at' => '2026-12-01 12:00:00', 'on_renewal' => true, 'early_days' => $n % 2]);
        }
        $service = $this->running(6);

        foreach ([PurchaseHandler::planCallback($this->plan->id), $this->checkoutOf($this->plan, $this->server), SubscriptionHandler::serviceCallback($service->id), RenewalHandler::checkoutCallback($service->id)] as $screen) {
            $this->send($this->tap($screen));
            self::assertLessThanOrEqual(Limits::MESSAGE, TelegramHtml::visibleLength($this->lastSaid()), $screen);
            self::assertMatchesRegularExpression('/\n• .*بهاره 1: سرویس رایگان.* و [۰-۹] هدیه دیگر.*\n(• .*\n)*• و [۰-۹] هدیه دیگر/u', $this->lastSaid(), $screen);
        }
    }

    public function testAPlansTextWithNoRoomLeftSaysNoGiftsNorCountsAny(): void
    {
        $promise = new GiftPromise([new GiftDeal(1, 'هدیه نوروز', GiftMode::All, [new GiftLine(GiftKind::Days, 1, '5')])]);

        $said = $this->service(GiftLines::class)->ofPlan([$this->server->id => $promise], PriceStyle::canonical(), str_repeat('x', Limits::MESSAGE - 50));

        self::assertSame('', $said->html, 'nor «one more gift» that no server has');
    }

    public function testTheCheckoutSaysItsGiftsInTheCustomersMoneyAndAPercentFollowsTheCode(): void
    {
        $this->discountCode('NIMEH', 50);
        $this->offer([['kind' => GiftKind::Wallet, 'amount' => '10', 'percent' => true]]);
        $checkout = $this->checkoutOf($this->plan, $this->server);

        $this->send($this->tap($checkout));
        self::assertStringEndsWith("🎁 <b>هدیه این سفارش:</b>\n• هدیه نوروز: ۱۲٬۰۰۰ تومان شارژ کیف پول", $this->lastSaid());

        $this->send($this->tap(DiscountCodeHandler::askCallback($checkout)));
        $this->send($this->message('NIMEH'));
        self::assertStringEndsWith("🎁 <b>هدیه این سفارش:</b>\n• هدیه نوروز: ۶٬۰۰۰ تومان شارژ کیف پول", $this->lastSaid(), 'under the lines of the price');

        $this->botSettings('prices', ['price_custom_currency' => 'toman', 'price_custom_zeros' => 3, 'price_custom_unit' => 'هزار تومان', 'price_bot_messages' => 'custom']);
        $this->send($this->tap($checkout));
        self::assertStringEndsWith('• هدیه نوروز: ۶ هزار تومان شارژ کیف پول', $this->lastSaid());
    }

    public function testAGiftIsPickedByATapAndKeptThroughEveryStepUnderTheCheckout(): void
    {
        $this->discountCode('NIMEH', 50);
        $choice = $this->offer([self::TRAFFIC, $this->free()], 'هدیه انتخابی', ['mode' => GiftMode::Choice]);
        $second = $this->offer([self::DAYS, self::WALLET], 'هدیه دوم', ['mode' => GiftMode::Choice]);
        [$traffic, $free] = [$choice->items[0]->id, $choice->items[1]->id];
        [$days, $credit] = [$second->items[0]->id, $second->items[1]->id];
        $checkout = $this->checkoutOf($this->plan, $this->server);
        $rows = fn(): array => array_values(array_filter(array_column(array_merge(...$this->inlineKeyboard($this->windowCall())), 'text', 'callback_data'), static fn(string $data): bool => str_starts_with($data, GiftChoiceHandler::PREFIX), ARRAY_FILTER_USE_KEY));

        $this->send($this->tap($checkout));
        self::assertSame(['✅ ۱۰ گیگابایت حجم اضافه', '🎁 سرویس رایگان «یک‌هفته‌ای»', '✅ ۵ روز زمان اضافه', '🎁 ۲۰٬۰۰۰ تومان شارژ کیف پول'], $rows(), 'a row each, the first of each picked');
        self::assertSame([GiftChoiceHandler::pickCallback($traffic, $checkout), GiftChoiceHandler::pickCallback($free, $checkout)], array_values(array_filter($this->callbacks(0), static fn(string $data): bool => str_starts_with($data, GiftChoiceHandler::PREFIX . $traffic . ':') || str_starts_with($data, GiftChoiceHandler::PREFIX . $free . ':'))));

        $this->send($this->tap(GiftChoiceHandler::pickCallback($free, $checkout)));
        $this->send($this->tap(GiftChoiceHandler::pickCallback($credit, $checkout)));
        $picked = ['🎁 ۱۰ گیگابایت حجم اضافه', '✅ سرویس رایگان «یک‌هفته‌ای»', '🎁 ۵ روز زمان اضافه', '✅ ۲۰٬۰۰۰ تومان شارژ کیف پول'];
        self::assertSame($picked, $rows());
        self::assertStringContainsString("• هدیه انتخابی: سرویس رایگان «یک‌هفته‌ای» (با دکمه‌های زیر می‌توانید عوضش کنید)\n• هدیه دوم: ۲۰٬۰۰۰ تومان", $this->lastSaid());

        // The code's screen and back with one; the name's and back with one.
        $this->send($this->tap(DiscountCodeHandler::askCallback($checkout)));
        $this->send($this->message('NIMEH'));
        self::assertSame($picked, $rows(), 'after a code');
        $this->send($this->tap($checkout));
        self::assertSame($picked, $rows(), 'and drawn again');

        // Another checkout asks for its own; this one's is forgotten with it.
        $other = $this->plan(['name' => 'سه‌ماهه'], $this->server);
        GiftOffer::query()->update(['plan_ids' => json_encode([$this->plan->id, $other->id])]);
        $this->send($this->tap($this->checkoutOf($other, $this->server)));
        self::assertSame('✅ ۱۰ گیگابایت حجم اضافه', $rows()[0]);

        // Paid: ordered with what is picked, and forgotten.
        $this->send($this->tap(GiftChoiceHandler::pickCallback($free, $this->checkoutOf($other, $this->server))));
        $this->send($this->tap($this->pay()));
        $order = Order::query()->where('user_id', $this->ali->id)->where('plan_id', $other->id)->sole();
        self::assertSame([(string) $free, OrderStatus::Fulfilled], [$order->gift_picks, $order->status]);
        self::assertSame([$free, $days], $order->gifts()->pluck('gift_item_id')->all(), 'the other offer\'s first');
        self::assertNull(TelegramSession::query()->where('chat_id', self::CHAT)->firstOrFail()->data['_gift_choice'] ?? null);
    }

    public function testAnUnpaidOrdersPickComesBackWithIt(): void
    {
        $choice = $this->offer([self::TRAFFIC, self::WALLET], 'هدیه انتخابی', ['mode' => GiftMode::Choice]);
        $card = $this->cardMethod();
        $checkout = $this->checkoutOf($this->plan, $this->server);
        $this->send($this->tap($checkout));
        $this->send($this->tap(GiftChoiceHandler::pickCallback($choice->items[1]->id, $checkout)));
        $this->send($this->tap($this->pay($card)));
        $order = Order::query()->sole();
        self::assertSame([OrderStatus::Pending, (string) $choice->items[1]->id], [$order->status, $order->gift_picks]);

        // The chat went elsewhere meanwhile.
        $this->send($this->tap($this->checkoutOf($this->week, $this->server)));
        $this->send($this->tap(PurchaseHandler::reopenCallback($order->id)));
        self::assertStringContainsString('هدیه انتخابی: ۲۰٬۰۰۰ تومان شارژ کیف پول', $this->lastSaid());

        $this->send($this->tap($this->pay()));
        self::assertSame([$order->id, OrderStatus::Fulfilled], [Order::query()->sole()->id, $order->refresh()->status], 'that very order');
    }

    public function testAGiftNoLongerOfferedIsNotPickedAndAnUnknownCheckoutIsAnyUnknownButton(): void
    {
        $choice = $this->offer([self::TRAFFIC, self::WALLET, self::DAYS], 'هدیه انتخابی', ['mode' => GiftMode::Choice]);
        $checkout = $this->checkoutOf($this->plan, $this->server);
        $this->send($this->tap(GiftChoiceHandler::pickCallback($choice->items[1]->id, $checkout)));
        $choice->items[1]->delete();

        $this->send($this->tap($checkout));
        self::assertStringContainsString('هدیه انتخابی: ۱۰ گیگابایت', $this->lastSaid());
        $this->send($this->tap(GiftChoiceHandler::pickCallback(999, $checkout)));
        self::assertStringContainsString('هدیه انتخابی: ۱۰ گیگابایت', $this->lastSaid(), 'no gift of its offers');

        // One left: nothing to choose, and nothing said of choosing.
        $choice->items[2]->delete();
        $this->send($this->tap($checkout));
        self::assertStringEndsWith('• هدیه انتخابی: ۱۰ گیگابایت حجم اضافه', $this->lastSaid());
        self::assertSame([], array_filter($this->callbacks(0), static fn(string $data): bool => str_starts_with($data, GiftChoiceHandler::PREFIX)));

        $this->send($this->tap(GiftChoiceHandler::PREFIX . '1:nothing:1'));
        self::assertSame(self::text(BotText::Unknown), $this->lastSaid());
    }

    public function testNothingIsOrderedOnGiftsTheCheckoutDidNotShow(): void
    {
        $card = $this->cardMethod();
        $checkout = $this->checkoutOf($this->plan, $this->server);
        // A checkout drawn before the offer began: its buttons say nothing of gifts.
        $this->send($this->tap($checkout));
        $before = [$this->pay(), $this->pay($card)];
        $offer = $this->offer([self::DAYS, self::WALLET], overrides: ['mode' => GiftMode::Choice]);

        foreach ($before as $button) {
            $this->refusedAndRedrawn($button, 'هدیه نوروز: ۵ روز زمان اضافه');
        }

        // Another gift picked in another copy of the checkout.
        $old = [$this->pay(), $this->pay($card)];
        $this->send($this->tap(GiftChoiceHandler::pickCallback($offer->items[1]->id, $checkout)));
        $new = $this->pay();
        foreach ($old as $button) {
            $this->refusedAndRedrawn($button, 'هدیه نوروز: ۲۰٬۰۰۰ تومان');
        }

        // The offer over while they read it.
        $offer->forceFill(['enabled' => false])->save();
        $this->refusedAndRedrawn($new, null);
        self::assertSame(0, Order::query()->count());
        self::assertSame('500000.00', $this->ali->balance());

        $this->send($this->tap($this->pay()));
        self::assertSame(OrderStatus::Fulfilled, Order::query()->sole()->status, 'what it shows now');
    }

    public function testACheckoutDrawnAgainAsAnotherWasOnScreenSaysItsGiftsAreOthers(): void
    {
        $offer = $this->offer([self::DAYS, self::WALLET], overrides: ['mode' => GiftMode::Choice, 'plan_ids' => null]);
        $checkout = $this->checkoutOf($this->plan, $this->server);
        $other = $this->checkoutOf($this->week, $this->server);

        // The second gift picked at one checkout; then another opened, whose picks are its own.
        $this->send($this->tap(GiftChoiceHandler::pickCallback($offer->items[1]->id, $checkout)));
        $second = $this->pay();
        $this->send($this->tap(GiftChoiceHandler::pickCallback($offer->items[0]->id, $other)));
        $this->refusedAndRedrawn($second, 'هدیه نوروز: ۵ روز زمان اضافه');

        // The first picked, which it gives unasked too: drawn again, with nothing to say.
        $this->send($this->tap(GiftChoiceHandler::pickCallback($offer->items[0]->id, $checkout)));
        $first = $this->pay();
        $this->send($this->tap($other));
        $this->send($this->tap($first));
        self::assertNull($this->popup());
        self::assertSame(0, Order::query()->count(), 'an older checkout is seen again before the wallet pays it');
    }

    public function testEveryButtonThatCarriesGiftsFitsTelegramsSixtyFourBytes(): void
    {
        $id = 88_888_888;
        $gifts = str_repeat('f', 12);
        $checkout = PurchaseHandler::serverCallback($id, $id);
        $renewal = RenewalHandler::checkoutCallback($id, 9999, $id, RenewalMethod::cases()[0]);
        foreach ([
            CallbackData::build($checkout, $id, $gifts),
            GiftChoiceHandler::pickCallback($id, $checkout),
            GiftChoiceHandler::pickCallback($id, $renewal),
            CallbackData::build(DiscountCodeHandler::PREFIX, 'o', $id, $renewal),
            RenewalHandler::payCallback($id, 9999, $id, $id, RenewalMethod::cases()[0], str_repeat('a', 8), $gifts),
        ] as $data) {
            self::assertLessThanOrEqual(CallbackData::MAX_BYTES, strlen($data), $data);
        }
    }

    public function testTheDeliverySaysEachGiftAndTheFreeServiceFollowsByItsOwnCard(): void
    {
        $this->offer([self::DAYS, self::DEVICES, self::WALLET, self::CODE, $this->free()]);
        $this->offer([self::TRAFFIC], 'جعبه نوروز', ['mode' => GiftMode::Random]);
        $this->send($this->tap($this->checkoutOf($this->plan, $this->server)));
        $this->send($this->tap($this->pay()));

        [$own, $free] = $this->said();
        $code = Order::query()->orderBy('id')->firstOrFail()->gifts()->where('kind', GiftKind::Code->value)->sole()->discountCode?->code;
        self::assertStringContainsString('⏳ مدت زمان: ۳۵ روز', $own);
        self::assertStringEndsWith(implode("\n", [
            '🎁 <b>هدیه این سفارش:</b>',
            '• ۵ روز زمان اضافه و ۱ کاربر اضافه (روی همین سرویس اعمال شد)',
            '• ۲۰٬۰۰۰ تومان شارژ کیف پول',
            "• کد ۲۰٪ تخفیف تا سقف ۵۰٬۰۰۰ تومان برای خرید اول یک دوست: <code>{$code}</code> (تا ۲۴ آبان ۱۴۰۵)",
            '👥 این کد را برای دوستتان بفرستید؛ خودتان نمی‌توانید از آن استفاده کنید.',
            '• سرویس رایگان «یک‌هفته‌ای» (مشخصاتش در پیام بعدی)',
            '• 🎲 جعبه شانس: ۱۰ گیگابایت حجم اضافه (روی همین سرویس اعمال شد)',
        ]), $own);
        self::assertStringEndsWith(self::text(BotText::GiftService, ['order' => 1]), $free);
        self::assertStringContainsString('🌿 نام سرویس: یک‌هفته‌ای', $free);
    }

    public function testAFreeServiceIsSentThoughTelegramRefusesTheOrdersOwnMessage(): void
    {
        $this->offer([$this->free()]);
        $this->send($this->tap($this->checkoutOf($this->plan, $this->server)));
        $pay = $this->pay();
        $this->telegram()->reset();
        $refused = false;
        $this->telegram()->on('sendMessage', static function (array $params) use (&$refused): ?ResponseInterface {
            if ($refused) {
                return null;
            }
            $refused = true;

            return FakeTelegram::error(400, 'Bad Request: message is too long');
        });

        $this->send($this->tap($pay));

        self::assertTrue($refused);
        self::assertNotSame([], array_filter($this->said(), static fn(string $said): bool => str_contains($said, 'این سرویس هدیه سفارش')));
    }

    public function testAGiftNotGivenIsSaidWithWhyAndOneWaitingAsOnItsWay(): void
    {
        $order = $this->buy($this->ali, $this->plan, $this->server);
        $offer = $this->offer([self::WALLET, self::TRAFFIC, self::DAYS]);
        $this->orderGiftRow($order, $offer->items[0], OrderGiftStatus::Void, ['reason' => GiftVoid::NotFirst]);
        $this->orderGiftRow($order, $offer->items[1], OrderGiftStatus::Due, ['bytes' => 10 * Traffic::GIGABYTE]);
        $this->orderGiftRow($order, $offer->items[2], OrderGiftStatus::TakenBack);

        self::assertSame(
            "🎁 <b>هدیه این سفارش:</b>\n• ۲۰٬۰۰۰ تومان شارژ کیف پول داده نشد: " . GiftVoid::NotFirst->words() . "\n• ۱۰ گیگابایت حجم اضافه (به‌زودی داده می‌شود)",
            (string) $this->service(GiftLines::class)->given($order->refresh(), PriceStyle::canonical()),
        );
    }

    public function testACardWhoseCaptionIsFullSaysTheGiftsInTheMessageAfterIt(): void
    {
        $order = $this->buy($this->ali, $this->plan, $this->server);
        $offer = $this->offer([self::WALLET]);
        $this->orderGiftRow($order, $offer->items[0]);
        $this->service(BotTexts::class)->save(BotText::PaySuccess, '%subscription%' . str_repeat('ب', 700));
        $card = $this->service(ServiceCard::class);

        $delivery = $card->settled($order->refresh());
        self::assertInstanceOf(ServiceDelivery::class, $delivery);
        self::assertStringEndsWith('۲۰٬۰۰۰ تومان شارژ کیف پول', $delivery->words);

        // As many gifts as fill it: the card goes with its own words, the gifts right after it.
        foreach (range(1, 20) as $ignored) {
            $this->orderGiftRow($order, $offer->items[0]);
        }
        $with = $delivery->with(str_repeat('ه', 400));
        self::assertStringEndsWith(str_repeat('ه', 400), $with->words);
        foreach ([$with->caption, ...$with->messages] as $index => $text) {
            self::assertLessThanOrEqual($index === 0 && $with->caption !== null ? Limits::CAPTION : Limits::MESSAGE, TelegramHtml::visibleLength((string) $text));
        }
    }

    public function testAFreeServicesCardFollowsTheOrdersOwnOnceOnEveryWayAnOrderIsDelivered(): void
    {
        $this->offer([$this->free()], overrides: ['on_renewal' => true]);
        $card = $this->cardMethod();
        $orders = $this->service(OrderService::class);
        $payments = $this->service(PaymentActions::class);
        $actor = $this->panelActor();

        // The wallet, in the bot.
        $this->send($this->tap($this->checkoutOf($this->plan, $this->server)));
        $pay = $this->pay();
        $this->sent('the wallet in the bot', fn() => $this->send($this->tap($pay)));

        // A card's receipt, approved by support.
        $byHand = $this->receipt($this->cardPayment($orders->openPurchase($this->ali, $this->plan, $this->server), $card));
        $this->sent('a receipt approved', fn() => $payments->approve($byHand, $actor));

        // A delivery that failed, tried again by support.
        $failed = $this->receipt($this->cardPayment($orders->openPurchase($this->ali, $this->plan, $this->server), $card));
        $this->server->forceFill(['is_active' => false])->save();
        $payments->approve($failed, $actor);
        self::assertSame(OrderStatus::Failed, $failed->order->refresh()->status);
        $this->server->forceFill(['is_active' => true])->save();
        $this->sent('a failed delivery retried', fn() => $this->service(OrderActions::class)->retry(Order::query()->findOrFail($failed->order_id)));

        // One left by a process that died, taken up by the task.
        $stale = $this->receipt($this->cardPayment($orders->openPurchase($this->ali, $this->plan, $this->server), $card));
        $stale->forceFill(['status' => 'paid', 'paid_at' => now()])->save();
        $stale->order->forceFill(['status' => OrderStatus::Paid])->save();
        Carbon::setTestNow(now()->addMinutes(OrderService::STALE_PAID_MINUTES + 1));
        $this->sent('a delivery resumed', fn() => $this->service(ResumeDeliveriesTask::class)->run());

        // Support's own order.
        $this->sent('a manual order', fn() => $this->service(ManualOrders::class)->make($this->ali, $actor, ['plan_id' => $this->plan->id, 'server_id' => $this->server->id, 'payment' => ManualPayment::Outside->value, 'amount' => 100000], 'manual-1'));

        // An online gateway's payment.
        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $zibal = $this->zibal();
        $online = $orders->openPurchase($this->ali, $this->plan, $this->server);
        $this->service(PaymentService::class)->createForOrder($online, $this->zibalMethod());
        $zibal->pay($zibal->onlyPayment());
        $this->sent('an online payment', fn() => $this->service(OnlinePayments::class)->check($online->payments()->latest('id')->firstOrFail()));

        // «تمدید خودکار» — and a renewal in the bot.
        $this->wallet($this->ali, '900000');
        $service = $this->subscription($this->ali, $this->plan, $this->server, 'ali_auto', ['auto_renew' => true, 'expires_at' => now()->addHours(5)]);
        FakeProvider::mirror($service);
        $this->sent('an automatic renewal', fn() => $this->service(AutoRenewTask::class)->run());
        $this->send($this->tap(RenewalHandler::checkoutCallback($service->id)));
        $pay = $this->pay();
        $this->sent('a renewal in the bot', fn() => $this->send($this->tap($pay)));
    }

    public function testARenewalSaysItsGiftsInItsPriceItsTermsAndItsMessage(): void
    {
        $this->offer([self::DAYS, self::WALLET], overrides: ['on_purchase' => false, 'on_renewal' => true]);
        $service = $this->running(20);
        $this->send($this->tap(RenewalHandler::pickerCallback($service, 0)));
        self::assertStringEndsWith('🎁', $this->inlineKeyboard(0)[0][0]['text']);
        self::assertStringNotContainsString('🎁', $this->inlineKeyboard(0)[1][0]['text']);

        $this->send($this->tap(RenewalHandler::checkoutCallback($service->id)));
        self::assertStringContainsString('• هدیه نوروز: ۵ روز زمان اضافه و ۲۰٬۰۰۰ تومان شارژ کیف پول', $this->lastSaid());
        self::assertStringContainsString('تاریخ اتمام: ۵ دی ۱۴۰۵', $this->lastSaid(), '20 days, the plan\'s 30 and the gift\'s 5');
        $pay = $this->pay();

        // The offer over while they read it, then back.
        GiftOffer::query()->update(['enabled' => false]);
        $this->refusedAndRedrawn($pay, null);
        GiftOffer::query()->update(['enabled' => true]);
        $this->refusedAndRedrawn($this->pay(), '۵ روز زمان اضافه');

        $this->send($this->tap($this->pay()));
        self::assertStringEndsWith("🎁 <b>هدیه این سفارش:</b>\n• ۵ روز زمان اضافه (روی همین سرویس اعمال شد)\n• ۲۰٬۰۰۰ تومان شارژ کیف پول", $this->lastSaid());
        self::assertSame('2026-12-26 12:00:00', $service->refresh()->expires_at?->toDateTimeString());
    }

    public function testDevicesThatWaitForTheNextPeriodAreSaidWithItsDay(): void
    {
        $this->offer([self::DAYS, self::DEVICES], overrides: ['on_renewal' => true]);
        $service = $this->running(20);

        $this->send($this->tap(RenewalHandler::checkoutCallback($service->id)));
        $this->send($this->tap($this->pay()));

        self::assertStringEndsWith("\n• ۵ روز زمان اضافه (روی همین سرویس اعمال شد)\n• ۱ کاربر اضافه (از ۳۰ آبان ۱۴۰۵ روی همین سرویس اعمال می‌شود)", $this->lastSaid());
        $service->refresh();
        self::assertSame([1, 2, '2026-11-21'], [$service->ip_limit, $service->next_period_ip_limit, $service->period_ends_at?->toDateString()]);
    }

    public function testTheFirstGiftLeftByACodeIsCountedInWhatTheRenewalLeaves(): void
    {
        // Of a free order a percent of what is paid is nothing: the choice's first gift is then the days.
        $this->offer([['kind' => GiftKind::Wallet, 'amount' => '10', 'percent' => true], self::DAYS, self::TRAFFIC], overrides: ['mode' => GiftMode::Choice, 'on_renewal' => true]);
        $this->discountCode('FULL', 100);
        $service = $this->running(20);
        $checkout = RenewalHandler::checkoutCallback($service->id);
        $this->send($this->tap($checkout));
        self::assertStringContainsString('تاریخ اتمام: ۳۰ آذر ۱۴۰۵', $this->lastSaid());

        $ask = array_values(array_filter($this->callbacks(0), static fn(string $data): bool => str_starts_with($data, DiscountCodeHandler::PREFIX)));
        $this->send($this->tap($ask[0]));
        $this->send($this->message('FULL'));
        self::assertStringContainsString('هدیه نوروز: ۵ روز زمان اضافه (', $this->lastSaid());
        self::assertStringContainsString('تاریخ اتمام: ۵ دی ۱۴۰۵', $this->lastSaid());

        $free = array_values(array_filter($this->callbacks($this->windowCall()), static fn(string $data): bool => str_starts_with($data, 'renew:') && substr_count($data, ':') > 4));
        $this->send($this->tap($free[0]));
        self::assertSame('2026-12-26 12:00:00', $service->refresh()->expires_at?->toDateTimeString());
    }

    public function testAPickThatAddsTimeIsCountedInWhatTheRenewalLeaves(): void
    {
        $offer = $this->offer([self::WALLET, self::DAYS], 'هدیه تمدید', ['mode' => GiftMode::Choice, 'on_renewal' => true]);
        $service = $this->running(20);
        $checkout = RenewalHandler::checkoutCallback($service->id);

        $this->send($this->tap($checkout));
        self::assertStringContainsString('تاریخ اتمام: ۳۰ آذر ۱۴۰۵', $this->lastSaid());
        $this->send($this->tap(GiftChoiceHandler::pickCallback($offer->items[1]->id, $checkout)));
        self::assertStringContainsString('تاریخ اتمام: ۵ دی ۱۴۰۵', $this->lastSaid());

        $this->send($this->tap($this->pay()));
        self::assertSame('2026-12-26 12:00:00', $service->refresh()->expires_at?->toDateTimeString());
    }

    public function testAnEarlyRenewalsGiftIsToldWhereItIsDecidedWhileItHolds(): void
    {
        $service = $this->running(10);
        $screen = SubscriptionHandler::serviceCallback($service->id);
        $this->offer([self::DAYS], 'زودهنگام', ['on_purchase' => false, 'on_renewal' => true, 'early_days' => 4]);
        $this->offer([self::TRAFFIC], 'همیشه', ['on_purchase' => false, 'on_renewal' => true]);
        $early = "⏰ اگر تا ۱۶ آبان ۱۴۰۵، ۱۵:۳۰ تمدید کنید، این هدیه را هم می‌گیرید:\n• زودهنگام: ۵ روز زمان اضافه";

        $this->send($this->tap($screen));
        self::assertStringContainsString("\n\n{$early}\n\n", $this->lastSaid(), 'what renewing at any time brings is no reason to hurry');

        $this->botSettings('reminders', ['expiry_reminder' => true, 'expiry_reminder_days' => 7]);
        Carbon::setTestNow('2026-11-05 12:00:00');
        $this->telegram()->reset();
        self::assertSame(1, $this->service(ServiceReminders::class)->send());
        self::assertStringContainsString("\n\n{$early}", $this->lastSaid());
        // A wording without %hint%, as one kept from before: the line comes under it all the same.
        $this->service(BotTexts::class)->save(BotText::ExpiryReminder, 'سرویس %client% رو به پایان است.');
        $this->service(CustomerNotifier::class)->expiryReminder($service->refresh(), autoRenewHint: false);
        self::assertSame("سرویس ali_1 رو به پایان است.\n\n{$early}", $this->lastSaid());

        Carbon::setTestNow('2026-11-08 12:00:00');
        $this->send($this->tap($screen));
        self::assertStringNotContainsString('⏰', $this->lastSaid(), 'too late for it now');
    }

    public function testTheirOwnGiftCodesAreATapOnTheCodesScreen(): void
    {
        $checkout = $this->checkoutOf($this->week, $this->server);
        $sara = $this->customer(['telegram_id' => 555]);
        $this->discountCode('GIFT-SARA22', 30, ['user_id' => $sara->id, 'gifted' => true]);
        $this->send($this->tap($checkout));
        self::assertNotContains(DiscountCodeHandler::askCallback($checkout), $this->callbacks(0), 'someone else\'s is no code of theirs');

        $mine = $this->discountCode('GIFT-ALI222', 30, ['user_id' => $this->ali->id, 'gifted' => true, 'ends_at' => '2026-11-15 12:00:00']);
        $dear = $this->discountCode('GIFT-ALI333', 50, ['user_id' => $this->ali->id, 'gifted' => true, 'ends_at' => '2026-11-20 12:00:00', 'min_amount' => '1000000']);
        $this->send($this->tap($checkout));
        self::assertContains(DiscountCodeHandler::askCallback($checkout), $this->callbacks(0));

        $this->send($this->tap(DiscountCodeHandler::askCallback($checkout)));
        self::assertStringEndsWith(self::text(BotText::DiscountCodeAsk) . "\n\n🎁 کدهای تخفیف شما؛ برای استفاده، روی کد بزنید:", $this->lastSaid());
        self::assertSame('🎁 کد ۳۰٪: GIFT-ALI222', $this->inlineKeyboard(0)[0][0]['text']);
        [$apply, $refused, $back] = $this->callbacks(0);
        self::assertSame($checkout, $back);

        $this->send($this->tap($refused));
        self::assertNotNull($this->popup(), "{$dear->code} asks a dearer order");
        $this->send($this->tap($apply));
        self::assertStringContainsString('۲۸٬۰۰۰ تومان', $this->lastSaid());

        $mine->forceFill(['enabled' => false])->save();
        $this->send($this->tap(DiscountCodeHandler::askCallback($checkout)));
        $this->send($this->tap($apply));
        self::assertSame(DiscountCodes::NOT_FOUND, $this->popup(), 'switched off since');
    }

    public function testTheReportGroupReadsAnOrdersGifts(): void
    {
        $this->reportGroup();
        $this->offer([self::DAYS, self::WALLET, $this->free()]);
        $this->offer([self::TRAFFIC, self::WALLET], 'جعبه', ['mode' => GiftMode::Random]);
        $order = $this->service(OrderService::class)->openPurchase($this->ali, $this->plan, $this->server);
        $payment = $this->receipt($this->cardPayment($order, $this->cardMethod()));

        $receipt = $this->reported('🧾');
        self::assertStringContainsString("\n🎁 هدیه: ۵ روز زمان اضافه، ۲۰٬۰۰۰ تومان شارژ کیف پول، سرویس رایگان «یک‌هفته‌ای»، جعبه شانس (۱۰ گیگابایت حجم اضافه یا ۲۰٬۰۰۰ تومان شارژ کیف پول)\n💳 مبلغ", $receipt);

        $this->service(PaymentActions::class)->approve($payment, $this->panelActor());
        self::assertStringContainsString("\n🎁 هدیه: ۵ روز زمان اضافه، ", $this->reported('🛍️'));
        self::assertStringContainsString("سرویس هدیه سفارش \u{200E}#{$order->id}", $this->reported('🎁'));
        self::assertStringNotContainsString('خرید جدید', $this->reported('🎁'), 'no sale of its own');
    }

    /**
     * An offer of the month plan, bought or renewed as `$overrides` say.
     *
     * @param list<array<string, mixed>> $items
     * @param array<string, mixed> $overrides
     */
    private function offer(array $items, string $name = 'هدیه نوروز', array $overrides = []): GiftOffer
    {
        return $this->giftOfferRow($name, $items, $overrides + ['plan_ids' => [$this->plan->id]]);
    }

    /** @return array<string, mixed> The free service as an offer's gift */
    private function free(): array
    {
        return ['kind' => GiftKind::Service, 'plan_id' => $this->week->id];
    }

    /** Ali's service on the month plan, running, with `$days` days left. */
    private function running(int $days): Subscription
    {
        $service = $this->subscription($this->ali, $this->plan, $this->server, 'ali_1', ['expires_at' => now()->addDays($days)]);
        FakeProvider::mirror($service);

        return $service;
    }

    /** The button of the checkout on screen that pays with `$method` (the wallet unless another is given). */
    private function pay(?PaymentMethod $method = null): string
    {
        $label = ($method ?? $this->wallet)->label;
        foreach (array_merge(...$this->inlineKeyboard($this->windowCall())) as $button) {
            if ($button['text'] === $label) {
                return (string) $button['callback_data'];
            }
        }
        self::fail("No button pays with «{$label}».");
    }

    /** The pay button is refused for the gifts it showed, and the checkout drawn as it is now: `$says` in it, or no gift. */
    private function refusedAndRedrawn(string $button, ?string $says): void
    {
        $orders = Order::query()->count();
        $this->send($this->tap($button));
        self::assertSame(self::text(BotText::CheckoutGiftsChanged), $this->popup());
        self::assertSame($orders, Order::query()->count(), 'nothing ordered');
        if ($says === null) {
            self::assertStringNotContainsString('🎁', $this->lastSaid());
        } else {
            self::assertStringContainsString($says, $this->lastSaid());
        }
    }

    /** `$deliver` sends the order's own card, then its free service's; asked again, the task and the service send nothing. */
    private function sent(string $way, \Closure $deliver): void
    {
        $this->telegram()->reset();
        $deliver();
        $cards = array_values(array_filter(array_map(static fn(string $said): string => match (true) {
            str_contains($said, 'این سرویس هدیه سفارش') => 'gift',
            str_contains($said, 'هدیه این سفارش:') => 'own',
            default => '',
        }, $this->said()), static fn(string $card): bool => $card !== ''));
        self::assertSame(['own', 'gift'], $cards, $way);

        $this->telegram()->reset();
        $this->service(GiveGiftsTask::class)->run();
        self::assertSame([], $this->said(), "{$way}: the task finds nothing left to send");
    }

    /** The last report of the group that starts with `$icon`. */
    private function reported(string $icon): string
    {
        $reports = array_filter($this->reportsQueued(), static fn(string $text): bool => str_starts_with($text, $icon));

        return (string) end($reports);
    }

    /** @return list<string> */
    private function reportsQueued(): array
    {
        return array_map(strval(...), ReportMessage::query()->orderBy('id')->pluck('text')->all());
    }
}
