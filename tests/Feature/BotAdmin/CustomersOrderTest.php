<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Core\Http\ErrorHandler;
use App\Modules\Agency\Models\TrafficTransaction;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Auth\Services\Reviewers;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\DTO\Package;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\ManualOrders;
use App\Modules\Payments\Drivers\Outside\OutsideGateway;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Support\Input;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\GiftRows;
use Tests\Support\UnsavedChat;

/**
 * «➕ افزودن سفارش» from a customer's page in the bot: the panel's dialog as a wizard — a plan (its only open server picked
 * by itself) or support's own numbers, the payment and its amount —, the summary with the optional name and note offered
 * on it, the wallet as the order leaves it and the gifts its plan brings, and one order made under its key however often «✔️» is pressed — by a
 * shop's admin too, under their own name.
 */
final class CustomersOrderTest extends BotTestCase
{
    use GiftRows;
    use UnsavedChat;

    private const STAFF = 7100;

    private User $ali;
    private Server $server;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-15 12:00:00');
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->withoutQr();
        $this->server = $this->sellingServer();
        $this->plan = $this->plan([], $this->server);
        $this->ali = $this->customer(['telegram_id' => 1111, 'first_name' => 'Ali', 'username' => 'ali_r']);
    }

    public function testTheOwnerGivesAPlanFreeOnceThroughTheWizard(): void
    {
        $this->owner(UserRole::Admin);
        $id = $this->ali->id;

        $this->send($this->tap(Nav::to('uso', 'new', $id), chat: self::OWNER));
        self::assertContains(Nav::to('uso', 'k', $id, 'plan'), $this->windowButtons());
        $this->send($this->tap(Nav::to('uso', 'k', $id, 'plan'), chat: self::OWNER));
        self::assertContains(Nav::to('uso', 'p', $id, $this->plan->id), $this->windowButtons());

        $this->send($this->tap(Nav::to('uso', 'p', $id, $this->plan->id), chat: self::OWNER));
        self::assertContains(Nav::to('uso', 'pm', $id, 'free'), $this->windowButtons(), 'its one server picked by itself: the payment next');
        $this->send($this->tap(Nav::to('uso', 'pm', $id, 'free'), chat: self::OWNER));
        self::assertContains($this->marked(Nav::to('uso', 'make', $id)), $this->windowButtons(), 'paid for: the order said, nothing more asked');
        self::assertContains(Nav::to('uso', 'name', $id), $this->windowButtons(), 'the name, optional, offered on it');
        self::assertContains(Nav::to('uso', 'note', $id), $this->windowButtons(), 'and the note');
        $this->send($this->tap(Nav::to('uso', 'note', $id), chat: self::OWNER));
        self::assertContains(Nav::to('uso', 'ntskip', $id), $this->windowButtons(), 'a note may be left out');
        $this->send($this->message('جبران قطعی', chat: self::OWNER));
        $summary = $this->screen();
        self::assertStringContainsString('جبران قطعی', $summary, 'the order said again with its note');
        self::assertStringContainsString('تحویل می‌شود', $summary);
        self::assertStringContainsString('یک‌ماهه', $summary);
        self::assertStringContainsString('رایگان؛ هدیه است', $summary);
        self::assertSame(0, Order::query()->count(), 'nothing made before «✔️»');

        $make = $this->marked(Nav::to('uso', 'make', $id));
        $this->send($this->tap($make, chat: self::OWNER));
        $order = Order::query()->sole();
        self::assertSame([OrderStatus::Fulfilled, $id, '0.00', 'جبران قطعی'], [$order->status, $order->user_id, $order->amount, $order->support_note], 'free, with its note');
        self::assertCount(1, $this->telegram()->sentTo(1111), 'the customer told, once');
        self::assertStringContainsString('ثبت و تحویل شد', $this->screen());
        $service = Subscription::query()->sole();
        self::assertContains(Nav::to('orv', 'show', $order->id, 'from.usv.' . $id), $this->windowButtons(), 'its way back: the customer\'s page, as this one\'s');
        self::assertContains(Nav::to('sbv', 'show', $service->id, 'from.usv.' . $id), $this->windowButtons());

        $this->send($this->tap($make, chat: self::OWNER));
        self::assertSame(1, Order::query()->count(), 'pressed twice, made once');
        self::assertSame([], $this->telegram()->sentTo(1111), 'nor said to them again');
        self::assertStringContainsString('دیگر در جریان نیست', (string) $this->popup());
        self::assertSame([], array_values(array_intersect($this->calls(), ['sendMessage', 'editMessageText'])), 'the result left in the window, no new order begun over it');
    }

    public function testTheKindIsChangedFromTheOrderWithoutLosingIt(): void
    {
        $this->owner(UserRole::Admin);
        $id = $this->ali->id;
        $this->send($this->tap(Nav::to('uso', 'new', $id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'k', $id, 'plan'), chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'p', $id, $this->plan->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'pm', $id, 'free'), chat: self::OWNER));
        self::assertContains($this->marked(Nav::to('uso', 'make', $id)), $this->windowButtons());

        // «✏️ نوع سرویس», then «✖️ انصراف»: back to the order as it was.
        $this->send($this->tap(Nav::to('uso', 'k', $id, '_'), chat: self::OWNER));
        self::assertContains('✅ ' . Icons::PLANS . ' یکی از پلن‌ها', $this->buttonLabels($this->buttonsCall()), 'the kind picked, marked');
        self::assertContains(Nav::to('uso', 'show', $id), $this->windowButtons(), 'an edit\'s «✖️ انصراف»: back to the order');
        $this->send($this->tap(Nav::to('uso', 'show', $id), chat: self::OWNER));
        self::assertContains($this->marked(Nav::to('uso', 'make', $id)), $this->windowButtons(), 'the order kept');
        self::assertStringContainsString('یک‌ماهه', $this->screen());

        // The same kind again changes nothing; another asks what, where and for how much again.
        $this->send($this->tap(Nav::to('uso', 'k', $id, '_'), chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'k', $id, 'plan'), chat: self::OWNER));
        self::assertContains($this->marked(Nav::to('uso', 'make', $id)), $this->windowButtons());
        $this->send($this->tap(Nav::to('uso', 'k', $id, '_'), chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'k', $id, 'custom'), chat: self::OWNER));
        self::assertContains(Nav::to('uso', 'gbq', $id, 10), $this->windowButtons(), 'support\'s own numbers asked');
        self::assertSame(0, Order::query()->count());
    }

    /** «✔️ ثبت» is of the order it was drawn under: another by now is said, not made. */
    public function testAnOrderChangedSinceItsConfirmationIsShownNotMade(): void
    {
        $this->owner(UserRole::Admin);
        $id = $this->ali->id;
        foreach ([['new', $id], ['k', $id, 'plan'], ['p', $id, $this->plan->id], ['pm', $id, 'free']] as $tap) {
            $this->send($this->tap(Nav::to('uso', ...$tap), chat: self::OWNER));
        }
        $make = $this->marked(Nav::to('uso', 'make', $id));
        $this->send($this->tap(Nav::to('uso', 'pm', $id, 'outside'), chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'amtp', $id, 100000), chat: self::OWNER));

        $this->send($this->tap($make, chat: self::OWNER));
        self::assertSame(0, Order::query()->count());
        self::assertSame(Words::CHANGED_SINCE, $this->popup());
        self::assertStringContainsString('پرداخت خارج از فروشگاه', $this->screen(), 'the order as it is now');
        $this->send($this->tap($this->marked(Nav::to('uso', 'make', $id)), chat: self::OWNER));
        self::assertSame('100000.00', Order::query()->sole()->amount, 'the order said last, never the free one');
        $payment = Payment::query()->sole();
        self::assertSame([PaymentStatus::Paid, '100000.00', OutsideGateway::key()], [$payment->status, $payment->amount, $payment->method?->driver], 'its money, taken outside the shop');
    }

    /** The process died once the order was made and paid, before the chat was saved: «✔️» again goes under the draft's key. */
    public function testAnOrderPressedAgainAfterItsProcessDiedIsMadeAndPaidOnce(): void
    {
        $this->owner();
        $this->walletMethod();
        $this->wallet($this->ali, '200000');
        $id = $this->ali->id;
        foreach ([['new', $id], ['k', $id, 'plan'], ['p', $id, $this->plan->id], ['pm', $id, 'wallet'], ['amtp', $id, 120000]] as $tap) {
            $this->tapAs(Nav::to('uso', ...$tap));
        }

        $this->pressedAgainUnsaved($this->marked(Nav::to('uso', 'make', $id)));
        self::assertSame(1, Order::query()->count());
        self::assertSame(1, Subscription::query()->count());
        self::assertSame([['credit', '200000.00', '200000.00'], ['debit', '120000.00', '80000.00']], $this->ledger(), 'taken once');
        self::assertStringContainsString('ثبت و تحویل شد', $this->screen(), 'answered by the order the first press made');
    }

    /** What is typed for the order's price is the whole amount it says, or is asked again. */
    public function testAPriceTypedForAnOrderIsReadWholeOrAskedAgain(): void
    {
        $this->owner();
        $id = $this->ali->id;
        foreach ([['new', $id], ['k', $id, 'plan'], ['p', $id, $this->plan->id], ['pm', $id, 'outside']] as $tap) {
            $this->tapAs(Nav::to('uso', ...$tap));
        }
        foreach (['۱٬۵', '۵۰،۰۰', '۱۲٫۵', '-50000', '1e3', (string) (ManualOrders::AMOUNT_MAX + 1)] as $typed) {
            $this->sayAs($typed);
            self::assertStringContainsString('⚠️', $this->screen(), $typed);
            self::assertStringNotContainsString(Nav::to('uso', 'make', $id), implode(' ', $this->windowButtons()), "{$typed}: no order said over it");
        }
        $this->sayAs('۱۵۰،۰۰۰');
        $this->tapAs($this->marked(Nav::to('uso', 'make', $id)));
        self::assertSame('150000.00', Order::query()->sole()->amount);
    }

    /** The wizard walked to its end by a button made up: for the admin's own account, and for another shop's customer. */
    public function testNoOrderIsMadeForTheAdminThemselvesNorForAnotherShopsCustomer(): void
    {
        $staff = $this->customer(['telegram_id' => self::STAFF, 'first_name' => 'Staff', 'role' => UserRole::Admin]);
        foreach ([['new', $staff->id], ['k', $staff->id, 'plan'], ['p', $staff->id, $this->plan->id], ['pm', $staff->id, 'free']] as $tap) {
            $this->send($this->tap(Nav::to('uso', ...$tap), chat: self::STAFF));
        }
        $this->send($this->tap($this->marked(Nav::to('uso', 'make', $staff->id)), chat: self::STAFF));
        self::assertSame(ActorRefusedException::OWN_ORDER, $this->popup());

        $bot = $this->agentBot(traffic: 100);
        $plan = CurrentBot::run($bot, fn(): Plan => $this->plan(['name' => 'پلن نماینده'], $this->server));
        $id = $this->ali->id;
        $popups = [];
        foreach ([['new', $id], ['k', $id, 'plan'], ['p', $id, $plan->id], ['pm', $id, 'free'], ['make', $id]] as $tap) {
            $made = array_values(array_filter($this->offered(), static fn(string $data): bool => str_starts_with($data, Nav::to('uso', 'make', $id) . ':')));
            $this->sendTo($bot, $this->tap($tap[0] === 'make' && $made !== [] ? $made[0] : Nav::to('uso', ...$tap), chat: self::AGENT_TELEGRAM_ID));
            $popups[] = $this->popup();
        }
        self::assertContains(ErrorHandler::NOT_FOUND, $popups, 'nobody of theirs');
        self::assertSame([0, 0], [Order::query()->withoutGlobalScopes()->count(), Subscription::query()->withoutGlobalScopes()->count()]);
        self::assertSame(Traffic::bytesOfGb(100), $bot->refresh()->trafficBalance(), 'nor any traffic drawn');
    }

    public function testSupportsOwnNumbersArePaidFromTheWallet(): void
    {
        $this->owner(UserRole::Admin);
        $this->walletMethod();
        $this->wallet($this->ali, '200000');
        $id = $this->ali->id;

        $this->send($this->tap(Nav::to('uso', 'new', $id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'k', $id, 'custom'), chat: self::OWNER));
        self::assertContains(Nav::to('uso', 'gbq', $id, 50), $this->windowButtons(), 'quick picks');
        $this->send($this->tap(Nav::to('uso', 'gbq', $id, 50), chat: self::OWNER));
        $this->send($this->message('۳۰ روز', chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'vq', $id, 2), chat: self::OWNER));
        self::assertContains(Nav::to('uso', 's', $id, $this->server->id), $this->windowButtons(), 'every server that can take one');
        $this->send($this->tap(Nav::to('uso', 's', $id, $this->server->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'pm', $id, 'wallet'), chat: self::OWNER));
        self::assertStringContainsString('۲۰۰٬۰۰۰ تومان', $this->screen(), 'the wallet said beside the amount');
        $this->send($this->message('۱۵۰ هزار تومان', chat: self::OWNER));
        self::assertStringContainsString('بعد از سفارش ۵۰٬۰۰۰ تومان', $this->screen(), 'the wallet as the order leaves it');
        $this->send($this->tap(Nav::to('uso', 'name', $id), chat: self::OWNER));
        $this->send($this->message('ali_vip', chat: self::OWNER));
        self::assertStringContainsString('سرویس دلخواه', $this->screen());
        self::assertStringContainsString('ali_vip', $this->screen());

        $this->send($this->tap($this->marked(Nav::to('uso', 'make', $id)), chat: self::OWNER));
        self::assertSame([['credit', '200000.00', '200000.00'], ['debit', '150000.00', '50000.00']], $this->ledger());
        $service = Subscription::query()->sole();
        self::assertSame(['ali_vip', Traffic::bytesOfGb(50), 720, 2], [$service->remote_name, $service->traffic_limit_bytes, $service->duration_hours, $service->ip_limit], 'as many as were picked and typed');
    }

    /** The gifts a purchase of the plan brings («هدیه همراه خرید»): said on the order, one of a choice picked, given with it. */
    public function testAPaidOrderBringsItsPlansGiftsAndSupportPicksAmongAChoice(): void
    {
        $this->owner(UserRole::Admin);
        $this->walletMethod();
        $this->wallet($this->ali, '500000');
        $id = $this->ali->id;
        $this->giftOfferRow('خوش‌آمد', [['kind' => GiftKind::Days, 'amount' => '3']], ['first_purchase_only' => true]);
        $choice = $this->giftOfferRow('انتخابی', [['kind' => GiftKind::Traffic, 'amount' => '5'], ['kind' => GiftKind::Wallet, 'amount' => '20000']], ['mode' => GiftMode::Choice]);
        [$traffic, $credit] = $choice->items->all();

        foreach ([['new', $id], ['k', $id, 'plan'], ['p', $id, $this->plan->id], ['pm', $id, 'free']] as $tap) {
            $this->send($this->tap(Nav::to('uso', ...$tap), chat: self::OWNER));
        }
        self::assertStringNotContainsString('هدیه‌های پلن', $this->screen(), 'a free order is a gift itself');

        $this->send($this->tap(Nav::to('uso', 'pm', $id, 'wallet'), chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'amtp', $id, 100000), chat: self::OWNER));
        self::assertStringContainsString("• <b>خوش‌آمد</b>: ۳ روز زمان اضافه\n", $this->screen(), 'a first purchase of theirs');
        self::assertStringContainsString('• <b>انتخابی</b>: ۵ گیگابایت حجم اضافه (به انتخاب شما)', $this->screen(), 'its first, picked for nobody\'s pick');
        $this->send($this->tap(Nav::to('uso', 'gfc', $id, $choice->id), chat: self::OWNER));
        self::assertContains(Nav::to('uso', 'gfp', $id, $choice->id, $credit->id), $this->windowButtons());
        $this->send($this->tap(Nav::to('uso', 'gfp', $id, $choice->id, $credit->id), chat: self::OWNER));
        self::assertStringContainsString('• <b>انتخابی</b>: ۲۰٬۰۰۰ تومان شارژ کیف پول (به انتخاب شما)', $this->screen());

        // Without them, and with them again: the pick is kept.
        $this->send($this->tap(Nav::to('uso', 'gf', $id, 0), chat: self::OWNER));
        self::assertStringContainsString('همراه این سفارش هدیه‌ای داده نمی‌شود.', $this->screen());
        self::assertNotContains(Nav::to('uso', 'gfc', $id, $choice->id), $this->windowButtons());
        $this->send($this->tap(Nav::to('uso', 'gf', $id, 1), chat: self::OWNER));
        $this->send($this->tap($this->marked(Nav::to('uso', 'make', $id)), chat: self::OWNER));

        $gifts = OrderGift::query()->orderBy('id')->get();
        self::assertSame([[GiftKind::Days, OrderGiftStatus::Given], [GiftKind::Wallet, OrderGiftStatus::Given]], array_values($gifts->map(static fn(OrderGift $gift): array => [$gift->kind, $gift->status])->all()));
        self::assertSame('420000.00', $this->ali->refresh()->balance(), 'paid 100,000 and given 20,000');
        self::assertStringContainsString('هدیه: <b>۳ روز زمان اضافه و ۲۰٬۰۰۰ تومان شارژ کیف پول</b>', $this->screen(), 'what went with it');
    }

    /** In an agent's shop the gifts' traffic comes out of their bot with the plan's, and is said with it: only of a gift that is traffic. */
    public function testAnAgentIsToldTheGiftsTrafficComesOutOfTheirBotToo(): void
    {
        $bot = $this->agentBot(traffic: 100);
        [$user, $plan, $choice] = CurrentBot::run($bot, fn(): array => [
            $this->customer(['telegram_id' => 2001, 'first_name' => 'Reza']),
            $this->plan(['name' => 'پلن نماینده'], $this->server),
            $this->giftOfferRow('انتخابی', [['kind' => GiftKind::Traffic, 'amount' => '5'], ['kind' => GiftKind::Days, 'amount' => '3']], ['mode' => GiftMode::Choice]),
        ]);
        $id = $user->id;
        $said = 'حجم هدیه‌ها هم از حجم ربات این فروشگاه کم می‌شود.';
        $tap = fn(string ...$to) => $this->sendTo($bot, $this->tap(Nav::to('uso', ...$to), chat: self::AGENT_TELEGRAM_ID));

        foreach ([['new', $id], ['k', $id, 'plan'], ['p', $id, $plan->id], ['pm', $id, 'outside'], ['amtp', $id, 100000]] as $to) {
            $tap(...array_map(strval(...), $to));
        }
        self::assertStringContainsString($said, $this->screen());
        $tap('gfp', (string) $id, (string) $choice->id, (string) $choice->items->last()?->id);
        self::assertStringNotContainsString($said, $this->screen(), 'days alone were picked');
        $tap('gfp', (string) $id, (string) $choice->id, (string) $choice->items->first()?->id);
        $tap('gf', (string) $id, '0');
        self::assertStringNotContainsString($said, $this->screen(), 'none given');
        $tap('gf', (string) $id, '1');
        $this->sendTo($bot, $this->tap($this->marked(Nav::to('uso', 'make', $id)), chat: self::AGENT_TELEGRAM_ID));
        self::assertSame(-Traffic::bytesOfGb($plan->traffic_gb + 5), (int) TrafficTransaction::query()->latest('id')->value('bytes'));
    }

    /** Extra devices are neither said nor given on a server whose panel keeps no device limit. */
    public function testAGiftThePanelOfTheServerCannotGiveIsNotSaid(): void
    {
        $this->owner(UserRole::Admin);
        FakeProvider::$capabilities = new Capabilities(inbounds: true, linkRotation: true, ipLimit: false);
        $this->plan->update(['ip_limit' => 2]);
        $id = $this->ali->id;
        $this->giftOfferRow('نوروز', [['kind' => GiftKind::Days, 'amount' => '3'], ['kind' => GiftKind::Devices, 'amount' => '1']]);

        foreach ([['new', $id], ['k', $id, 'plan'], ['p', $id, $this->plan->id], ['pm', $id, 'outside'], ['amtp', $id, 100000]] as $tap) {
            $this->send($this->tap(Nav::to('uso', ...$tap), chat: self::OWNER));
        }
        self::assertStringContainsString('• <b>نوروز</b>: ۳ روز زمان اضافه', $this->screen());
        self::assertStringNotContainsString('کاربر اضافه', $this->screen());

        $this->send($this->tap($this->marked(Nav::to('uso', 'make', $id)), chat: self::OWNER));
        self::assertSame([GiftKind::Days], OrderGift::query()->pluck('kind')->all());
    }

    public function testTheGiftsOfThePlanMayBeLeftOutAndAPickGoneIsSaidOverTheOrder(): void
    {
        $this->owner(UserRole::Admin);
        $id = $this->ali->id;
        $choice = $this->giftOfferRow('انتخابی', [['kind' => GiftKind::Traffic, 'amount' => '5'], ['kind' => GiftKind::Days, 'amount' => '3']], ['mode' => GiftMode::Choice]);
        foreach ([['new', $id], ['k', $id, 'plan'], ['p', $id, $this->plan->id], ['pm', $id, 'outside'], ['amtp', $id, 100000], ['gfp', $id, $choice->id, $choice->items->last()?->id]] as $tap) {
            $this->send($this->tap(Nav::to('uso', ...$tap), chat: self::OWNER));
        }
        self::assertStringContainsString('۳ روز زمان اضافه (به انتخاب شما)', $this->screen());

        $choice->update(['enabled' => false]);
        $this->send($this->tap(Nav::to('uso', 'gfc', $id, $choice->id), chat: self::OWNER));
        self::assertSame('این هدیه دیگر انتخابی ندارد؛ هدیه‌های این سفارش را دوباره ببینید.', $this->popup());
        self::assertStringNotContainsString('هدیه‌های پلن', $this->screen());

        $choice->update(['enabled' => true]);
        $this->send($this->tap(Nav::to('uso', 'gf', $id, 0), chat: self::OWNER));
        $this->send($this->tap($this->marked(Nav::to('uso', 'make', $id)), chat: self::OWNER));
        self::assertSame(OrderStatus::Fulfilled, Order::query()->sole()->status);
        self::assertSame(0, OrderGift::query()->count(), 'made without them');
    }

    /** The order gives what its summary said, at the amount typed: changed since, nothing is made and the summary is drawn afresh. */
    public function testAnOrderOnGiftsChangedSinceItsSummaryIsNotMade(): void
    {
        $this->owner(UserRole::Admin);
        $id = $this->ali->id;
        $choice = $this->giftOfferRow('انتخابی', [['kind' => GiftKind::Days, 'amount' => '3'], ['kind' => GiftKind::Traffic, 'amount' => '5']], ['mode' => GiftMode::Choice]);
        $this->giftOfferRow('شارژ', [['kind' => GiftKind::Wallet, 'amount' => '20000']]);
        foreach ([['new', $id], ['k', $id, 'plan'], ['p', $id, $this->plan->id], ['pm', $id, 'outside'], ['amtp', $id, 5000]] as $tap) {
            $this->send($this->tap(Nav::to('uso', ...$tap), chat: self::OWNER));
        }
        self::assertStringContainsString('• <b>شارژ</b>: ۵٬۰۰۰ تومان شارژ کیف پول', $this->screen(), 'never above what is paid');
        self::assertStringContainsString('۳ روز زمان اضافه (به انتخاب شما)', $this->screen());

        $choice->items->first()?->delete();
        $this->send($this->tap($this->marked(Nav::to('uso', 'make', $id)), chat: self::OWNER));
        self::assertSame(0, Order::query()->count());
        self::assertStringContainsString('هدیه‌های این سفارش عوض شده است', (string) $this->popup());
        self::assertStringContainsString('• <b>انتخابی</b>: ۵ گیگابایت حجم اضافه', $this->screen(), 'as they are now');
        self::assertStringNotContainsString('یکی به انتخاب', $this->screen(), 'one alone is no choice');

        $this->send($this->tap($this->marked(Nav::to('uso', 'make', $id)), chat: self::OWNER));
        self::assertSame(['۵ گیگابایت حجم اضافه', '۵٬۰۰۰ تومان شارژ کیف پول'], OrderGift::query()->orderBy('id')->get()->map(static fn(OrderGift $gift): ?string => $gift->line()?->words())->all());
    }

    public function testAWalletTooShortIsSaidBeforeTheOrderAndTheOrderRefused(): void
    {
        $this->owner(UserRole::Admin);
        $this->walletMethod();
        $this->wallet($this->ali, '20000');
        $id = $this->ali->id;

        $this->send($this->tap(Nav::to('uso', 'new', $id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'k', $id, 'plan'), chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'p', $id, $this->plan->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'pm', $id, 'wallet'), chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'amtp', $id, 120000), chat: self::OWNER));
        self::assertStringContainsString('برای این مبلغ ۱۰۰٬۰۰۰ تومان کم دارد', $this->screen(), 'what the wallet lacks, before «✔️»');
        self::assertStringNotContainsString('بعد از سفارش', $this->screen(), 'no balance after an order that cannot be paid');

        $this->send($this->tap($this->marked(Nav::to('uso', 'make', $id)), chat: self::OWNER));
        self::assertSame('موجودی کیف پول مشتری ۲۰٬۰۰۰ تومان است و برای این مبلغ ۱۰۰٬۰۰۰ تومان کم دارد.', $this->popup(), 'the panel refuses it');
        self::assertSame([0, 0], [Order::query()->count(), Subscription::query()->count()]);
        self::assertSame([['credit', '20000.00', '20000.00']], $this->ledger(), 'nothing taken');
    }

    public function testAnAnswerPastThePanelsBoundsIsRefusedAtItsQuestionAndAskedAgain(): void
    {
        $this->owner(UserRole::Admin);
        $id = $this->ali->id;

        $this->send($this->tap(Nav::to('uso', 'new', $id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'k', $id, 'custom'), chat: self::OWNER));
        $this->send($this->message((string) (Package::MAX_GB + 1), chat: self::OWNER));
        self::assertStringContainsString(sprintf(ManualOrders::NOT_GB, Package::MAX_GB), $this->screen(), 'refused at its question');
        self::assertContains(Nav::to('uso', 'gbq', $id, 50), $this->windowButtons(), 'asked again, its quick picks with it');

        $this->send($this->tap(Nav::to('uso', 'gbq', $id, 50), chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'dq', $id, 30), chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'vq', $id, 2), chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 's', $id, $this->server->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'pm', $id, 'outside'), chat: self::OWNER));
        $this->send($this->message('0', chat: self::OWNER));
        self::assertStringContainsString('مبلغ باید عددی بیشتر از صفر', $this->screen(), 'no amount of none');
        self::assertStringNotContainsString(Nav::to('uso', 'make', $id), implode(' ', $this->windowButtons()), 'nor the order said over it');

        $this->send($this->message('۱۵۰ هزار تومان', chat: self::OWNER));
        $this->send($this->tap(Nav::to('uso', 'note', $id), chat: self::OWNER));
        $this->send($this->message(str_repeat('ی', Input::NOTE_MAX + 1), chat: self::OWNER));
        self::assertStringContainsString('توضیح حداکثر ' . Input::NOTE_MAX . ' کاراکتر است.', $this->screen(), 'a note past the panel\'s most');
        $this->send($this->tap(Nav::to('uso', 'ntskip', $id), chat: self::OWNER));
        self::assertContains($this->marked(Nav::to('uso', 'make', $id)), $this->windowButtons());
        self::assertSame(0, Order::query()->count(), 'nothing made before «✔️»');
    }

    public function testAShopsAdminOrdersByHandUnderTheirOwnName(): void
    {
        $staff = $this->customer(['telegram_id' => self::STAFF, 'first_name' => 'Staff', 'role' => UserRole::Admin]);
        $id = $this->ali->id;

        $this->send($this->tap(Nav::to('usv', 'show', $id), chat: self::STAFF));
        self::assertContains(Nav::to('uso', 'new', $id), $this->windowButtons(), 'no grant asked');

        $this->send($this->tap(Nav::to('uso', 'new', $id), chat: self::STAFF));
        $this->send($this->tap(Nav::to('uso', 'k', $id, 'plan'), chat: self::STAFF));
        $this->send($this->tap(Nav::to('uso', 'p', $id, $this->plan->id), chat: self::STAFF));
        $this->send($this->tap(Nav::to('uso', 'pm', $id, 'free'), chat: self::STAFF));
        $this->send($this->tap(Nav::to('uso', 'nskip', $id), chat: self::STAFF));
        $this->send($this->tap(Nav::to('uso', 'ntskip', $id), chat: self::STAFF));
        $this->send($this->tap($this->marked(Nav::to('uso', 'make', $id)), chat: self::STAFF));
        $order = Order::query()->sole();
        self::assertSame([$id, Reviewers::forAdmin($staff)], [$order->user_id, $order->created_by], 'made through the panel\'s route, under their own name');
    }

    /** What the window says now. */
    private function screen(): string
    {
        return $this->params($this->windowCall())['text'] ?? '';
    }

    /** @return list<array{string, string, string}> Each line of Ali's wallet, oldest first: in or out, how much, the balance after */
    private function ledger(): array
    {
        return array_values(WalletTransaction::query()->where('user_id', $this->ali->id)->orderBy('id')->get()->map(static fn(WalletTransaction $line): array => [$line->type->value, $line->amount, $line->balance_after])->all());
    }
}
