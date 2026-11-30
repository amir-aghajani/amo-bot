<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Exceptions\ValidationException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\MethodUnavailableException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentCard;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentCards;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Users\Models\CustomerGroup;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;

/**
 * A card limited to customer groups (Payments\Services\PaymentCards): a member of one of its groups is shown one of their
 * groups' cards — switched on, with room for the sum today —, and one of the cards for everyone only when none of those
 * has room; nobody outside a card's groups is ever shown it, a visitor the cards for everyone alone. A payment keeps the
 * card it was shown. The method's form keeps each card's groups (`group_ids`: the shop's, each once; empty: everyone;
 * left out: a kept card keeps its own), and the methods screen names them in the groups' order.
 */
final class PaymentCardGroupsTest extends DatabaseTestCase
{
    private const VIP_CARD = '5892101012345670';
    private const GOLD_CARD = '6104337812345674';

    private PaymentMethod $method;
    private PaymentCard $everyone;
    private PaymentCard $vipCard;
    private PaymentCard $goldCard;
    private CustomerGroup $vip;
    private CustomerGroup $gold;
    private User $ali;
    private User $sara;
    private User $both;
    private User $reza;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-29 12:00:00');
        $this->ali = $this->customer(['telegram_id' => 7001]);
        $this->sara = $this->customer(['telegram_id' => 7002, 'first_name' => 'Sara']);
        $this->both = $this->customer(['telegram_id' => 7003, 'first_name' => 'Nima']);
        $this->reza = $this->customer(['telegram_id' => 7004, 'first_name' => 'Reza']);
        $this->vip = $this->customerGroup('VIP', [$this->ali, $this->both]);
        $this->gold = $this->customerGroup('طلایی', [$this->sara, $this->both]);

        $this->method = $this->cardMethod();
        $this->everyone = $this->method->cards()->firstOrFail();
        $this->vipCard = $this->paymentCard($this->method, ['number' => self::VIP_CARD]);
        $this->vipCard->groups()->attach($this->vip->id);
        $this->goldCard = $this->paymentCard($this->method, ['number' => self::GOLD_CARD]);
        $this->goldCard->groups()->attach($this->gold->id);
    }

    public function testAMemberIsShownTheirGroupsCardsAndNobodyElseIs(): void
    {
        self::assertSame([$this->vipCard->id], $this->shown($this->ali), 'their group\'s card, never the one for everyone while it has room');
        self::assertSame([$this->goldCard->id], $this->shown($this->sara));
        self::assertEqualsCanonicalizing([$this->vipCard->id, $this->goldCard->id], $this->shown($this->both), 'in two groups: either group\'s card');
        self::assertSame([$this->everyone->id], $this->shown($this->reza), 'in no group: the card for everyone alone');
    }

    public function testTheCardsForEveryoneOnlyWhenNoneOfTheirGroupsCardsHasRoom(): void
    {
        $this->vipCard->forceFill(['daily_cap' => '150000'])->save();
        $this->cardPayment($this->topUpOrder($this->reza, '100000'), $this->method, ['card_id' => $this->vipCard->id, 'status' => PaymentStatus::Paid, 'paid_at' => now()]);
        self::assertSame([$this->everyone->id], $this->shown($this->ali, '60000'), 'their card full for the sum: the card for everyone');
        self::assertSame([$this->vipCard->id], $this->shown($this->ali, '50000'), 'a sum it still has room for: theirs');

        $this->vipCard->forceFill(['daily_cap' => null, 'enabled' => false])->save();
        self::assertSame([$this->everyone->id], $this->shown($this->ali), 'their card switched off: the card for everyone');
        self::assertEqualsCanonicalizing([$this->goldCard->id], $this->shown($this->both), 'one of their groups\' cards left: that one');

        $this->everyone->forceFill(['enabled' => false])->save();
        $methods = $this->service(PaymentMethods::class);
        self::assertSame([], $methods->forOrder(OrderType::WalletTopUp, '100000.00', $this->ali), 'none of theirs, none for everyone: the method is not offered');
        self::assertSame([], $methods->forOrder(OrderType::WalletTopUp, null, $this->ali), 'nor for any amount');
        $order = $this->topUpOrder($this->ali, '100000');
        $this->expectNoCard($order);
        self::assertSame([$this->method->id], self::ids($methods->forOrder(OrderType::WalletTopUp, '100000.00', $this->sara)), 'another group\'s card is no help to them, but its own members still pay');

        $this->vipCard->forceFill(['enabled' => true])->save();
        self::assertSame($this->vipCard->id, $this->pay($order)->card_id);
    }

    public function testNobodyOutsideACardsGroupsIsShownItNorAVisitor(): void
    {
        $this->everyone->forceFill(['enabled' => false])->save();
        $methods = $this->service(PaymentMethods::class);

        foreach (['100000.00', null] as $amount) {
            self::assertSame([], $methods->forOrder(OrderType::WalletTopUp, $amount, $this->reza), 'in no group: the groups\' cards are not theirs');
            self::assertSame([], $methods->forOrder(OrderType::WalletTopUp, $amount), 'a visitor: the cards for everyone alone');
            self::assertSame([$this->method->id], self::ids($methods->forOrder(OrderType::WalletTopUp, $amount, $this->ali)));
        }
        self::assertNull($methods->payable($this->method->id, OrderType::WalletTopUp, '100000.00', $this->reza));
        try {
            $methods->allow($this->method, OrderType::WalletTopUp, '100000.00', $this->reza);
            self::fail('no card they may be shown');
        } catch (MethodUnavailableException $e) {
            self::assertSame('«کارت به کارت (ملت)» امروز برای این مبلغ در دسترس نیست؛ روش دیگری انتخاب کنید.', $e->getMessage());
        }
        $this->expectNoCard($this->topUpOrder($this->reza, '100000'));
    }

    public function testAPaymentKeepsTheCardItWasShownWhateverItsGroupsBecome(): void
    {
        $order = $this->topUpOrder($this->ali, '100000');
        $payment = $this->pay($order);
        self::assertSame($this->vipCard->id, $payment->card_id);

        $this->vipCard->groups()->sync([$this->gold->id]);
        self::assertSame([$payment->id, $this->vipCard->id], [$this->pay($order)->id, $this->pay($order)->card_id], 'the same payment, the same card');
        self::assertSame([$this->everyone->id], $this->shown($this->ali), 'a new one: the groups as they are now');
    }

    public function testAPaymentFirstSentToSupportIsGivenOneOfItsCustomersCardsLater(): void
    {
        $this->botSettings('general', ['support_contact' => '@amo_support']);
        $this->botSettings('payments', ['card_to_support' => true]);
        $this->everyone->forceFill(['enabled' => false])->save();
        $ali = $this->pay($this->topUpOrder($this->ali, '100000'));
        $sara = $this->pay($this->topUpOrder($this->sara, '100000'));
        self::assertSame([null, null], [$ali->card_id, $sara->card_id], 'no card while support gives one');

        $this->botSettings('payments', ['card_to_support' => false]);
        self::assertSame([$ali->id, $this->vipCard->id], [$this->pay($ali->order)->id, $this->pay($ali->order)->card_id], 'their group\'s card');
        self::assertSame($this->goldCard->id, $this->pay($sara->order)->card_id);
        $reza = $this->topUpOrder($this->reza, '100000');
        $this->expectNoCard($reza);
    }

    public function testTheFormKeepsEachCardsGroupsAndTheScreenNamesThemInTheGroupsOrder(): void
    {
        $methods = $this->service(PaymentMethods::class);
        $rows = fn(array $changes = []): array => array_map(static fn(PaymentCard $card): array => ($changes[$card->id] ?? []) + ['id' => $card->id, 'number' => $card->number, 'holder' => $card->holder], [$this->everyone, $this->vipCard, $this->goldCard]);

        $methods->update($this->method, ['cards' => $rows([$this->vipCard->id => ['group_ids' => [$this->gold->id, $this->vip->id, (string) $this->vip->id]]])]);
        self::assertSame([[], [[$this->vip->id, 'VIP'], [$this->gold->id, 'طلایی']], [[$this->gold->id, 'طلایی']]], $this->groupsShown(), 'each once, in the groups\' order; a card sent without its groups keeps them');

        $this->gold->forceFill(['sort' => 0])->save();
        self::assertSame([[$this->gold->id, 'طلایی'], [$this->vip->id, 'VIP']], $this->groupsShown()[1], 'the groups reordered: so are its');

        $methods->update($this->method, ['cards' => [
            ...$rows([$this->vipCard->id => ['group_ids' => []]]),
            ['number' => '6273530011220004', 'holder' => 'Sara'],
            ['number' => '6037997700000004', 'holder' => 'Nima', 'group_ids' => [$this->vip->id]],
        ]]);
        self::assertSame([[], [], [[$this->gold->id, 'طلایی']], [], [[$this->vip->id, 'VIP']]], $this->groupsShown(), 'empty: everyone; a new card for everyone unless given its groups');
    }

    public function testTheFormRefusesAnythingButTheShopsGroupsEveryRefusalAtOnce(): void
    {
        $other = CurrentBot::run($this->agentBot(), fn(): CustomerGroup => $this->customerGroup('VIP'));
        $methods = $this->service(PaymentMethods::class);
        $card = fn(PaymentCard $card, mixed $groups): array => ['id' => $card->id, 'number' => $card->number, 'holder' => $card->holder, 'group_ids' => $groups];

        foreach ([
            [$this->vip->name, 'کارت ۲: گروه‌های این کارت را به صورت فهرست بفرستید.'],
            [['a' => $this->vip->id], 'کارت ۲: گروه‌های این کارت را به صورت فهرست بفرستید.'],
            [[0], 'کارت ۲: گروه‌های این کارت را به صورت فهرست بفرستید.'],
            [[$this->vip->id . 'abc'], 'کارت ۲: گروه‌های این کارت را به صورت فهرست بفرستید.'],
            [null, 'کارت ۲: گروه‌های این کارت را به صورت فهرست بفرستید.'],
            [[999], 'کارت ۲: یکی از گروه‌های این کارت پیدا نشد؛ صفحه را دوباره باز کنید.'],
            [[$this->vip->id, $other->id], 'کارت ۲: یکی از گروه‌های این کارت پیدا نشد؛ صفحه را دوباره باز کنید.'],
        ] as [$groups, $refusal]) {
            try {
                $methods->update($this->method, ['cards' => [$card($this->everyone, [$this->gold->id]), $card($this->vipCard, $groups), $card($this->goldCard, [999])]]);
                self::fail('refused: ' . json_encode($groups));
            } catch (ValidationException $e) {
                self::assertSame(['cards' => [$refusal, 'کارت ۳: یکی از گروه‌های این کارت پیدا نشد؛ صفحه را دوباره باز کنید.']], $e->errors(), 'every refusal at once, each under its card');
            }
        }
        self::assertSame([[], [[$this->vip->id, 'VIP']], [[$this->gold->id, 'طلایی']]], $this->groupsShown(), 'nothing saved');
    }

    public function testAGroupDeletedMeanwhileIsRefusedNeverDropped(): void
    {
        $gone = $this->customerGroup('رفته');
        $rows = $this->service(PaymentCards::class)->read(['cards' => [['id' => $this->vipCard->id, 'number' => self::VIP_CARD, 'holder' => 'AmoBot', 'group_ids' => [$gone->id]]]], $this->method);
        $gone->delete();

        try {
            $this->service(PaymentCards::class)->keep($this->method, $rows);
            self::fail('a card in no group of its own would be shown to everyone');
        } catch (ValidationException $e) {
            self::assertSame(['cards' => ['یکی از گروه‌های کارت‌ها پیدا نشد؛ صفحه را دوباره باز کنید.']], $e->errors());
        }
        self::assertSame([$this->vip->id], $this->vipCard->groups()->allRelatedIds()->all());
    }

    public function testTheScreenReadsEveryCardsGroupsAtOnce(): void
    {
        $methods = $this->service(PaymentMethods::class);
        // The reads alone: the panels' feed counts the writes before it on the next statement.
        $count = function () use ($methods): int {
            $this->db()->flushQueryLog();
            $this->db()->enableQueryLog();
            $methods->all();
            $this->db()->disableQueryLog();
            $selects = count(array_filter($this->db()->getQueryLog(), static fn(array $query): bool => str_starts_with($query['query'], 'select')));
            // The connection outlives the test: a log left behind would be the next test's.
            $this->db()->flushQueryLog();

            return $selects;
        };
        // The shop's settings are read once, then kept.
        $count();
        $three = $count();
        foreach (['6273530011220004', '6037997700000004', '6104337812340006'] as $number) {
            $this->paymentCard($this->method, ['number' => $number])->groups()->attach([$this->vip->id, $this->gold->id]);
        }

        self::assertSame($three, $count(), 'six cards read as three are');
    }

    /**
     * The cards `$customer`'s new payments of `$amount` are shown, each once.
     *
     * @return list<int>
     */
    private function shown(User $customer, string $amount = '100000'): array
    {
        $shown = [];
        for ($i = 0; $i < 30; ++$i) {
            $payment = $this->pay($this->topUpOrder($customer, $amount));
            $shown[(int) $payment->card_id] = true;
            // Taking no room: the next payment is picked as this one was.
            $payment->forceFill(['status' => PaymentStatus::Cancelled])->save();
        }

        return array_keys($shown);
    }

    /** The order's card payment, as the checkout makes it (PaymentService::createForOrder()). */
    private function pay(Order $order): Payment
    {
        return $this->service(PaymentService::class)->createForOrder($order, $this->method)['payment'];
    }

    private function expectNoCard(Order $order): void
    {
        try {
            $this->pay($order);
            self::fail('no card they may be shown has room');
        } catch (MethodUnavailableException $e) {
            self::assertSame(['method_id' => [$e->getMessage()]], $e->errors());
        }
        self::assertSame(0, $order->payments()->count(), 'nothing made');
    }

    /**
     * The groups the methods screen names for each card of the method, in its order: [id, name] each.
     *
     * @return list<list<array{int, string}>>
     */
    private function groupsShown(): array
    {
        $row = $this->service(PaymentMethods::class)->presentOne($this->method->refresh());

        return array_map(static fn(array $card): array => array_map(static fn(array $group): array => [$group['id'], $group['name']], $card['groups']), $row['cards']);
    }

    /**
     * @param list<PaymentMethod> $methods
     * @return list<int>
     */
    private static function ids(array $methods): array
    {
        return array_map(static fn(PaymentMethod $method): int => $method->id, $methods);
    }
}
