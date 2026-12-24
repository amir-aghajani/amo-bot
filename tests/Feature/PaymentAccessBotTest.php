<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Enums\MethodState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\MethodUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\MethodAccess;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Telegram\Handlers\AgencyHandler;
use App\Modules\Telegram\Handlers\CustomServiceHandler;
use App\Modules\Telegram\Handlers\ExtrasHandler;
use App\Modules\Telegram\Handlers\RenewalHandler;
use App\Modules\Telegram\Handlers\TopUpHandler;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Users\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;

/**
 * Who may use a payment method (MethodAccess), on every way to pay in the bot: a customer on its block list is never
 * offered it and a tap on it is refused in a popup, nothing ordered; one on its allow list pays with it while it is off
 * and whatever their account's age; anyone else while it is on and their account is old enough. The wallet and the
 * outside row take no lists and ask no age; a free plan still comes, through the wallet.
 */
final class PaymentAccessBotTest extends BotTestCase
{
    private Server $server;
    private Plan $plan;
    private User $ali;
    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-14 10:00:00');
        $this->withoutQr();
        $this->server = $this->sellingServer();
        $this->plan = $this->plan(on: $this->server);
        $this->ali = $this->wallet($this->aged($this->customer(), 40), '500000.00');
        $this->card = $this->cardMethod();
    }

    /** On or off × an account old enough or too young × the allow list, the block list or neither. */
    public function testTheRuleOnOffYoungOldAllowBlockAndNone(): void
    {
        $access = $this->service(MethodAccess::class);
        $old = $this->ali;
        $young = $this->aged($this->customer(['telegram_id' => 5252]), 5);
        // «its switch, the customer's account (the method asks 30 days), their rule» => what they are offered.
        $expected = [
            'on old none' => MethodState::On,
            'on young none' => MethodState::Young,
            'off old none' => MethodState::Off,
            'off young none' => MethodState::Off,
            'on old allow' => MethodState::Allowed,
            'on young allow' => MethodState::Allowed,
            'off old allow' => MethodState::Allowed,
            'off young allow' => MethodState::Allowed,
            'on old block' => MethodState::Blocked,
            'on young block' => MethodState::Blocked,
            'off old block' => MethodState::Blocked,
            'off young block' => MethodState::Blocked,
        ];
        foreach ($expected as $case => $state) {
            [$switch, $age, $rule] = explode(' ', $case);
            $this->card->forceFill(['enabled' => $switch === 'on', 'min_account_days' => 30])->save();
            $customer = $age === 'old' ? $old : $young;
            PaymentMethodUser::query()->delete();
            if ($rule !== 'none') {
                $this->rule($this->card, $customer, MethodRule::from($rule));
            }
            self::assertSame($state, $access->state($this->card, $customer), $case);
            self::assertSame($state->offered(), $this->service(PaymentMethods::class)->payable($this->card->id, OrderType::Purchase, null, $customer) !== null, $case);
        }

        // No age rule: any account is old enough.
        $this->card->forceFill(['enabled' => true, 'min_account_days' => null])->save();
        PaymentMethodUser::query()->delete();
        self::assertSame(MethodState::On, $access->state($this->card, $young));
        self::assertSame(40, MethodAccess::accountDays($old));
    }

    public function testAGuestIsOfferedOnlyAMethodSwitchedOnThatAsksNoAge(): void
    {
        $methods = $this->service(PaymentMethods::class);
        $aged = $this->cardMethod('کارت قدیمی‌ها', overrides: ['min_account_days' => 30]);
        $off = $this->cardMethod('کارت خاموش', overrides: ['enabled' => false]);

        $listed = array_map(static fn(PaymentMethod $method): int => $method->id, $methods->forOrder(OrderType::Purchase, null));
        self::assertContains($this->card->id, $listed);
        self::assertNotContains($aged->id, $listed, 'an age asked: the checkout, the customer known, decides');
        self::assertNotContains($off->id, $listed);
    }

    public function testTheWalletTakesNoListsAndAsksNoAge(): void
    {
        $wallet = $this->walletMethod();
        $wallet->forceFill(['min_account_days' => 90])->save();
        $this->rule($wallet, $this->ali, MethodRule::Block);
        $access = $this->service(MethodAccess::class);

        self::assertSame(MethodState::On, $access->state($wallet, $this->ali), 'its switch alone');
        $wallet->forceFill(['enabled' => false])->save();
        $this->rule($wallet, $this->ali, MethodRule::Allow);
        self::assertSame(MethodState::Off, $access->state($wallet, $this->ali), 'an allow row does not switch it on');
    }

    public function testTheCheckoutOffersWhatTheCustomerMayUseAndRefusesABlockedOneInAPopup(): void
    {
        $off = $this->cardMethod('کارت ویژه', overrides: ['enabled' => false]);
        $aged = $this->cardMethod('کارت قدیمی‌ها', overrides: ['min_account_days' => 60]);
        $this->rule($off, $this->ali, MethodRule::Allow);

        $this->send($this->tap($this->checkoutOf($this->plan, $this->server)));
        $offered = $this->callbacks(0);
        self::assertContains($this->payButton($this->plan, $this->server, $this->card), $offered);
        self::assertContains($this->payButton($this->plan, $this->server, $off), $offered, 'off, but on for them: their allow list');
        self::assertNotContains($this->payButton($this->plan, $this->server, $aged), $offered, 'their account is 40 days old');

        // Blocked on the card since the checkout was drawn: a popup, nothing ordered, the checkout again without it.
        $this->rule($this->card, $this->ali, MethodRule::Block);
        $this->send($this->tap($this->payButton($this->plan, $this->server, $this->card)));

        self::assertSame(self::text(BotText::CheckoutMethodBlocked), $this->popup());
        self::assertSame(0, Order::query()->count());
        self::assertNotContains($this->payButton($this->plan, $this->server, $this->card), $this->offered());
        self::assertContains($this->payButton($this->plan, $this->server, $off), $this->offered());
    }

    public function testOnTheAllowListTheyPayWithAMethodSwitchedOff(): void
    {
        $this->card->forceFill(['enabled' => false, 'min_account_days' => 365])->save();
        $this->rule($this->card, $this->ali, MethodRule::Allow);

        $this->send($this->tap($this->payButton($this->plan, $this->server, $this->card)));

        $payment = Payment::query()->sole();
        self::assertSame([$this->card->id, PaymentStatus::Pending], [$payment->payment_method_id, $payment->status]);
        self::assertSame([$this->cardInstructions('120000')], $this->said(), 'the card to transfer to, as for anyone');
    }

    public function testTheCheckoutRefusesInTheCustomersWordsAndTheWalletStillSettlesAFreeOrder(): void
    {
        $checkout = $this->service(Checkout::class);
        $orders = $this->service(OrderService::class);
        $open = fn(User $customer): \Closure => fn(?OrderKey $key): Order => $orders->openTopUp($customer, 50000, $key);
        $young = $this->aged($this->customer(['telegram_id' => 5252]), 2);

        $this->card->forceFill(['min_account_days' => 30])->save();
        try {
            $checkout->pay($young, $this->card, OrderType::WalletTopUp, '50000', $open($young));
            self::fail('a younger account than the method asks');
        } catch (MethodUnavailableException $e) {
            self::assertFalse($e->isBlocked());
            self::assertSame(MethodUnavailableException::young($this->card)->getMessage(), $e->getMessage());
        }

        $this->rule($this->card, $this->ali, MethodRule::Block);
        try {
            $checkout->pay($this->ali, $this->card, OrderType::WalletTopUp, '50000', $open($this->ali));
            self::fail('on its block list');
        } catch (MethodUnavailableException $e) {
            self::assertTrue($e->isBlocked());
        }
        self::assertSame(0, Order::query()->count(), 'nothing ordered');

        // Nothing to pay: the wallet row settles it, whichever way was picked.
        $free = $this->plan(['name' => 'رایگان', 'price' => '0.00'], $this->server);
        $result = $checkout->pay($this->ali, $this->card, OrderType::Purchase, '0', fn(?OrderKey $key): Order => $orders->openPurchase($this->ali, $free, $this->server, $key));
        self::assertSame(OrderStatus::Fulfilled, $result->order()->status);
    }

    public function testAFreePlanStillComesThroughTheWalletForACustomerBlockedOnTheCard(): void
    {
        $free = $this->plan(['name' => 'تست رایگان', 'price' => '0.00'], $this->server);
        $this->walletMethod()->forceFill(['sort' => 99])->save();
        $this->rule($this->card, $this->ali, MethodRule::Block);

        $this->send($this->tap($this->checkoutOf($free, $this->server)));
        $take = $this->inlineKeyboard(0)[0][0];
        self::assertSame([self::text(BotText::CheckoutFree), $this->payButton($free, $this->server, $this->card)], [$take['text'], $take['callback_data']], 'the first way switched on, whatever their block list: nothing is taken');

        $this->send($this->tap($take['callback_data']));
        self::assertNull($this->popup(), 'no block popup for nothing to pay');
        self::assertSame(OrderStatus::Fulfilled, Order::query()->sole()->status);
        self::assertSame($this->walletMethod()->id, Payment::query()->sole()->payment_method_id, 'settled by the wallet');
    }

    /**
     * The shop's wallet switched off, the only card asking an older account — or blocking the customer —: a free plan's
     * checkout still has its «🎁 دریافت رایگان» (0.11.0 had it for everyone), and the wallet settles it.
     */
    public function testAFreePlanComesWhileTheWalletIsOffForAYoungOrBlockedCustomer(): void
    {
        $free = $this->plan(['name' => 'رایگان', 'price' => '0.00'], $this->server);
        $this->walletMethod()->forceFill(['enabled' => false])->save();
        $this->card->forceFill(['min_account_days' => 30])->save();
        $young = $this->aged($this->customer(['telegram_id' => 5252]), 1);

        $this->send($this->tap($this->checkoutOf($free, $this->server), 5252));
        $take = $this->inlineKeyboard(0)[0][0];
        self::assertSame([self::text(BotText::CheckoutFree), $this->payButton($free, $this->server, $this->card)], [$take['text'], $take['callback_data']]);
        $this->send($this->tap($take['callback_data'], 5252));
        self::assertSame([$young->id, OrderStatus::Fulfilled], [Order::query()->sole()->user_id, Order::query()->sole()->status]);

        $this->card->forceFill(['min_account_days' => null])->save();
        $this->rule($this->card, $this->ali, MethodRule::Block);
        $this->send($this->tap($this->checkoutOf($free, $this->server)));
        $take = $this->inlineKeyboard(0)[0][0];
        self::assertSame(self::text(BotText::CheckoutFree), $take['text']);
        $this->send($this->tap($take['callback_data']));
        self::assertSame(2, Order::query()->where('status', OrderStatus::Fulfilled->value)->count());
        self::assertSame(0, Payment::query()->where('payment_method_id', $this->card->id)->count(), 'nothing asked on the card');
    }

    /** One pay tap reads the customer's rules only by their unique key (method and customer): never all their rows. */
    public function testAPayTapReadsOnlyTheRulesOfTheMethodPicked(): void
    {
        $this->cardMethod('کارت دوم');
        $this->send($this->tap($this->checkoutOf($this->plan, $this->server)));
        $reads = [];
        $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$reads): void {
            if (str_contains($query->sql, self::sqlTable('payment_method_users'))) {
                $reads[] = $query->sql;
            }
        }, fn() => $this->send($this->tap($this->payButton($this->plan, $this->server, $this->card))));

        self::assertNotSame([], $reads);
        foreach ($reads as $sql) {
            self::assertMatchesRegularExpression('/\bwhere\b.*payment_method_id/i', $sql, 'a read of every rule of theirs');
        }
        self::assertSame(PaymentStatus::Pending, Payment::query()->sole()->status);
    }

    public function testPaymentsAreMadeOnlyWithAMethodTheOrdersCustomerMayUse(): void
    {
        $payments = $this->service(PaymentService::class);
        $this->card->forceFill(['enabled' => false])->save();
        $this->rule($this->card, $this->ali, MethodRule::Allow);

        $payment = $payments->createForOrder($this->purchaseOrder($this->ali, $this->plan, $this->server), $this->card)['payment'];
        self::assertSame(PaymentStatus::Pending, $payment->status, 'no refusal for a switched-off method: they are on its allow list');

        $other = $this->aged($this->customer(['telegram_id' => 5353]), 365);
        try {
            $payments->createForOrder($this->purchaseOrder($other, $this->plan, $this->server), $this->card);
            self::fail('switched off, and not on its allow list');
        } catch (MethodUnavailableException $e) {
            self::assertSame(MethodUnavailableException::off($this->card)->getMessage(), $e->getMessage());
        }

        $this->card->forceFill(['enabled' => true])->save();
        $this->rule($this->card, $other, MethodRule::Block);
        try {
            $payments->createForOrder($this->purchaseOrder($other, $this->plan, $this->server), $this->card);
            self::fail('on its block list');
        } catch (MethodUnavailableException $e) {
            self::assertTrue($e->isBlocked());
        }

        // A free order is settled by the wallet even switched off; an automatic renewal's wallet, switched on, as ever.
        $this->walletMethod()->forceFill(['enabled' => false])->save();
        $free = $this->purchaseOrder($this->ali, $this->plan(['price' => '0.00'], $this->server), $this->server, ['amount' => '0.00']);
        self::assertSame(PaymentStatus::Paid, $payments->createForOrder($free, $this->walletMethod())['payment']->status);
    }

    public function testATopUpAndAnAgentsTrafficRefuseABlockedCustomerInAPopup(): void
    {
        $this->rule($this->card, $this->ali, MethodRule::Block);

        $this->send($this->tap(TopUpHandler::checkoutCallback(100000)));
        self::assertNotContains(CallbackData::build(TopUpHandler::checkoutCallback(100000), $this->card->id), $this->callbacks(0), 'not offered');
        $this->send($this->tap(CallbackData::build(TopUpHandler::checkoutCallback(100000), $this->card->id)));
        self::assertSame(self::text(BotText::CheckoutMethodBlocked), $this->popup());
        self::assertSame(0, Order::query()->count());

        $agent = $this->agent(overrides: ['telegram_id' => 6161]);
        $this->agentBot($agent);
        $this->rule($this->card, $agent, MethodRule::Block);
        $this->send($this->tap(CallbackData::build(AgencyHandler::checkoutCallback(50), $this->card->id), 6161));
        self::assertSame(self::text(BotText::CheckoutMethodBlocked), $this->popup());
        self::assertSame(0, Order::query()->count());

        // Allowed while it is off: their traffic paid by card.
        $this->card->forceFill(['enabled' => false])->save();
        $this->rule($this->card, $agent, MethodRule::Allow);
        $this->send($this->tap(CallbackData::build(AgencyHandler::checkoutCallback(50), $this->card->id), 6161));
        self::assertSame([OrderType::Traffic, $this->card->id], [Order::query()->sole()->type, Payment::query()->sole()->payment_method_id]);
    }

    public function testARenewalAnExtraAndABuiltServiceRefuseABlockedCustomerInAPopupAndTakeOneAllowed(): void
    {
        $this->extrasOnSale();
        $this->customServicesOn([$this->server]);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_1'));
        $this->card->forceFill(['enabled' => false])->save();
        $checkouts = [
            'a renewal' => [RenewalHandler::checkoutCallback($service->id), OrderType::Renewal],
            'an extra' => [ExtrasHandler::checkoutCallback($service->id, ExtraKind::Traffic, 10), OrderType::ExtraTraffic],
            'a built service' => [CustomServiceHandler::checkoutCallback(10, 30, $this->server->id), OrderType::Purchase],
        ];
        foreach ($checkouts as $what => [$checkout, $type]) {
            // On their allow list when the checkout is drawn, on the block list when they pay.
            $this->rule($this->card, $this->ali, MethodRule::Allow);
            $this->send($this->tap($checkout));
            $pay = $this->payWith($this->card);
            $this->rule($this->card, $this->ali, MethodRule::Block);
            $orders = Order::query()->count();

            $this->send($this->tap($pay));
            self::assertSame(self::text(BotText::CheckoutMethodBlocked), $this->popup(), $what);
            self::assertSame($orders, Order::query()->count(), "{$what}: nothing ordered");
            self::assertNotContains($pay, $this->offered(), "{$what}: the checkout again, without it");

            $this->rule($this->card, $this->ali, MethodRule::Allow);
            $this->send($this->tap($pay));
            self::assertSame([$type, $this->card->id], [Order::query()->latest('id')->firstOrFail()->type, Payment::query()->latest('id')->firstOrFail()->payment_method_id], $what);
        }
        self::assertSame('500000.00', $this->ali->balance());
    }

    /** What the checkout's button that pays with `$method` sends. */
    private function payWith(PaymentMethod $method): string
    {
        foreach ($this->inlineKeyboard($this->buttonsCall()) as $row) {
            foreach ($row as $button) {
                if (str_contains((string) $button['text'], $method->label)) {
                    return (string) $button['callback_data'];
                }
            }
        }

        self::fail("«{$method->label}» was not offered.");
    }

    /** The customer's account made `$days` days ago. */
    private function aged(User $customer, int $days): User
    {
        $customer->forceFill(['created_at' => now()->subDays($days)])->save();

        return $customer;
    }

    private function rule(PaymentMethod $method, User $customer, MethodRule $rule): void
    {
        PaymentMethodUser::query()->updateOrCreate(['payment_method_id' => $method->id, 'user_id' => $customer->id], ['rule' => $rule, 'note' => 'رسید جعلی', 'created_by' => 'admin']);
    }
}
