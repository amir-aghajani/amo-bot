<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Core\Database\Sorting;
use App\Modules\Bots\CurrentBot;
use App\Modules\Payments\Deposits\Services\DepositSettings;
use App\Modules\Payments\Models\PaymentCard;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Update\Update;
use App\Modules\Users\Enums\UserRole;
use Illuminate\Database\Events\QueryExecuted;
use Tests\BotTestCase;
use Tests\Support\FakeZarinpal;

/**
 * «💳 روش‌های پرداخت» in the bot (Telegram\Admin\Sections\Owner\Payments): the list in checkout order, a method switched,
 * moved and deleted (one with payments refused in the panel's words), a card method added by its driver's described form
 * with its first card, an online gateway whose secret is kept on an edit, a method's cards, and «تایید خودکار واریز» with
 * its key — every write through the panel's own routes; the owner's and an agent's in their own bot, the shop's admins'
 * as theirs.
 */
final class OwnerPaymentsTest extends BotTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
    }

    public function testAMethodIsSwitchedMovedAndDeletedAndOneWithPaymentsIsKept(): void
    {
        $wallet = $this->walletMethod();
        $card = $this->cardMethod();
        $this->cardPayment($this->topUpOrder($this->customer(), '50000'), $card);
        $spare = $this->cardMethod('کارت دوم');

        $this->send($this->tap(Nav::to('hs'), chat: self::OWNER));
        self::assertContains(Nav::to('pm'), $this->callbacks(0), 'in the shop menu');
        $this->send($this->tap(Nav::to('pm'), chat: self::OWNER));
        self::assertContains('🟢 کارت به کارت (ملت) · ۱ کارت', $this->buttonLabels(0), 'the list\'s buttons are its rows: chip, name, how it settles');
        self::assertContains(Nav::to('pmv', 'show', $card->id), $this->callbacks(0));

        $this->send($this->tap(Nav::to('pmv', 'on', $card->id, 0), chat: self::OWNER));
        self::assertFalse($card->refresh()->enabled, 'switched off through PATCH');
        self::assertSame('⏸ خاموش شد', $this->popup());
        self::assertStringContainsString('وضعیت: <b>⏸ خاموش</b>', $this->said()[0]);
        self::assertStringContainsString('مدیریت › فروشگاه › روش‌های پرداخت', $this->said()[0]);

        // 🔼 carries the place it was drawn at: the same button again (a double tap, the old window) moves nothing.
        $this->send($this->tap(Nav::to('pmv', 'show', $spare->id), chat: self::OWNER));
        $up = array_values(array_filter($this->offered(), static fn(string $data): bool => str_starts_with($data, Nav::to('pmv', 'up', $spare->id) . ':')))[0] ?? self::fail('no 🔼 with its place');
        $this->send($this->tap($up, chat: self::OWNER));
        self::assertSame([$wallet->id, $spare->id, $card->id], PaymentMethod::query()->where('driver', '!=', 'outside')->orderBy('sort')->pluck('id')->all());
        $this->send($this->tap($up, chat: self::OWNER));
        self::assertSame([$wallet->id, $spare->id, $card->id], PaymentMethod::query()->where('driver', '!=', 'outside')->orderBy('sort')->pluck('id')->all(), 'moved once');

        $this->send($this->tap(Nav::to('pmv', 'del', $card->id), chat: self::OWNER));
        self::assertStringContainsString('برای حفظ تاریخچه حذف نمی‌شود', (string) $this->popup());

        $this->send($this->tap(Nav::to('pmv', 'show', $wallet->id), chat: self::OWNER));
        self::assertNotContains(Nav::to('pmv', 'del', $wallet->id), $this->callbacks(0), 'the wallet is never deleted');

        $this->send($this->tap(Nav::to('pmv', 'del', $spare->id), chat: self::OWNER));
        self::assertContains(Nav::to('pmv', 'gone', $spare->id), $this->callbacks(0), 'asked first');
        $this->send($this->tap(Nav::to('pmv', 'gone', $spare->id), chat: self::OWNER));
        self::assertNull(PaymentMethod::query()->find($spare->id));
    }

    public function testTheListSaysWhyAMethodIsOfferedToNobodyAndTheDriversSayWhatTheyAreInALine(): void
    {
        $card = $this->cardMethod();
        PaymentCard::query()->where('payment_method_id', $card->id)->update(['enabled' => false]);

        $this->send($this->tap(Nav::to('pm'), chat: self::OWNER));
        self::assertContains('⚠️ کارت به کارت (ملت) · ۱ کارت', $this->buttonLabels(0), 'on, yet offered to nobody: its chip says so');
        self::assertStringContainsString('⚠️ کارت به کارت (ملت): همه کارت‌ها غیرفعال‌اند', $this->said()[0], 'and why, over the list');
        self::assertContains('⚡️ تایید خودکار واریز · ⏸ خاموش', $this->buttonLabels(0), 'the approval\'s state on its button');
        self::assertContains(Nav::to('pm'), $this->callbacks(0), '«🔄 تازه‌سازی»');

        $this->send($this->tap(Nav::to('pma'), chat: self::OWNER));
        self::assertStringContainsString('<b>زرین‌پال</b>: پرداخت آنلاین با هر کارت بانکی در درگاه زرین‌پال', $this->said()[0], 'each driver in one line: what it is, not how to set it up');
        self::assertStringNotContainsString('مرچنت کد', $this->said()[0]);

        $first = PaymentCard::query()->where('payment_method_id', $card->id)->value('id');
        $this->send($this->tap(Nav::to('pmc', 'show', $card->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcv', 'show', $first), chat: self::OWNER));
        $copies = array_column(array_merge(...$this->inlineKeyboard(0)), 'copy_text');
        self::assertContains(['text' => '6037997700001119'], $copies, 'the card\'s number copied at a tap');
    }

    public function testACardShownToAPaymentIsKeptAndTheCardsRefreshTheirOwnMethod(): void
    {
        $card = $this->cardMethod();
        $this->cardPayment($this->topUpOrder($this->customer(), '50000'), $card);
        $paid = PaymentCard::query()->where('payment_method_id', $card->id)->sole();

        $this->send($this->tap(Nav::to('pmc', 'show', $card->id), chat: self::OWNER));
        self::assertContains(Nav::to('pmc', 'show', $card->id), $this->callbacks(0), '«🔄 تازه‌سازی» names its method: a window kept from before refreshes its own cards');

        $this->send($this->tap(Nav::to('pmcv', 'show', $paid->id), chat: self::OWNER));
        self::assertNotContains(Nav::to('pmcv', 'del', $paid->id), $this->callbacks(0), 'no delete offered');
        $this->send($this->tap(Nav::to('pmcv', 'del', $paid->id), chat: self::OWNER));
        self::assertStringContainsString('با این کارت پرداخت شده', (string) $this->popup(), 'an old or forged delete: said, not asked');
        self::assertStringNotContainsString('❓', implode("\n", $this->said()), 'no question claiming no payment was shown it');
        self::assertTrue(PaymentCard::query()->whereKey($paid->id)->exists());
    }

    public function testACardMethodIsAddedByItsDriversFormWithItsFirstCard(): void
    {
        $this->send($this->tap(Nav::to('pma'), chat: self::OWNER));
        self::assertContains(Nav::to('pmf', 'new', 'manual'), $this->callbacks(0));
        self::assertNotContains(Nav::to('pmf', 'new', 'wallet'), $this->callbacks(0), 'the wallet is built in');

        $this->send($this->tap(Nav::to('pmf', 'new', 'manual'), chat: self::OWNER));
        self::assertStringContainsString('نام روش', $this->said()[0]);
        $this->send($this->message('کارت به کارت (ملی)', chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmf', 's', 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmf', 's', 2), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmf', 's', 3), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmf', 's', 4), chat: self::OWNER));
        self::assertStringContainsString('شماره کارت', $this->said()[0]);
        $this->send($this->message('۶۰۳۷-۹۹۷۷-۰۰۰۰-۱۱۱۹', chat: self::OWNER));
        $this->send($this->message('AmoBot', chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmf', 's', 7), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmf', 's', 8), chat: self::OWNER));
        self::assertStringContainsString('6037 9977 0000 1119', $this->said()[0], 'the walk ends on the card');

        $this->send($this->tap(Nav::to('pmf', 'save'), chat: self::OWNER));
        $method = PaymentMethod::query()->where('label', 'کارت به کارت (ملی)')->sole();
        self::assertSame('manual', $method->driver);
        self::assertSame(['6037997700001119'], PaymentCard::query()->where('payment_method_id', $method->id)->pluck('number')->all());

        // A second card from the method's cards.
        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcn', 'new', $method->id), chat: self::OWNER));
        $this->send($this->message('6037991100002223', chat: self::OWNER));
        $this->send($this->message('Ali', chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcn', 's', 2), chat: self::OWNER));
        $this->send($this->message('۳۰۰ هزار تومان', chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcn', 'save'), chat: self::OWNER));
        $second = PaymentCard::query()->where('number', '6037991100002223')->sole();
        self::assertSame(['Ali', '300000'], [$second->holder, (string) (int) $second->daily_cap]);

        $this->send($this->tap(Nav::to('pmcv', 'on', $second->id, 0), chat: self::OWNER));
        self::assertFalse($second->refresh()->enabled);
        self::assertSame(2, PaymentCard::query()->where('payment_method_id', $method->id)->count(), 'the other card kept as it was');
    }

    public function testWordsTypedForACardsNumberAreAskedAgain(): void
    {
        $method = $this->cardMethod();

        $this->send($this->tap(Nav::to('pmcn', 'new', $method->id), chat: self::OWNER));
        $this->send($this->message('کارت ملی خودم', chat: self::OWNER));
        self::assertStringContainsString('شماره کارت را به عدد بنویسید.', implode("\n", $this->said()), 'never kept as a blank number');
        $this->send($this->message('۶۰۳۷-۹۹۱۱-۰۰۰۰-۲۲۲۳', chat: self::OWNER));
        self::assertStringContainsString('نام صاحب کارت', implode("\n", $this->said()), 'the next step');
    }

    public function testAnOnlineGatewaysSecretIsNeverShownAndKeptOnAnEdit(): void
    {
        $this->send($this->tap(Nav::to('pmf', 'new', 'zarinpal'), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmf', 's', 0), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmf', 's', 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmf', 's', 2), chat: self::OWNER));
        $this->send($this->message(FakeZarinpal::MERCHANT, chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmf', 's', 4), chat: self::OWNER));
        self::assertStringNotContainsString(FakeZarinpal::MERCHANT, implode("\n", $this->said()));
        $this->send($this->tap(Nav::to('pmf', 'save'), chat: self::OWNER));
        $method = PaymentMethod::query()->where('driver', 'zarinpal')->sole();

        $this->send($this->tap(Nav::to('pmf', 'edit', $method->id), chat: self::OWNER));
        self::assertStringContainsString('ذخیره شده', $this->said()[0]);
        self::assertContains(Nav::to('pmf', 't', 'sandbox', 1), $this->callbacks(0), 'the switch\'s button carries the value it sets');
        $this->send($this->tap(Nav::to('pmf', 't', 4, 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmf', 't', 4, 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmf', 'save'), chat: self::OWNER));
        self::assertTrue($method->refresh()->config['sandbox'] ?? false, 'the switch saved');
        self::assertStringContainsString('حالت آزمایشی', $this->said()[0], 'its summary on its page');
    }

    public function testAMethodWhoseDriverIsGoneIsOnlySwitchedOffOrDeleted(): void
    {
        $gone = PaymentMethod::query()->create(['driver' => 'retired_gateway', 'label' => 'درگاه قدیمی', 'config' => ['api_key' => 'x'], 'enabled' => true, 'sort' => Sorting::next(PaymentMethod::class)]);

        $this->send($this->tap(Nav::to('pm'), chat: self::OWNER));
        self::assertContains('⚠️ درگاه قدیمی · درایور نصب نیست', $this->buttonLabels(0), 'listed, its chip saying nobody is offered it');

        $this->send($this->tap(Nav::to('pmv', 'show', $gone->id), chat: self::OWNER));
        self::assertStringContainsString(PaymentMethods::NOT_INSTALLED, $this->said()[0]);
        self::assertNotContains(Nav::to('pmf', 'edit', $gone->id), $this->callbacks(0), 'no form to edit');
        self::assertContains(Nav::to('pmv', 'on', $gone->id, 0), $this->callbacks(0), 'switched off');
        self::assertContains(Nav::to('pmv', 'del', $gone->id), $this->callbacks(0), 'or deleted');

        $this->send($this->tap(Nav::to('pmv', 'on', $gone->id, 0), chat: self::OWNER));
        self::assertFalse($gone->refresh()->enabled);
        self::assertNotContains(Nav::to('pmv', 'on', $gone->id, 1), $this->callbacks(0), 'never offered on again: the API refuses it');

        $this->send($this->tap(Nav::to('pmv', 'on', $gone->id, 1), chat: self::OWNER));
        self::assertSame(PaymentMethods::NOT_INSTALLED, $this->popup(), 'an older window\'s button: the API\'s words');
        self::assertFalse($gone->refresh()->enabled);

        $this->send($this->tap(Nav::to('pmv', 'gone', $gone->id), chat: self::OWNER));
        self::assertNull(PaymentMethod::query()->find($gone->id));
    }

    public function testACardsChangeReadsTheCardsUnderTheMethodsLock(): void
    {
        $method = $this->cardMethod();
        $card = PaymentCard::query()->where('payment_method_id', $method->id)->sole();
        $spare = $this->paymentCard($method, ['number' => '6037991100002223', 'holder' => 'Ali']);
        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));

        // The cards a change sends back whole are read inside the transaction that locked them first: an admin's change in
        // another chat at the same moment waits for it, and is not saved over (a card added deleted, one deleted made again).
        $outside = $this->db()->transactionLevel();
        foreach ([Nav::to('pmcv', 'on', $card->id, 0), Nav::to('pmcv', 'down', $card->id, 1), Nav::to('pmcv', 'gone', $spare->id)] as $tap) {
            $reads = [];
            $this->whileListening(QueryExecuted::class, function (QueryExecuted $query) use (&$reads): void {
                if (preg_match('/^select\W.*\W' . self::TABLE_PREFIX . 'payment_cards\W/is', $query->sql) === 1) {
                    $reads[] = $this->db()->transactionLevel();
                }
            }, fn() => $this->send($this->tap($tap, chat: self::OWNER)));
            self::assertGreaterThan($outside, $reads[0] ?? $outside, $tap . ': the first read of the cards is under the lock');
        }
        self::assertFalse($card->refresh()->enabled);
        self::assertNull(PaymentCard::query()->find($spare->id));
    }

    public function testACardsArrowMovesItOnceFromThePlaceItWasDrawnAt(): void
    {
        $method = $this->cardMethod();
        $first = PaymentCard::query()->where('payment_method_id', $method->id)->sole();
        $second = $this->paymentCard($method, ['number' => '6037991100002223', 'holder' => 'Ali']);
        $third = $this->paymentCard($method, ['number' => '6037991100003338', 'holder' => 'Reza']);
        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));

        $this->send($this->tap(Nav::to('pmcv', 'show', $first->id), chat: self::OWNER));
        self::assertContains(Nav::to('pmcv', 'down', $first->id, 1), $this->offered(), 'its place carried');
        $this->send($this->tap(Nav::to('pmcv', 'down', $first->id, 1), chat: self::OWNER));
        // The same 🔽 again (a double tap, the old window): from a place it is no longer at, nothing moves.
        $this->send($this->tap(Nav::to('pmcv', 'down', $first->id, 1), chat: self::OWNER));
        self::assertSame([$second->id, $first->id, $third->id], PaymentCard::query()->where('payment_method_id', $method->id)->orderBy('sort')->orderBy('id')->pluck('id')->all(), 'one place down, once');
        self::assertContains(Nav::to('pmcv', 'down', $first->id, 2), $this->offered(), 'shown where it now is');
    }

    public function testACardEditedAfterAnotherAdminDeletedItIsSaidGone(): void
    {
        $method = $this->cardMethod();
        $card = PaymentCard::query()->where('payment_method_id', $method->id)->sole();
        $this->paymentCard($method, ['number' => '6037991100002223', 'holder' => 'Ali']);
        $this->send($this->tap(Nav::to('pmc', 'show', $method->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('pmcn', 'edit', $card->id), chat: self::OWNER));
        $card->delete();

        $this->send($this->tap(Nav::to('pmcn', 'save'), chat: self::OWNER));
        self::assertSame('⚠️ این کارت دیگر نیست؛ چیزی ذخیره نشد', $this->popup(), 'not «saved»');
        self::assertSame(['6037991100002223'], PaymentCard::query()->where('payment_method_id', $method->id)->pluck('number')->all(), 'the other card as it was, and no card made again');
    }

    public function testAutomaticDepositApprovalShowsItsKeyAndANewOneIsAskedFirst(): void
    {
        $this->send($this->tap(Nav::to('pmd'), chat: self::OWNER));
        self::assertContains(Nav::to('pmd', 'on', 1), $this->callbacks(0));
        $this->send($this->tap(Nav::to('pmd', 'on', 1), chat: self::OWNER));
        $key = $this->service(DepositSettings::class)->key();
        self::assertStringContainsString('<tg-spoiler><code>' . $key . '</code></tg-spoiler>', $this->said()[0], 'the key behind a spoiler, copied whole');

        self::assertStringContainsString('تایید خودکار واریزها: <b>🟢 روشن</b>', $this->said()[0], 'how it stands first, in its card');
        $copies = array_column(array_merge(...$this->inlineKeyboard($this->windowCall())), 'copy_text');
        self::assertContains(['text' => $key], $copies, 'the key copied by its button too');
        self::assertContains(Nav::to('pmd'), $this->callbacks($this->windowCall()), '«🔄 تازه‌سازی»: whether the test message came');

        $this->send($this->tap(Nav::to('pmd', 'key'), chat: self::OWNER));
        $rotate = $this->marked(Nav::to('pmd', 'rotate'));
        self::assertSame('danger', $this->inlineKeyboard(0)[0][1]['style'] ?? null, 'red: the key in ForApp stops working');
        $this->send($this->tap($rotate, chat: self::OWNER));
        $new = $this->service(DepositSettings::class)->key();
        self::assertNotSame($key, $new);
        $this->send($this->tap($rotate, chat: self::OWNER));
        self::assertSame($new, $this->service(DepositSettings::class)->key(), 'tapped twice, one new key: the one handed over still works');
    }

    public function testAnAgentManagesTheirOwnMethodsAndTheMainShopsAdminTheMainOnes(): void
    {
        $bot = $this->agentBot();
        $agentMethod = CurrentBot::run($bot, fn(): PaymentMethod => $this->cardMethod('کارت نماینده'));

        $this->sendTo($bot, $this->message('/admin', chat: self::AGENT_TELEGRAM_ID));
        self::assertStringContainsString('🤝 نماینده', $this->said()[0]);
        $this->sendTo($bot, $this->tap(Nav::to('pmv', 'on', $agentMethod->id, 0), chat: self::AGENT_TELEGRAM_ID));
        self::assertFalse(CurrentBot::run($bot, static fn(): bool => $agentMethod->refresh()->enabled), 'through the agent panel\'s route');
        $this->sendTo($bot, $this->tap(Nav::to('sv'), chat: self::AGENT_TELEGRAM_ID));
        self::assertStringNotContainsString('🖥 سرورها', $this->said()[0], 'the servers are the owner\'s');

        // The main shop's admin: the main shop's methods, as the owner manages them.
        $card = $this->cardMethod();
        $this->customer(['telegram_id' => 7100, 'role' => UserRole::Admin]);
        $this->send($this->tap(Nav::to('hs'), chat: 7100));
        self::assertContains(Nav::to('pm'), $this->callbacks(0));
        $this->send($this->tap(Nav::to('pmv', 'on', $card->id, 0), chat: 7100));
        self::assertFalse($card->refresh()->enabled, 'through the owner panel\'s route');
        self::assertFalse(CurrentBot::run($bot, static fn(): bool => $agentMethod->refresh()->enabled), 'the agent\'s as they left it');
    }

    /** Where the customers' money goes: a made-up button of another shop's method or card moves nothing there, either way round. */
    public function testNobodyReachesAnotherShopsMethodOrItsCards(): void
    {
        $bot = $this->agentBot();
        $theirs = CurrentBot::run($bot, fn(): PaymentMethod => $this->cardMethod('کارت نماینده'));
        $ours = $this->cardMethod();
        $this->paymentCard($ours, ['number' => '6037991100002223', 'holder' => 'Ali']);
        CurrentBot::run($bot, fn(): PaymentCard => $this->paymentCard($theirs, ['number' => '6037991100003338', 'holder' => 'Reza']));
        $this->customer(['telegram_id' => 7100, 'role' => UserRole::Admin]);
        $cards = static fn(PaymentMethod $method): array => PaymentCard::query()->withoutGlobalScopes()->where('payment_method_id', $method->id)->orderBy('id')->get()->map(static fn(PaymentCard $card): array => [$card->number, $card->holder, $card->enabled])->all();

        foreach ([
            'an agent' => [$ours, fn(Update $update) => $this->sendTo($bot, $update), self::AGENT_TELEGRAM_ID],
            'a main shop\'s admin' => [$theirs, $this->send(...), 7100],
        ] as $who => [$method, $send, $chat]) {
            $before = $cards($method);
            $card = PaymentCard::query()->withoutGlobalScopes()->where('payment_method_id', $method->id)->orderBy('id')->value('id');
            foreach ([
                Nav::to('pmv', 'on', $method->id, 0), Nav::to('pmv', 'gone', $method->id), Nav::to('pmv', 'age', $method->id), '30', Nav::to('pmf', 'edit', $method->id), Nav::to('pmf', 'e', 'label'), 'روش دیگر', Nav::to('pmf', 'save'),
                Nav::to('pmc', 'show', $method->id), Nav::to('pmcv', 'on', $card, 0), Nav::to('pmcv', 'gone', $card), Nav::to('pmcn', 'edit', $card), Nav::to('pmcn', 'e', 'number'), '6219861000004446', Nav::to('pmcn', 'save'),
            ] as $step) {
                $send(str_starts_with($step, Nav::PREFIX) ? $this->tap($step, chat: $chat) : $this->message($step, chat: $chat));
                self::assertStringNotContainsString($method->label, implode("\n", $this->said()), "{$who}: {$step}: nothing of it shown");
            }
            $kept = PaymentMethod::query()->withoutGlobalScopes()->findOrFail($method->id);
            self::assertSame([$method->label, true, null], [$kept->label, $kept->enabled, $kept->min_account_days], $who);
            self::assertCount(2, $before);
            self::assertSame($before, $cards($method), "{$who}: the cards the money goes to");
        }
    }
}
