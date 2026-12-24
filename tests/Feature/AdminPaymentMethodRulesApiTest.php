<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Exceptions\DomainRuleException;
use App\Core\Exceptions\ValidationException;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Auth\Principal;
use App\Modules\Auth\PrincipalKind;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Exceptions\NoRulesException;
use App\Modules\Payments\Exceptions\OwnersRuleException;
use App\Modules\Payments\Exceptions\OwnRuleException;
use App\Modules\Payments\Exceptions\RuleChangedException;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Payments\Services\PaymentMethodRules;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Settings\Services\Settings;
use App\Modules\Store\Http\StaffMiddleware;
use App\Modules\Telegram\Admin\OwnerLinks;
use App\Modules\Users\Models\User;
use App\Support\Validation;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;

/**
 * The payment methods' allow lists and block lists in the panels: a method's two lists (put on one, moved, taken off,
 * searched, the latest change first), a customer's rule on every method from their page with why each is or is not
 * offered to them now — an account of unknown age old enough; the website's admins too, with the `payments` grant —, the
 * account age a method asks; never the wallet's (no lists), never one's own account, never another shop's method or
 * customer.
 */
final class AdminPaymentMethodRulesApiTest extends HttpTestCase
{
    private PaymentMethod $card;
    private User $ali;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-14 10:00:00');
        $this->loginAsAdmin();
        $this->card = $this->cardMethod();
        $this->ali = $this->customer(['username' => 'ali_r', 'first_name' => 'Ali']);
    }

    public function testACustomerIsPutOnAListMovedToTheOtherAndTakenOff(): void
    {
        $response = $this->postJson($this->users(), ['user_id' => $this->ali->id, 'rule' => 'block', 'note' => 'رسید جعلی']);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([
            'user' => ['id' => $this->ali->id, 'name' => 'Ali', 'username' => 'ali_r', 'telegram_id' => self::TELEGRAM_ID, 'email' => null],
            'rule' => 'block',
            'note' => 'رسید جعلی',
            'created_by' => self::ADMIN_USERNAME,
            'created_at' => '2026-11-14T10:00:00+00:00',
            'updated_at' => '2026-11-14T10:00:00+00:00',
        ], $this->decode($response)['user']);

        // Put there again on the other list: moved, the note replaced — one row.
        $moved = $this->decode($this->postJson($this->users(), ['user_id' => $this->ali->id, 'rule' => 'allow']))['user'];
        self::assertSame(['allow', null], [$moved['rule'], $moved['note']]);
        self::assertSame(1, PaymentMethodUser::query()->count());

        $sara = $this->customer(['telegram_id' => 5252, 'first_name' => 'Sara']);
        $this->postJson($this->users(), ['user_id' => $sara->id, 'rule' => 'block']);
        self::assertSame([$sara->id, $this->ali->id], $this->listedIds(''), 'newest first');
        self::assertSame([$this->ali->id], $this->listedIds('?rule=allow'));
        self::assertSame([$sara->id], $this->listedIds('?search=Sara'));
        self::assertSame([$this->ali->id], $this->listedIds('?search=%23' . $this->ali->id), '#12: customer 12');

        $changed = $this->putJson($this->users("/{$sara->id}"), ['rule' => 'allow', 'note' => 'مشتری قدیمی']);
        self::assertSame(['allow', 'مشتری قدیمی'], [$this->decode($changed)['user']['rule'], $this->decode($changed)['user']['note']]);

        self::assertSame(204, $this->deleteJson($this->users("/{$sara->id}"))->getStatusCode());
        self::assertSame(404, $this->deleteJson($this->users("/{$sara->id}"))->getStatusCode(), 'on neither list now');
        self::assertSame(404, $this->putJson($this->users("/{$sara->id}"), ['rule' => 'block'])->getStatusCode(), 'POST puts one there');
        self::assertSame([$this->ali->id], $this->listedIds(''));
    }

    /** A change brings a customer to the top: moved to the other list, their note changed — `updated_at` says when. */
    public function testTheListsShowTheLatestChangeFirst(): void
    {
        $sara = $this->customer(['telegram_id' => 5252, 'first_name' => 'Sara']);
        $this->postJson($this->users(), ['user_id' => $this->ali->id, 'rule' => 'block']);
        Carbon::setTestNow(now()->addMinute());
        $this->postJson($this->users(), ['user_id' => $sara->id, 'rule' => 'block']);
        self::assertSame([$sara->id, $this->ali->id], $this->listedIds(''));

        Carbon::setTestNow(now()->addMinute());
        $moved = $this->decode($this->putJson($this->users("/{$this->ali->id}"), ['rule' => 'allow', 'note' => 'مشتری قدیمی']))['user'];

        self::assertSame(['2026-11-14T10:00:00+00:00', '2026-11-14T10:02:00+00:00'], [$moved['created_at'], $moved['updated_at']]);
        self::assertSame([$this->ali->id, $sara->id], $this->listedIds(''), 'the latest change first');
        self::assertSame([$this->ali->id], $this->listedIds('?rule=allow'));
    }

    public function testWhatIsSentIsCheckedEveryRefusalAtOnce(): void
    {
        $this->assertRefusedUnder('user_id', 'این کاربر در این فروشگاه نیست.', $this->postJson($this->users(), ['user_id' => 999, 'rule' => 'block']));

        $response = $this->unchecked()->postJson($this->users(), ['user_id' => $this->ali->id, 'rule' => 'maybe', 'note' => str_repeat('ن', 256)]);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['rule', 'note'], array_keys($this->decode($response)['errors']));
        self::assertSame([Validation::tooLong('توضیح', 255)], $this->decode($response)['errors']['note']);
        self::assertSame(0, PaymentMethodUser::query()->count());
    }

    public function testTheWalletTakesNoLists(): void
    {
        $wallet = $this->walletMethod();

        $response = $this->get("/api/admin/payment-methods/{$wallet->id}/users");
        self::assertSame([404, (new NoRulesException($wallet))->getMessage()], [$response->getStatusCode(), $this->decode($response)['message'] ?? null], 'said in words');
        self::assertSame(404, $this->postJson("/api/admin/payment-methods/{$wallet->id}/users", ['user_id' => $this->ali->id, 'rule' => 'block'])->getStatusCode());
        self::assertSame(404, $this->putJson("/api/admin/users/{$this->ali->id}/payment-methods/{$wallet->id}", ['rule' => 'block'])->getStatusCode());
        self::assertNotContains($wallet->id, array_column($this->decode($this->get("/api/admin/users/{$this->ali->id}/payment-methods"))['methods'], 'id'));
        self::assertSame(0, PaymentMethodUser::query()->count());
    }

    public function testACustomersPageSaysWhyEachMethodIsOrIsNotOfferedToThem(): void
    {
        $this->ali->forceFill(['created_at' => now()->subDays(10)])->save();
        $off = $this->cardMethod('کارت خاموش', overrides: ['enabled' => false]);
        $aged = $this->cardMethod('کارت قدیمی‌ها', overrides: ['min_account_days' => 30]);
        $blocked = $this->cardMethod('کارت مسدود');
        $allowed = $this->cardMethod('کارت ویژه', overrides: ['enabled' => false, 'min_account_days' => 90]);

        $this->putJson($this->own($blocked), ['rule' => 'block', 'note' => 'رسید جعلی']);
        $answer = $this->decode($this->putJson($this->own($allowed), ['rule' => 'allow']));

        self::assertSame(10, $answer['account_days']);
        $states = array_column($answer['methods'], 'state', 'id');
        self::assertSame([$this->card->id => 'on', $off->id => 'off', $aged->id => 'young', $blocked->id => 'blocked', $allowed->id => 'allowed'], $states, 'in checkout order, the wallet left out');
        $row = array_column($answer['methods'], null, 'id')[$blocked->id];
        self::assertSame(['block', 'رسید جعلی', '2026-11-14T10:00:00+00:00', 'manual', true], [$row['rule'], $row['note'], $row['ruled_at'], $row['kind'], $row['enabled']]);

        // Null takes them off both lists: its own rules again.
        $again = $this->decode($this->putJson($this->own($blocked), ['rule' => null]));
        self::assertSame('on', array_column($again['methods'], 'state', 'id')[$blocked->id]);
        self::assertSame($again, $this->decode($this->get("/api/admin/users/{$this->ali->id}/payment-methods")));
        $this->assertRefusedUnder('rule', 'لیست را انتخاب کنید: «allow» (لیست سفید) یا «block» (لیست سیاه).', $this->unchecked()->putJson($this->own($blocked), []));
    }

    /** An account whose age is unknown is old enough for any age a method asks (as the checkout judges it), and no age is given. */
    public function testAnAccountOfUnknownAgeIsOldEnoughAndNoAgeIsGiven(): void
    {
        User::query()->whereKey($this->ali->id)->update(['created_at' => null]);
        $aged = $this->cardMethod('کارت قدیمی‌ها', overrides: ['min_account_days' => 30]);

        $answer = $this->decode($this->get("/api/admin/users/{$this->ali->id}/payment-methods"));

        self::assertNull($answer['account_days']);
        self::assertSame('on', array_column($answer['methods'], 'state', 'id')[$aged->id]);
    }

    /** In an agent's shop the lists are its own: a main-shop method is no row there (404), a main-shop customer none of its customers (422). */
    public function testAnAgentsShopKeepsListsOfItsOwnMethodsAndCustomersOnly(): void
    {
        $rules = $this->service(PaymentMethodRules::class);
        $mainMethod = $this->card->id;
        $mainCustomer = $this->ali->id;

        $outcome = CurrentBot::run($this->agentBot(), function () use ($rules, $mainMethod, $mainCustomer): array {
            $seen = [];
            try {
                $rules->method($mainMethod);
                $seen[] = 'method found';
            } catch (ModelNotFoundException) {
                $seen[] = 'method 404';
            }
            try {
                $rules->add($this->cardMethod('کارت نماینده'), $this->panelActor('agent', PrincipalKind::Agent), ['user_id' => $mainCustomer, 'rule' => 'block']);
                $seen[] = 'main customer added';
            } catch (ValidationException $e) {
                $seen[] = 'customer 422 ' . implode(',', array_keys($e->errors()));
            }

            return $seen;
        });

        self::assertSame(['method 404', 'customer 422 user_id'], $outcome);
        self::assertSame(0, PaymentMethodUser::query()->withoutGlobalScope(CurrentBot::SCOPE)->count());
    }

    public function testAWebsitesAdminWithThePaymentsGrantKeepsACustomersRulesButNeverTheirOwn(): void
    {
        $website = $this->website();
        $sara = $this->customer(['telegram_id' => 7001, 'username' => 'sara']);
        $this->loginAsStaff($website, $sara);
        $path = $this->storeApi($website, "/admin/users/{$this->ali->id}/payment-methods");

        self::assertSame([403, StaffMiddleware::NOT_GRANTED], [$this->get($path)->getStatusCode(), $this->decode($this->get($path))['message'] ?? null]);

        $website->forceFill(['staff_grants' => ['payments']])->save();
        self::assertSame(200, $this->get($path)->getStatusCode());
        $response = $this->putJson("{$path}/{$this->card->id}", ['rule' => 'block', 'note' => 'رسید جعلی']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(MethodRule::Block, PaymentMethodUser::query()->sole()->rule);
        self::assertSame('@sara', PaymentMethodUser::query()->sole()->created_by, 'who did it kept');

        $own = $this->putJson($this->storeApi($website, "/admin/users/{$sara->id}/payment-methods/{$this->card->id}"), ['rule' => 'allow']);
        self::assertSame([403, OwnRuleException::MESSAGE], [$own->getStatusCode(), $this->decode($own)['message'] ?? null]);
        self::assertSame(1, PaymentMethodUser::query()->count());
    }

    public function testAMethodAsksAnAccountAgeOfNoneToTenYears(): void
    {
        $path = "/api/admin/payment-methods/{$this->card->id}";
        $form = ['label' => 'کارت به کارت', 'cards' => [['number' => '6037997700001119', 'holder' => 'AmoBot']]];

        self::assertSame(30, $this->decode($this->putJson($path, $form + ['min_account_days' => '۳۰']))['method']['min_account_days']);
        self::assertSame(30, $this->decode($this->putJson($path, $form))['method']['min_account_days'], 'left out: kept');
        self::assertNull($this->decode($this->putJson($path, $form + ['min_account_days' => 0]))['method']['min_account_days'], '0: no age rule');
        $this->putJson($path, $form + ['min_account_days' => 7]);
        self::assertNull($this->decode($this->putJson($path, $form + ['min_account_days' => '']))['method']['min_account_days'], 'blank: none');

        $refused = sprintf('حداقل عمر حساب باید عددی از ۰ تا %s روز باشد؛ خالی یا ۰ یعنی بدون شرط.', '۳٬۶۵۰');
        $this->assertRefusedUnder('min_account_days', $refused, $this->putJson($path, $form + ['min_account_days' => PaymentMethods::ACCOUNT_DAYS_MAX + 1]));
        $this->assertRefusedUnder('min_account_days', $refused, $this->putJson($path, $form + ['min_account_days' => '-1']));

        $wallet = "/api/admin/payment-methods/{$this->walletMethod()->id}";
        $this->assertRefusedUnder('min_account_days', 'کیف پول شرط عمر حساب ندارد؛ این شرط فقط برای روش‌های دیگر است.', $this->unchecked()->putJson($wallet, ['label' => 'کیف پول', 'min_account_days' => 10]));
        self::assertSame(200, $this->unchecked()->putJson($wallet, ['label' => 'کیف پول', 'min_account_days' => null])->getStatusCode(), 'none is no age: taken, though the wallet\'s form names no such field');
        self::assertNull($this->walletMethod()->min_account_days);
    }

    /**
     * A removal or a reset drawn for one list changes nothing once another admin moved the customer to the other one — a
     * block is never lifted unseen (the bot's «🗑 برداشتن از لیست», the panel's strip, the customer's page).
     */
    public function testAChangeDrawnForOneListChangesNothingOnceTheCustomerIsOnTheOther(): void
    {
        $this->postJson($this->users(), ['user_id' => $this->ali->id, 'rule' => 'allow', 'note' => 'مشتری قدیمی']);
        // Meanwhile another admin blocks them from their page, after a fake receipt.
        $this->putJson($this->own($this->card), ['rule' => 'block', 'note' => 'رسید جعلی']);
        $nowBlocked = sprintf(RuleChangedException::ON_A_LIST, '«لیست سیاه»');

        $this->assertRefusedUnder('rule', $nowBlocked, $this->deleteJson($this->users("/{$this->ali->id}?rule=allow")));
        $this->assertRefusedUnder('rule', 'لیست را انتخاب کنید: «allow» (لیست سفید) یا «block» (لیست سیاه).', $this->unchecked()->deleteJson($this->users("/{$this->ali->id}?rule=maybe")));
        // The customer's page drawn while they were allowed: «پیش‌فرض» and «مجاز» change nothing either.
        $this->assertRefusedUnder('expected_rule', $nowBlocked, $this->putJson($this->own($this->card), ['rule' => null, 'expected_rule' => 'allow']));
        $this->assertRefusedUnder('expected_rule', $nowBlocked, $this->putJson($this->own($this->card), ['rule' => 'allow', 'expected_rule' => 'allow']));
        $this->assertRefusedUnder('expected_rule', $nowBlocked, $this->putJson($this->users("/{$this->ali->id}"), ['rule' => 'allow', 'expected_rule' => 'allow']));
        $row = PaymentMethodUser::query()->sole();
        self::assertSame([MethodRule::Block, 'رسید جعلی'], [$row->rule, $row->note]);

        // Drawn for the block list: taken off.
        self::assertSame(204, $this->deleteJson($this->users("/{$this->ali->id}?rule=block"))->getStatusCode());
        self::assertSame(0, PaymentMethodUser::query()->count());
        $this->assertRefusedUnder('expected_rule', RuleChangedException::ON_NONE, $this->putJson($this->own($this->card), ['rule' => null, 'expected_rule' => 'block']));
        self::assertSame(200, $this->putJson($this->own($this->card), ['rule' => 'allow', 'expected_rule' => null])->getStatusCode(), 'the page showed none: put on');
        self::assertSame(200, $this->putJson($this->own($this->card), ['rule' => null])->getStatusCode(), 'nothing said: whichever list');
    }

    /**
     * Two admins at one instant, each with the page as it was: the second's change, judged by what it read before the
     * first's was written, is refused as one drawn earlier is — moving a customer, putting a new one on, and one taken
     * off meanwhile alike.
     */
    public function testAChangeWrittenAsAnotherAdminsLandsIsRefusedNotWrittenOverIt(): void
    {
        $keys = ['payment_method_id' => $this->card->id, 'user_id' => $this->ali->id];
        $rows = fn(): Builder => $this->db()->table('payment_method_users')->where($keys);
        $this->putJson($this->own($this->card), ['rule' => 'allow', 'note' => 'مشتری قدیمی']);

        // «allow» again with a new note, as another admin blocks them.
        $this->asWritten('update', static fn(): int => $rows()->update(['rule' => 'block', 'note' => 'رسید جعلی']));
        $this->assertRefusedUnder('expected_rule', sprintf(RuleChangedException::ON_A_LIST, '«لیست سیاه»'), $this->putJson($this->own($this->card), ['rule' => 'allow', 'note' => 'تایید شد', 'expected_rule' => 'allow']));
        self::assertSame([MethodRule::Block, 'رسید جعلی'], [PaymentMethodUser::query()->sole()->rule, PaymentMethodUser::query()->sole()->note], 'the first one\'s word stands');

        // Moved to the other list, as another admin takes them off.
        $this->asWritten('update', static fn(): int => $rows()->delete());
        $this->assertRefusedUnder('expected_rule', RuleChangedException::ON_NONE, $this->putJson($this->own($this->card), ['rule' => 'allow', 'expected_rule' => 'block']));
        self::assertSame(0, PaymentMethodUser::query()->count());

        // Put on a list the page showed none of, as another admin puts them on the other.
        $this->asWritten('insert into', static fn(): bool => $rows()->insert($keys + ['bot_id' => PaymentMethod::query()->findOrFail($keys['payment_method_id'])->bot_id, 'rule' => 'block', 'note' => 'رسید جعلی']));
        $this->assertRefusedUnder('expected_rule', sprintf(RuleChangedException::ON_A_LIST, '«لیست سیاه»'), $this->putJson($this->own($this->card), ['rule' => 'allow', 'expected_rule' => null]));
        self::assertSame(MethodRule::Block, PaymentMethodUser::query()->sole()->rule);

        // Nothing said of what the page showed: the last word is the one that stays.
        self::assertSame(200, $this->putJson($this->own($this->card), ['rule' => 'allow'])->getStatusCode());
        self::assertSame(MethodRule::Allow, PaymentMethodUser::query()->sole()->rule);
    }

    /** `$meanwhile` runs once, as the next `$verb` («update», «insert into») of a rule is about to: another request at that moment. */
    private function asWritten(string $verb, \Closure $meanwhile): void
    {
        $sql = $verb . ' ' . $this->db()->getQueryGrammar()->wrapTable('payment_method_users');
        $done = false;
        $this->db()->beforeExecuting(static function (string $query) use ($sql, $meanwhile, &$done): void {
            if (!$done && str_starts_with($query, $sql)) {
                $done = true;
                $meanwhile();
            }
        });
    }

    /** Put on the list they are on with no note typed (the panel's picker, the bot's «🚫 بدون توضیح»): their note and who set it stay. */
    public function testPuttingACustomerOnTheListTheyAreOnKeepsTheirNoteUnlessAnotherIsSent(): void
    {
        $this->postJson($this->users(), ['user_id' => $this->ali->id, 'rule' => 'block', 'note' => 'رسید جعلی ۳ آذر']);
        Carbon::setTestNow(now()->addMinutes(5));

        $again = $this->decode($this->postJson($this->users(), ['user_id' => $this->ali->id, 'rule' => 'block']))['user'];
        self::assertSame(['block', 'رسید جعلی ۳ آذر', self::ADMIN_USERNAME, '2026-11-14T10:00:00+00:00'], [$again['rule'], $again['note'], $again['created_by'], $again['updated_at']], 'nothing changed: not brought to the top either');
        $this->service(PaymentMethodRules::class)->setForCustomer($this->ali, $this->card, $this->groupAdminActor(), ['rule' => 'block']);
        $row = PaymentMethodUser::query()->sole();
        self::assertSame(['رسید جعلی ۳ آذر', self::ADMIN_USERNAME], [$row->note, $row->created_by], 'the report group\'s admin pressed «🚫 بدون توضیح»');

        $replaced = $this->decode($this->postJson($this->users(), ['user_id' => $this->ali->id, 'rule' => 'block', 'note' => 'رسید جعلی دوم']))['user'];
        self::assertSame(['رسید جعلی دوم', '2026-11-14T10:05:00+00:00'], [$replaced['note'], $replaced['updated_at']]);
        $cleared = $this->decode($this->putJson($this->users("/{$this->ali->id}"), ['rule' => 'block', 'note' => '']))['user'];
        self::assertNull($cleared['note'], 'a blank note sent clears it');
        $moved = $this->decode($this->postJson($this->users(), ['user_id' => $this->ali->id, 'rule' => 'allow']))['user'];
        self::assertSame(['allow', null], [$moved['rule'], $moved['note']], 'moved to the other list: a note of its own');
    }

    /**
     * Whose accounts may be ruled is UserActions' rule for changing an account: a website's admin never an admin's or an
     * agent's (the panels'), a report group's admin never an agent's, and an account linked as the owner the owner alone.
     */
    public function testWhoseAccountsAnActorMayRule(): void
    {
        $website = $this->website(['staff_grants' => ['payments']]);
        $sara = $this->customer(['telegram_id' => 7001, 'username' => 'sara']);
        $other = $this->admin(['telegram_id' => 7002, 'username' => 'boss2']);
        $agent = $this->agent(overrides: ['telegram_id' => 7003]);
        $this->loginAsStaff($website, $sara);

        $onAdmin = $this->putJson($this->storeApi($website, "/admin/users/{$other->id}/payment-methods/{$this->card->id}"), ['rule' => 'allow', 'note' => 'همکار']);
        self::assertSame([403, ActorRefusedException::ADMIN_ACCOUNT], [$onAdmin->getStatusCode(), $this->decode($onAdmin)['message'] ?? null]);
        $onAgent = $this->putJson($this->storeApi($website, "/admin/users/{$agent->id}/payment-methods/{$this->card->id}"), ['rule' => null]);
        self::assertSame([403, ActorRefusedException::AGENT_ACCOUNT], [$onAgent->getStatusCode(), $this->decode($onAgent)['message'] ?? null]);
        self::assertSame(200, $this->putJson($this->storeApi($website, "/admin/users/{$this->ali->id}/payment-methods/{$this->card->id}"), ['rule' => 'block'])->getStatusCode(), 'a customer\'s: theirs to rule');

        $rules = $this->service(PaymentMethodRules::class);
        $refused = self::outcome(...);
        self::assertSame(ActorRefusedException::AGENT_ACCOUNT, $refused(fn() => $rules->setForCustomer($agent, $this->card, $this->groupAdminActor(), ['rule' => 'block'])));
        self::assertSame('changed', $refused(fn() => $rules->setForCustomer($other, $this->card, $this->groupAdminActor(), ['rule' => 'block'])), 'another admin\'s, from the report group');

        $this->service(Settings::class)->set(OwnerLinks::IDS, [7005], Bot::MAIN);
        $amir = $this->customer(['telegram_id' => 7005, 'username' => 'amir']);
        $seat = (new Principal(PrincipalKind::Owner, '@boss2', CurrentBot::get(), customer: $other))->actor();
        self::assertSame(OwnersRuleException::MESSAGE, $refused(fn() => $rules->setForCustomer($amir, $this->card, $this->groupAdminActor(), ['rule' => 'block'])));
        self::assertSame(OwnersRuleException::MESSAGE, $refused(fn() => $rules->setForCustomer($amir, $this->card, $seat, ['rule' => 'block'])), 'a bot admin holding the owner\'s seat');
        self::assertSame('changed', $refused(fn() => $rules->setForCustomer($amir, $this->card, $this->panelActor(), ['rule' => 'block'])), 'the owner themselves');
        self::assertSame(OwnersRuleException::MESSAGE, $refused(fn() => $rules->remove($this->card, $amir, $seat)));
        self::assertSame(OwnersRuleException::MESSAGE, $refused(fn() => $rules->setForCustomer($amir, $this->card, $seat, ['rule' => null])));
        self::assertSame(MethodRule::Block, PaymentMethodUser::query()->where('user_id', $amir->id)->sole()->rule);
    }

    /** The agent's own account in their bot — the seat their bot's management gives them — is their panel's to rule, as UserActions has it. */
    public function testAnAgentsOwnAccountInTheirBotIsRuledFromTheirPanelAlone(): void
    {
        $bot = $this->agentBot();
        CurrentBot::run($bot, function (): void {
            $agents = $this->customer(['telegram_id' => self::AGENT_TELEGRAM_ID]);
            $card = $this->cardMethod('کارت نماینده');
            $staff = (new Principal(PrincipalKind::Staff, '@staff', CurrentBot::get(), customer: $this->admin(['telegram_id' => 9393, 'username' => 'staff'])))->actor();
            $rules = $this->service(PaymentMethodRules::class);
            $refused = self::outcome(...);

            self::assertSame(ActorRefusedException::AGENT_ACCOUNT, $refused(fn() => $rules->setForCustomer($agents, $card, $this->groupAdminActor(), ['rule' => 'block'])), 'from the report group');
            self::assertSame(ActorRefusedException::AGENT_ACCOUNT, $refused(fn() => $rules->setForCustomer($agents, $card, $staff, ['rule' => 'block'])), 'from the website');
            self::assertSame(0, PaymentMethodUser::query()->count());
            self::assertSame('changed', $refused(fn() => $rules->setForCustomer($agents, $card, $this->panelActor('@agent', PrincipalKind::Agent), ['rule' => 'block'])), 'the agent\'s panel');
            self::assertSame(ActorRefusedException::AGENT_ACCOUNT, $refused(fn() => $rules->remove($card, $agents, $this->groupAdminActor())));
        });
    }

    /** A method the customer cannot pay with whatever the lists — its driver gone, or Telegram's payer for a customer without Telegram — is no way for them. */
    public function testAMethodTheCustomerCannotPayWithAtAllIsShownAsNotOffered(): void
    {
        $gone = $this->cardMethod('درگاه حذف‌شده', overrides: ['driver' => 'removed_gateway']);
        $rialit = $this->rialitMethod();
        $this->putJson($this->own($gone), ['rule' => 'allow']);
        $this->putJson($this->own($rialit), ['rule' => 'allow']);

        $states = array_column($this->decode($this->get("/api/admin/users/{$this->ali->id}/payment-methods"))['methods'], 'state', 'id');
        self::assertSame(['off', 'allowed'], [$states[$gone->id], $states[$rialit->id]], 'a Telegram account: Rialit takes them');

        User::query()->whereKey($this->ali->id)->update(['telegram_id' => null, 'email' => 'ali@example.com']);
        $states = array_column($this->decode($this->get("/api/admin/users/{$this->ali->id}/payment-methods"))['methods'], 'state', 'id');
        self::assertSame('off', $states[$rialit->id]);
    }

    /** What came of a change asked of the service: «changed», or the words it was refused with. */
    private static function outcome(\Closure $change): string
    {
        try {
            $change();

            return 'changed';
        } catch (DomainRuleException $e) {
            return $e->getMessage();
        }
    }

    private function users(string $more = ''): string
    {
        return "/api/admin/payment-methods/{$this->card->id}/users{$more}";
    }

    private function own(PaymentMethod $method): string
    {
        return "/api/admin/users/{$this->ali->id}/payment-methods/{$method->id}";
    }

    /** @return list<int> The customers on the card's lists, as the list answers them. */
    private function listedIds(string $query): array
    {
        return array_map(static fn(array $row): int => $row['user']['id'], $this->decode($this->get($this->users($query)))['users']);
    }
}
