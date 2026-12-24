<?php

declare(strict_types=1);

namespace Tests\Feature\Imports\Core;

use App\Core\Security\Encrypter;
use App\Modules\Imports\Choices;
use App\Modules\Imports\Links;
use App\Modules\Imports\Models\Import;
use App\Modules\Imports\Models\ImportLink;
use App\Modules\Imports\Records\ImportedCard;
use App\Modules\Imports\Records\ImportedCashbackRule;
use App\Modules\Imports\Records\ImportedMethodRule;
use App\Modules\Imports\Records\ImportedPaymentMethod;
use App\Modules\Imports\Writers\CardWriter;
use App\Modules\Imports\Writers\CashbackWriter;
use App\Modules\Imports\Writers\MethodRuleWriter;
use App\Modules\Imports\Writers\PaymentMethodWriter;
use App\Modules\Imports\Writers\Run;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\MethodSettings;
use App\Modules\Payments\Models\PaymentCard;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Rewards\Models\CashbackRule;
use App\Modules\Rewards\Services\CashbackSettings;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\CustomerGroups;

/**
 * The payment stages, writer by writer: a gateway made through its own form, switched off with the form's defaults, or
 * linked to the shop's of its driver; the card settings on the card method the cards stage made, never the owner's; the
 * customers' blocks and allows, an allow only on a method the import made; the cashback rules switched off. Each brought
 * once.
 */
final class PaymentMethodsStageTest extends ImportTestCase
{
    private const ABAN_KEY = 'ag_live_a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2a2';
    private const MERCHANT = '1a2b3c4d-1a2b-1a2b-1a2b-1a2b3c4d5e6f';

    private Import $import;

    protected function setUp(): void
    {
        parent::setUp();
        $this->import = $this->started();
        $this->import->forceFill(['reviewer' => 'owner'])->save();
    }

    public function testAGatewayIsMadeSwitchedOffThroughItsFormAndBroughtOnce(): void
    {
        $run = $this->runOf();

        $this->methods()->write($run, new ImportedPaymentMethod('zarinpal', 'zarinpal', ['merchant_id' => self::MERCHANT], '50000', '5000000'));
        $this->methods()->write($run, new ImportedPaymentMethod('iranpay4', 'abangateway', ['api_key' => self::ABAN_KEY]));

        $zarinpal = PaymentMethod::query()->where('driver', 'zarinpal')->sole();
        self::assertSame(['زرین‌پال', false, '50000.00', '5000000.00'], [$zarinpal->label, $zarinpal->enabled, $zarinpal->min_amount, $zarinpal->max_amount]);
        self::assertSame(['merchant_id' => self::MERCHANT, 'sandbox' => false], $this->settings($zarinpal), 'the key kept as the form keeps it, the sandbox switch its default');
        self::assertSame(['api_key' => self::ABAN_KEY, 'show_card' => true], $this->settings(PaymentMethod::query()->where('driver', 'abangateway')->sole()));
        self::assertSame(['created' => 2, 'linked' => 0, 'skipped' => 0], self::tallied($run)['payment_methods']);

        $again = $this->runOf();
        $this->methods()->write($again, new ImportedPaymentMethod('zarinpal', 'zarinpal', ['merchant_id' => self::MERCHANT]));
        self::assertSame(1, PaymentMethod::query()->where('driver', 'zarinpal')->count());
        self::assertSame(['created' => 0, 'linked' => 1, 'skipped' => 0], self::tallied($again)['payment_methods']);
    }

    public function testTheShopsOwnMethodOfTheDriverIsLinkedAndLeftAsItIs(): void
    {
        $own = $this->zarinpalMethod('درگاه من');
        $run = $this->runOf();

        $this->methods()->write($run, new ImportedPaymentMethod('zarinpal', 'zarinpal', ['merchant_id' => '9f9f9f9f-1a2b-1a2b-1a2b-1a2b3c4d5e6f'], '1000'));

        self::assertSame(1, PaymentMethod::query()->where('driver', 'zarinpal')->count());
        self::assertSame(['درگاه من', true, null], [$own->refresh()->label, $own->enabled, $own->min_amount]);
        self::assertSame($own->id, $this->service(Links::class)->target($this->import, Links::PAYMENT_METHOD, 'zarinpal'));
        self::assertSame(['created' => 0, 'linked' => 1, 'skipped' => 0], self::tallied($run)['payment_methods']);
    }

    public function testAKeyTheFormRefusesIsNamedInItsWords(): void
    {
        $run = $this->runOf();

        $this->methods()->write($run, new ImportedPaymentMethod('iranpay4', 'abangateway', ['api_key' => 'sk_not_an_aban_key']));

        self::assertSame(0, PaymentMethod::query()->where('driver', 'abangateway')->count());
        $problem = $run->problems()[0];
        self::assertSame(['payment_methods', 'iranpay4', 'refused'], [$problem['kind'], $problem['source_key'], $problem['reason']]);
        self::assertStringStartsWith("\u{2068}آبان گیت وی\u{2069}: کلید API آبان گیت وی با", (string) $problem['detail']);
    }

    /** A record whose values name a switch, a driver or a name of their own still makes the method the import says: off. */
    public function testAGatewayComesSwitchedOffWhateverItsRecordSays(): void
    {
        $run = $this->runOf();

        $this->methods()->write($run, new ImportedPaymentMethod('zarinpal', 'zarinpal', ['merchant_id' => self::MERCHANT, 'enabled' => '1', 'driver' => 'manual', 'label' => 'روشن']));

        $zarinpal = PaymentMethod::query()->where('driver', 'zarinpal')->sole();
        self::assertSame(['زرین‌پال', false], [$zarinpal->label, $zarinpal->enabled]);
        self::assertSame(['created' => 1, 'linked' => 0, 'skipped' => 0], self::tallied($run)['payment_methods']);
    }

    /**
     * What the bots keep of each gateway that comes, run through its own form (the readers' evidence, Payments): it
     * saves, switched off — NOWPayments too, which neither keeps a dollar rate of: it asks at the shop's dollar rate
     * («نرخ ارز», its form's 0).
     */
    public function testWhatTheBotsKeepOfAGatewayIsWhatItsFormTakes(): void
    {
        $run = $this->runOf();
        $kept = [
            new ImportedPaymentMethod('iranpay2', 'cubepay', ['token' => 'cube_token_123456', 'fee_percent' => '3.5']),
            new ImportedPaymentMethod('cubepay', 'cubepay', ['token' => 'cube_token_654321', 'fee_fixed' => '5000']),
            new ImportedPaymentMethod('aqayepardakht', 'aqayepardakht', ['pin' => 'ABCD1234EFGH']),
            new ImportedPaymentMethod('variza', 'variza', ['api_key' => 'vz_live_0123456789abcdef', 'webhook_secret' => 'whsec_0123']),
            new ImportedPaymentMethod('atlaspay', 'atlaspay', ['api_key' => 'atlas_key_123456']),
            new ImportedPaymentMethod('rialit', 'rialit', ['api_key' => 'rialit_key_123456']),
            new ImportedPaymentMethod('nowpayment', 'nowpayments', ['api_key' => 'NOWP-KEY-0123456789', 'ipn_secret' => 'ipn-secret-123']),
        ];
        foreach ($kept as $record) {
            $this->methods()->write($run, $record);
        }

        self::assertSame(['aqayepardakht' => false, 'atlaspay' => false, 'cubepay' => false, 'nowpayments' => false, 'rialit' => false, 'variza' => false], PaymentMethod::query()->whereNotIn('driver', ['wallet', 'outside'])->orderBy('driver')->pluck('enabled', 'driver')->all(), 'one of a driver: the second CubePay linked to the first');
        self::assertSame(['card' => 'random'], array_intersect_key($this->settings(PaymentMethod::query()->where('driver', 'variza')->sole()), ['card' => true]), 'the card a payment goes to, the form\'s default');
        self::assertSame(['usd_rate' => 0], array_intersect_key($this->settings(PaymentMethod::query()->where('driver', 'nowpayments')->sole()), ['usd_rate' => true]), 'no rate of its own: the shop\'s');
        self::assertSame(['created' => 6, 'linked' => 1, 'skipped' => 0], self::tallied($run)['payment_methods']);
        self::assertSame([], $run->problems());
    }

    public function testTheCardSettingsConfigureTheMethodTheCardsStageMadeAndKeepItsCards(): void
    {
        $run = $this->runOf();
        $this->service(CardWriter::class)->write($run, new ImportedCard('6037997700000004', '6037997700000004', 'علی رضایی', 'ملت'));
        $method = PaymentMethod::query()->where('driver', 'manual')->sole();

        $this->methods()->write($run, new ImportedPaymentMethod('card', 'manual', ['instructions' => 'رسید را بفرستید'], '20000', '1000000'));

        $method->refresh();
        self::assertSame([false, '20000.00', '1000000.00', 'رسید را بفرستید', 0], [$method->enabled, $method->min_amount, $method->max_amount, $method->config['instructions'] ?? null, $method->config['auto_approve_after'] ?? null], 'still off, no automatic approval');
        self::assertSame([['6037997700000004', 'علی رضایی', 'ملت', false]], $method->cards()->get()->map(static fn(PaymentCard $card): array => [$card->number, $card->holder, $card->bank, $card->enabled])->all());
        self::assertSame(['created' => 1, 'linked' => 0, 'skipped' => 0], self::tallied($run)['payment_methods']);

        $again = $this->runOf();
        $this->methods()->write($again, new ImportedPaymentMethod('card', 'manual', [], '50000'));
        self::assertSame('20000.00', $method->refresh()->min_amount, 'brought once');
    }

    public function testTheOwnersCardMethodIsLinkedAndNeverChanged(): void
    {
        $own = $this->cardMethod();
        $run = $this->runOf();
        $this->service(CardWriter::class)->write($run, new ImportedCard('6037997700000004', '6037997700000004', 'علی رضایی'));

        $this->methods()->write($run, new ImportedPaymentMethod('card', 'manual', ['instructions' => 'رسید را بفرستید'], '20000', '1000000'));

        self::assertSame([null, null, ''], [$own->refresh()->min_amount, $own->max_amount, $own->config['instructions']]);
        self::assertSame(['created' => 0, 'linked' => 1, 'skipped' => 0], self::tallied($run)['payment_methods']);
    }

    public function testCardSettingsWithoutACardMethodStayBehind(): void
    {
        $run = $this->runOf();

        $this->methods()->write($run, new ImportedPaymentMethod('card', 'manual', [], '20000'));

        $problem = $run->problems()[0];
        self::assertSame(['card', 'no_method'], [$problem['source_key'], $problem['reason']]);
    }

    public function testCardSettingsTheFormRefusesAreNamedAndTheMethodStillTakesItsRules(): void
    {
        $run = $this->runOf();
        $this->service(CardWriter::class)->write($run, new ImportedCard('6037997700000004', '6037997700000004', 'علی رضایی'));
        $method = PaymentMethod::query()->where('driver', 'manual')->sole();
        $method->forceFill(['max_amount' => '10000'])->save();
        $blocked = $this->brought('1001', ['telegram_id' => 1001]);

        $this->methods()->write($run, new ImportedPaymentMethod('card', 'manual', [], '20000'));
        $this->rules()->write($run, new ImportedMethodRule('card:1001', '1001', 'card', false));
        $this->cashback()->write($run, new ImportedCashbackRule('cashback:card', '5', 'card'));

        self::assertSame([null, '10000.00'], [$method->refresh()->min_amount, $method->max_amount], 'a minimum above its maximum refused');
        self::assertSame([['payment_methods', 'card', 'refused']], array_map(static fn(array $problem): array => [$problem['kind'], $problem['source_key'], $problem['reason']], $run->problems()));
        self::assertSame($method->id, $this->service(Links::class)->target($this->import, Links::PAYMENT_METHOD, 'card'), 'linked all the same');
        self::assertSame([$blocked->id], PaymentMethodUser::query()->where('payment_method_id', $method->id)->pluck('user_id')->all());
        self::assertSame(1, CashbackRule::query()->where('payment_method_id', $method->id)->count());
        self::assertSame([1, 1, 1], [self::tallied($run)['payment_methods']['skipped'], self::tallied($run)['method_rules']['created'], self::tallied($run)['cashback']['created']]);
    }

    public function testTheMadeMethodIsRememberedAfreshOnceTheOwnerDeletedIt(): void
    {
        $writer = $this->service(CardWriter::class);
        $writer->write($this->runOf(), new ImportedCard('6037997700000004', '6037997700000004', 'علی رضایی'));
        $first = PaymentMethod::query()->where('driver', 'manual')->sole();
        PaymentCard::query()->where('payment_method_id', $first->id)->delete();
        $first->delete();

        $again = $this->runOf();
        $writer->write($again, new ImportedCard('6104337812340006', '6104337812340006', 'رضا محمدی'));

        $made = PaymentMethod::query()->where('driver', 'manual')->sole();
        self::assertSame($made->id, $this->service(Links::class)->target($this->import, Links::MADE_METHOD, 'manual'));
        self::assertTrue(PaymentMethodWriter::madeHere($this->import, $made));
        self::assertSame(['created' => 1, 'linked' => 0, 'skipped' => 0], self::tallied($again)['cards'], 'a new card, on a method made again');
    }

    public function testAMethodMadeAfterItsLinkUnderTheSameIdIsTheOwners(): void
    {
        $this->service(CardWriter::class)->write($this->runOf(), new ImportedCard('6037997700000004', '6037997700000004', 'علی رضایی'));
        $method = PaymentMethod::query()->where('driver', 'manual')->sole();
        $linked = ImportLink::query()->where('kind', Links::MADE_METHOD)->sole()->created_at;
        self::assertNotNull($linked);

        $method->forceFill(['created_at' => $linked])->save();
        self::assertTrue(PaymentMethodWriter::madeHere($this->import, $method), 'made and linked in the same second');

        // MySQL 5.7 hands the highest id out again after a restart: the owner's method, made later under the same id.
        $method->forceFill(['created_at' => $linked->copy()->addSecond()])->save();
        self::assertFalse(PaymentMethodWriter::madeHere($this->import, $method));
    }

    public function testWithTheCardsOffTheOwnersCardMethodTakesNoRuleOrCashback(): void
    {
        $own = $this->cardMethod('کارت من');
        $user = $this->brought('1001', ['telegram_id' => 1001]);
        $run = $this->runOf(['cards' => false]);

        $this->methods()->write($run, new ImportedPaymentMethod('card', 'manual', [], '20000'));
        $this->rules()->write($run, new ImportedMethodRule('card:1001', '1001', 'card', false));
        $this->cashback()->write($run, new ImportedCashbackRule('cashback:card', '5', 'card', ['purchase']));

        self::assertNull($this->service(Links::class)->target($this->import, Links::PAYMENT_METHOD, 'card'), 'not linked to the owner\'s');
        self::assertSame([0, 0], [PaymentMethodUser::query()->count(), CashbackRule::query()->count()]);
        self::assertSame([], $run->problems(), 'the owner\'s choice, only counted');

        // An earlier import with the cards linked the owner's method; one without them adds nothing to it.
        $this->service(Links::class)->add($this->import, Links::PAYMENT_METHOD, 'card', $own->id);
        $later = $this->runOf(['cards' => false]);
        $this->rules()->write($later, new ImportedMethodRule('card:1001', '1001', 'card', false));
        $this->cashback()->write($later, new ImportedCashbackRule('cashback:card', '5', 'card', ['purchase']));
        self::assertSame(0, PaymentMethodUser::query()->where('user_id', $user->id)->count());
        self::assertSame(0, CashbackRule::query()->count());
        self::assertSame([1, 1], [self::tallied($later)['method_rules']['skipped'], self::tallied($later)['cashback']['skipped']]);
        self::assertTrue($own->refresh()->enabled, 'left as it is');
    }

    public function testCustomersAreBlockedOrAllowedOnTheCardMethodTheImportMade(): void
    {
        $run = $this->runOf();
        $method = $this->importedCardMethod($run);
        $blocked = $this->brought('1001', ['telegram_id' => 1001]);
        $allowed = $this->brought('1002', ['telegram_id' => 1002]);

        $this->rules()->write($run, new ImportedMethodRule('card:1001', '1001', 'card', false));
        $this->rules()->write($run, new ImportedMethodRule('card:1002', '1002', 'card', true));
        $this->rules()->write($run, new ImportedMethodRule('card:1003', '1003', 'card', false));
        $this->rules()->write($run, new ImportedMethodRule('card:1004', '1004', 'card', false, '@reseller_bot'));

        $rows = PaymentMethodUser::query()->where('payment_method_id', $method->id)->orderBy('user_id')->get();
        self::assertSame([[$blocked->id, MethodRule::Block], [$allowed->id, MethodRule::Allow]], $rows->map(static fn(PaymentMethodUser $row): array => [$row->user_id, $row->rule])->all());
        self::assertSame(["در \u{2068}MirzaBot\u{2069} این روش پرداخت به او نشان داده نمی‌شد", 'owner'], [$rows[0]->note, $rows[0]->created_by], 'why, and who started the import');
        self::assertFalse($method->refresh()->enabled);
        self::assertSame([], array_map(static fn(PaymentMethod $offered): string => $offered->driver, array_filter($this->service(PaymentMethods::class)->forOrder(OrderType::Purchase, '50000', $allowed), static fn(PaymentMethod $offered): bool => $offered->driver === 'manual')), 'allowed, but no card of it is on yet: nothing is offered');
        self::assertSame(['created' => 2, 'linked' => 0, 'skipped' => 2], self::tallied($run)['method_rules']);
        self::assertSame([['card:1003', 'no_customer']], array_map(static fn(array $problem): array => [$problem['source_key'], $problem['reason']], $run->problems()), 'a reseller bot\'s customer not chosen only counted');

        $again = $this->runOf();
        $this->rules()->write($again, new ImportedMethodRule('card:1001', '1001', 'card', false));
        self::assertSame(['created' => 0, 'linked' => 1, 'skipped' => 0], self::tallied($again)['method_rules']);
    }

    /** A customer an import brought and the owner deleted since takes their rule with them: counted as removed, no row. */
    public function testTheRuleOfACustomerTheOwnerDeletedIsCountedAsRemoved(): void
    {
        $run = $this->runOf();
        $method = $this->importedCardMethod($run);
        $this->brought('1001', ['telegram_id' => 1001])->delete();

        $this->rules()->write($run, new ImportedMethodRule('card:1001', '1001', 'card', false));

        self::assertSame(0, PaymentMethodUser::query()->where('payment_method_id', $method->id)->count());
        self::assertSame(['created' => 0, 'linked' => 0, 'skipped' => 1], self::tallied($run)['method_rules']);
        self::assertSame([], $run->problems(), 'not «مشتری‌اش منتقل نشده بود»: it came, and was deleted');
        self::assertSame(1, $run->counts()['reasons']['removed'] ?? null);
    }

    public function testNoAllowWhileCardPaymentsGoToSupportsPrivateChat(): void
    {
        $this->botSettings('general', ['support_contact' => '@amo_support']);
        $this->botSettings('payments', ['card_to_support' => true]);
        $run = $this->runOf();
        $method = $this->importedCardMethod($run);
        $allowed = $this->brought('1002', ['telegram_id' => 1002]);

        $this->rules()->write($run, new ImportedMethodRule('card:1002', '1002', 'card', true));

        self::assertSame(0, PaymentMethodUser::query()->where('payment_method_id', $method->id)->count(), 'there, a card method is offered whatever its cards');
        self::assertSame([], array_filter($this->service(PaymentMethods::class)->forOrder(OrderType::Purchase, '50000', $allowed), static fn(PaymentMethod $offered): bool => $offered->driver === 'manual'));
        self::assertSame(['created' => 0, 'linked' => 0, 'skipped' => 1], self::tallied($run)['method_rules']);
        self::assertSame([], $run->problems(), 'only counted');
    }

    public function testWithoutTheCardsTheirRulesAndCashbackAreTheOwnersChoice(): void
    {
        $run = $this->runOf(['cards' => false]);
        $this->brought('1001', ['telegram_id' => 1001]);

        $this->methods()->write($run, new ImportedPaymentMethod('card', 'manual', [], '20000'));
        $this->rules()->write($run, new ImportedMethodRule('card:1001', '1001', 'card', false));
        $this->cashback()->write($run, new ImportedCashbackRule('cashback:card', '5', 'card'));

        self::assertSame([1, 1, 1], [self::tallied($run)['payment_methods']['skipped'], self::tallied($run)['method_rules']['skipped'], self::tallied($run)['cashback']['skipped']]);
        self::assertSame([], $run->problems(), 'counted as not chosen, no row each');
    }

    public function testAnAllowNeverOpensTheOwnersMethodAndARuleTheOwnerSetStays(): void
    {
        $own = $this->cardMethod('کارت من', overrides: ['enabled' => false]);
        $run = $this->runOf();
        $this->service(Links::class)->add($this->import, Links::PAYMENT_METHOD, 'card', $own->id);
        $this->brought('1002', ['telegram_id' => 1002]);
        $kept = $this->brought('1001', ['telegram_id' => 1001]);
        PaymentMethodUser::query()->create(['payment_method_id' => $own->id, 'user_id' => $kept->id, 'rule' => MethodRule::Allow, 'note' => 'مشتری قدیمی']);

        $this->rules()->write($run, new ImportedMethodRule('card:1002', '1002', 'card', true));
        $this->rules()->write($run, new ImportedMethodRule('card:1001', '1001', 'card', false));

        self::assertSame([[$kept->id, MethodRule::Allow, 'مشتری قدیمی']], PaymentMethodUser::query()->where('payment_method_id', $own->id)->get()->map(static fn(PaymentMethodUser $row): array => [$row->user_id, $row->rule, $row->note])->all());
        self::assertSame(['created' => 0, 'linked' => 1, 'skipped' => 1], self::tallied($run)['method_rules']);
        self::assertSame([], $run->problems(), 'the owner\'s method only counted');
    }

    public function testCashbackComesSwitchedOffOnItsMethodAndGroup(): void
    {
        $run = $this->runOf();
        $method = $this->importedCardMethod($run);
        $group = $this->service(CustomerGroups::class)->create(['name' => 'نماینده عادی', 'agent_pricing' => true]);
        $this->service(Links::class)->add($this->import, Links::GROUP, 'نماینده عادی', $group->id);

        $this->cashback()->write($run, new ImportedCashbackRule('cashback:card', '5', 'card', ['purchase', 'renewal', 'extra_traffic', 'extra_time']));
        $this->cashback()->write($run, new ImportedCashbackRule('renewal:n', '10', null, ['renewal'], 'نماینده عادی'));
        $this->cashback()->write($run, new ImportedCashbackRule('renewal:n2', '3', null, ['renewal'], 'نماینده پیشرفته'));
        $this->cashback()->write($run, new ImportedCashbackRule('cashback:zarinpal', '2', 'zarinpal'));
        $this->cashback()->write($run, new ImportedCashbackRule('renewal', '2.5', null, ['renewal']));

        self::assertSame([
            [5, ['purchase', 'renewal', 'extra_traffic', 'extra_time'], null, $method->id, false],
            [10, ['renewal'], $group->id, null, false],
        ], CashbackRule::query()->orderBy('id')->get()->map(static fn(CashbackRule $rule): array => [$rule->percent, $rule->types(), $rule->customer_group_id, $rule->payment_method_id, $rule->enabled])->all());
        self::assertFalse($this->service(CashbackSettings::class)->enabled(), 'the shop\'s cashback left as it was');
        self::assertSame(['created' => 2, 'linked' => 0, 'skipped' => 3], self::tallied($run)['cashback']);
        self::assertSame([['renewal', 'refused']], array_map(static fn(array $problem): array => [$problem['source_key'], $problem['reason']], $run->problems()), 'a group never brought, and a method that is not in the shop (its own row says why), only counted');

        $again = $this->runOf();
        $this->cashback()->write($again, new ImportedCashbackRule('cashback:card', '5', 'card', ['purchase', 'renewal', 'extra_traffic', 'extra_time']));
        self::assertSame(2, CashbackRule::query()->count());
        self::assertSame(['created' => 0, 'linked' => 1, 'skipped' => 0], self::tallied($again)['cashback']);
    }

    public function testACashbackRuleTheShopHasAlreadyIsLinked(): void
    {
        $own = CashbackRule::query()->create(['percent' => 10, 'order_types' => ['renewal'], 'enabled' => true, 'sort' => 1]);
        $run = $this->runOf();

        $this->cashback()->write($run, new ImportedCashbackRule('renewal', '10', null, ['renewal']));

        self::assertSame([$own->id], CashbackRule::query()->pluck('id')->all());
        self::assertSame(['created' => 0, 'linked' => 1, 'skipped' => 0], self::tallied($run)['cashback']);
    }

    /**
     * One step's writing of the import, as Importer gives it its writers.
     *
     * @param array<string, bool> $choices What the owner chose otherwise than the import's own
     */
    private function runOf(array $choices = []): Run
    {
        return new Run($this->import, Choices::of($choices + ($this->import->choices ?? [])), 'MirzaBot', $this->service(Links::class), $this->service(Encrypter::class));
    }

    /** The card method the cards stage made of a card, and the card settings linked to it, as the payment methods stage leaves them. */
    private function importedCardMethod(Run $run): PaymentMethod
    {
        $this->service(CardWriter::class)->write($run, new ImportedCard('6037997700000004', '6037997700000004', 'علی رضایی'));
        $this->methods()->write($run, new ImportedPaymentMethod('card', 'manual'));

        return PaymentMethod::query()->where('driver', 'manual')->sole();
    }

    /**
     * A customer the import brought under the other bot's key.
     *
     * @param array<string, mixed> $attributes
     */
    private function brought(string $key, array $attributes): User
    {
        $user = $this->customer($attributes);
        $this->service(Links::class)->add($this->import, Links::CUSTOMER, $key, $user->id);

        return $user;
    }

    /** @return array<string, mixed> The method's settings as its driver reads them, secrets in the clear */
    private function settings(PaymentMethod $method): array
    {
        $driver = $this->service(GatewayRegistry::class)->find($method->driver);
        self::assertNotNull($driver);

        return $this->service(MethodSettings::class)->read($driver, $method->config);
    }

    /** @return array<string, array{created: int, linked: int, skipped: int}> */
    private static function tallied(Run $run): array
    {
        return Run::tally($run->counts()) ?? [];
    }

    private function methods(): PaymentMethodWriter
    {
        return $this->service(PaymentMethodWriter::class);
    }

    private function rules(): MethodRuleWriter
    {
        return $this->service(MethodRuleWriter::class);
    }

    private function cashback(): CashbackWriter
    {
        return $this->service(CashbackWriter::class);
    }
}
