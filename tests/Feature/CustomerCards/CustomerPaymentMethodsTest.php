<?php

declare(strict_types=1);

namespace Tests\Feature\CustomerCards;

use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Exceptions\OwnersRuleException;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Customers\CustomerCards;
use App\Modules\Telegram\Reports\GroupButtons;
use App\Modules\Telegram\Update\Update;
use App\Modules\Users\Models\User;
use Tests\BotTestCase;

/**
 * «💳 روش‌های پرداخت» on a customer's card in the report group: the account's age and each method but the built-ins with
 * its state for them — on, off, an account younger than it asks, blocked, allowed —; a method's view allows, blocks
 * (asked first: with a note typed under the card, or without one) and resets them, as the customer's page does, under
 * the admin's name. Never the admin's own account nor an agent's: those read only.
 */
final class CustomerPaymentMethodsTest extends BotTestCase
{
    /** A card of the bot's in the group, under which the buttons are pressed. */
    private const CARD = 5353;

    /** @var array<string, int> */
    private array $threads;

    private User $boss;

    private User $ali;

    private PaymentMethod $card;

    private PaymentMethod $zarinpal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->threads = $this->reportGroup();
        $this->boss = $this->admin(['telegram_id' => self::GROUP_ADMIN, 'username' => 'boss']);
        $this->ali = $this->customer(['telegram_id' => 7070, 'username' => 'ali']);
        $this->ali->forceFill(['created_at' => now()->subDays(45)])->save();
        $this->walletMethod();
        $this->card = $this->cardMethod(overrides: ['min_account_days' => 30]);
        $this->zarinpal = $this->zarinpalMethod(overrides: ['enabled' => false]);
    }

    public function testTheFrontOpensTheSectionWhichSaysEachMethodsStateForThem(): void
    {
        $this->send($this->groupText("/manage #{$this->ali->id}"));
        self::assertContains("up:o:{$this->ali->id}", $this->callbacks(0), 'the front offers it to a bot admin');

        $this->send($this->press("up:o:{$this->ali->id}"));
        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls());
        self::assertSame(implode("\n", [
            "⚙️ <b>مدیریت کاربر › روش‌های پرداخت</b> · \u{200E}#{$this->ali->id}",
            "👤 <a href=\"tg://user?id=7070\">Ali</a> · \u{200E}@ali · <code>7070</code>",
            '📅 عمر حساب: ۴۵ روز',
            '▫️ کارت به کارت (ملت): 🟢 روشن',
            '▫️ زرین‌پال: ⏸ خاموش',
            'ℹ️ هر روش را بزنید تا برای او مجاز، مسدود یا مثل بقیه شود.',
        ]), $this->params(0)['text'], 'the wallet takes no lists: not here');
        self::assertSame([['🟢 کارت به کارت (ملت)'], ['⏸ زرین‌پال'], ['⬅️ بازگشت']], $this->labels(0));
        self::assertSame(["up:m:{$this->ali->id}:{$this->card->id}", "up:m:{$this->ali->id}:{$this->zarinpal->id}", "um:o:{$this->ali->id}"], $this->callbacks(0));

        // Younger than the card method asks; on the gateway's allow list while it is off; then blocked on the card.
        $this->ali->forceFill(['created_at' => now()->subDays(10)])->save();
        PaymentMethodUser::query()->create(['payment_method_id' => $this->zarinpal->id, 'user_id' => $this->ali->id, 'rule' => MethodRule::Allow]);
        $this->send($this->press("up:o:{$this->ali->id}"));
        self::assertStringContainsString("\n📅 عمر حساب: ۱۰ روز\n▫️ کارت به کارت (ملت): ⏳ حساب جوان‌تر از ۳۰ روز\n▫️ زرین‌پال: ✅ مجاز · با این‌که روش خاموش است\n", $this->params(0)['text']);
        self::assertSame([['⏳ کارت به کارت (ملت)'], ['✅ زرین‌پال'], ['⬅️ بازگشت']], $this->labels(0));

        PaymentMethodUser::query()->create(['payment_method_id' => $this->card->id, 'user_id' => $this->ali->id, 'rule' => MethodRule::Block, 'note' => 'رسید جعلی']);
        $this->send($this->press("up:o:{$this->ali->id}"));
        self::assertStringContainsString("\n▫️ کارت به کارت (ملت): 🚫 مسدود · «رسید جعلی»\n", $this->params(0)['text']);
    }

    public function testAMethodIsAllowedBlockedWithOrWithoutWhyAndReset(): void
    {
        $id = $this->ali->id;
        $method = $this->card->id;
        $this->send($this->press("up:m:{$id}:{$method}"));
        self::assertStringContainsString("\n💳 <b>کارت به کارت (ملت)</b>\n🚦 وضعیت برای او: 🟢 روشن\n📅 عمر حساب: ۴۵ روز · این روش: حساب‌های بالای ۳۰ روز\n", $this->params(0)['text']);
        self::assertSame([['🚫 مسدود', '✅ مجاز'], ['⬅️ بازگشت']], $this->labels(0), 'each row\'s first on the right');
        self::assertSame(["up:b:{$id}:{$method}", "up:a:{$id}:{$method}:n", "up:o:{$id}"], $this->callbacks(0), '«✅ مجاز» carries the rule it was drawn from: none');

        $this->send($this->press("up:a:{$id}:{$method}:n"));
        self::assertSame([MethodRule::Allow, '@boss'], [$this->rule()?->rule, $this->rule()?->created_by], 'under the admin\'s name');
        self::assertSame('✅ «کارت به کارت (ملت)» برای او مجاز شد.', $this->popup());
        self::assertMatchesRegularExpression("/🚦 وضعیت برای او: ✅ مجاز\n✍️ ثبت: [^\n]+، [۰-۹:]+ · توسط \u{2068}@boss\u{2069}\n/u", $this->params(0)['text'], 'when, and who as a decision\'s reviewer reads');
        self::assertSame([['↩️ پیش‌فرض', '🚫 مسدود'], ['⬅️ بازگشت']], $this->labels(0), 'what it is not yet');
        self::assertSame(["up:r:{$id}:{$method}:a", "up:b:{$id}:{$method}", "up:o:{$id}"], $this->callbacks(0));

        // «🚫 مسدود» is asked first: with a note, or without one.
        $this->send($this->press("up:b:{$id}:{$method}"));
        self::assertSame(MethodRule::Allow, $this->rule()?->rule, 'asked, not made');
        self::assertStringContainsString('❓ <b>«کارت به کارت (ملت)» برای او مسدود شود؟</b>', $this->params(0)['text']);
        self::assertSame([['✍️ با توضیح', '🚫 بدون توضیح'], ['⬅️ انصراف']], $this->labels(0));
        self::assertSame(["up:bn:{$id}:{$method}", "up:bs:{$id}:{$method}", "up:m:{$id}:{$method}"], $this->callbacks(0));

        $this->send($this->press("up:bn:{$id}:{$method}"));
        self::assertSame(['sendMessage', 'answerCallbackQuery'], $this->calls());
        self::assertSame("🚫 چرا «کارت به کارت (ملت)» برای او مسدود می‌شود؟ دلیل را در پاسخ همین پیام بنویسید (تا ۲۵۵ حرف)، مثلا: رسید جعلی \u{200E}@boss", $this->params(0)['text']);
        self::assertTrue($this->markup(0)['force_reply']);
        self::assertSame(CustomerCards::WRITE_REPLY, $this->popup());
        $prompt = $this->prompt();

        $this->send($this->reply($prompt, str_repeat('ب', 300)));
        self::assertSame(MethodRule::Allow, $this->rule()?->rule, 'a note past 255 refused');
        self::assertCount(1, $this->said(), 'its words under the reply, the question kept');

        $this->send($this->reply($prompt, 'رسید جعلی فرستاد'));
        self::assertSame([MethodRule::Block, 'رسید جعلی فرستاد'], [$this->rule()?->rule, $this->rule()?->note]);
        self::assertSame(['editMessageText', 'deleteMessage', 'sendMessage'], $this->calls());
        self::assertSame((string) self::CARD, $this->params(0)['message_id'], 'the card redrawn');
        self::assertStringContainsString("🚦 وضعیت برای او: 🚫 مسدود\n📝 دلیل: رسید جعلی فرستاد\n", $this->params(0)['text']);
        self::assertSame('🚫 «کارت به کارت (ملت)» برای او مسدود شد.', $this->params(2)['text'], 'the word under the reply');

        // Leaving the block list is asked first, why it was blocked said; then made.
        $this->send($this->press("up:r:{$id}:{$method}:b"));
        self::assertSame(MethodRule::Block, $this->rule()?->rule, 'asked, not lifted');
        self::assertStringContainsString('❓ <b>«کارت به کارت (ملت)» از لیست سیاه برداشته شود؟</b> (چرا مسدود شده بود: «رسید جعلی فرستاد»)', $this->params(0)['text']);
        self::assertSame([['⬅️ انصراف', '✔️ بله']], $this->labels(0));
        self::assertSame(["up:m:{$id}:{$method}", "up:r:{$id}:{$method}:b:y"], $this->callbacks(0));
        $this->send($this->press("up:r:{$id}:{$method}:b:y"));
        self::assertNull($this->rule(), 'off both lists');
        self::assertSame('↩️ «کارت به کارت (ملت)» برای او مثل بقیه مشتری‌ها شد.', $this->popup());
        self::assertStringContainsString('🚦 وضعیت برای او: 🟢 روشن', $this->params(0)['text']);

        $this->send($this->press("up:bs:{$id}:{$method}"));
        self::assertSame([MethodRule::Block, null], [$this->rule()?->rule, $this->rule()?->note], 'blocked without a note');
        self::assertSame('🚫 «کارت به کارت (ملت)» برای او مسدود شد.', $this->popup());
    }

    public function testButtonsDrawnBeforeTheRuleChangedUndoNothingUnseen(): void
    {
        $id = $this->ali->id;
        $method = $this->card->id;
        // A copy of the card drawn while the method was the default; another admin blocks him meanwhile, with why.
        PaymentMethodUser::query()->create(['payment_method_id' => $method, 'user_id' => $id, 'rule' => MethodRule::Block, 'note' => 'رسید جعلی', 'created_by' => '@other']);
        $changed = 'وضعیت این روش برای او بعد از کشیده شدن این دکمه‌ها عوض شده است؛ وضعیت فعلی را ببینید و دوباره انتخاب کنید.';

        foreach (["up:a:{$id}:{$method}:n", "up:r:{$id}:{$method}:a", "up:a:{$id}:{$method}"] as $stale) {
            $this->send($this->press($stale));
            self::assertSame([MethodRule::Block, 'رسید جعلی', '@other'], [$this->rule()?->rule, $this->rule()?->note, $this->rule()?->created_by], "{$stale}: nothing set");
            self::assertSame($changed, $this->popup(), $stale);
            self::assertStringContainsString("🚦 وضعیت برای او: 🚫 مسدود\n📝 دلیل: رسید جعلی\n", $this->params(0)['text'], "{$stale}: the method as it now stands");
            self::assertSame(["up:r:{$id}:{$method}:b", "up:a:{$id}:{$method}:b", "up:o:{$id}"], $this->callbacks(0), "{$stale}: asked again");
        }

        // «🚫 بدون توضیح» on a stale «🚫 مسدود» question keeps the note it was blocked with.
        $this->send($this->press("up:bs:{$id}:{$method}"));
        self::assertSame([MethodRule::Block, 'رسید جعلی', '@other'], [$this->rule()?->rule, $this->rule()?->note, $this->rule()?->created_by]);
        self::assertSame('🚫 «کارت به کارت (ملت)» همین حالا برای او مسدود است؛ دلیل ثبت‌شده‌اش ماند.', $this->popup());

        // Pressed on what it now is, it is asked first (a block lifted), then done.
        $this->send($this->press("up:a:{$id}:{$method}:b"));
        self::assertSame(MethodRule::Block, $this->rule()?->rule, 'asked, not lifted');
        self::assertStringContainsString('❓ <b>«کارت به کارت (ملت)» برای او مجاز شود؟</b> (چرا مسدود شده بود: «رسید جعلی»)', $this->params(0)['text']);
        self::assertSame(["up:m:{$id}:{$method}", "up:a:{$id}:{$method}:b:y"], $this->callbacks(0));
        $this->send($this->press("up:a:{$id}:{$method}:b:y"));
        self::assertSame([MethodRule::Allow, null, '@boss'], [$this->rule()?->rule, $this->rule()?->note, $this->rule()?->created_by]);
    }

    public function testLiftingABlockIsAskedFirstAndAnAnswerOnAStaleQuestionLiftsNothing(): void
    {
        $id = $this->ali->id;
        $method = $this->card->id;
        PaymentMethodUser::query()->create(['payment_method_id' => $method, 'user_id' => $id, 'rule' => MethodRule::Block, 'created_by' => '@other']);

        $this->send($this->press("up:m:{$id}:{$method}"));
        self::assertSame(["up:r:{$id}:{$method}:b", "up:a:{$id}:{$method}:b", "up:o:{$id}"], $this->callbacks(0));

        // «✅ مجاز»: asked, no reason to say; «⬅️ انصراف» back on the method, nothing changed.
        $this->send($this->press("up:a:{$id}:{$method}:b"));
        self::assertStringEndsWith('❓ <b>«کارت به کارت (ملت)» برای او مجاز شود؟</b> از لیست سیاه به لیست سفید این روش می‌رود: روش را حتی وقتی خاموش است یا حسابش جوان‌تر از حداقل عمر حساب است می‌بیند و رسیدهای تازه‌اش دوباره می‌توانند خودکار تایید شوند.', $this->params(0)['text']);
        self::assertSame([['⬅️ انصراف', '✔️ بله']], $this->labels(0));
        $this->send($this->press("up:m:{$id}:{$method}"));
        self::assertSame(MethodRule::Block, $this->rule()?->rule);
        self::assertStringContainsString('🚦 وضعیت برای او: 🚫 مسدود', $this->params(0)['text']);

        // Answered after another admin moved him meanwhile: nothing set, the method as it now stands.
        $this->send($this->press("up:r:{$id}:{$method}:b"));
        PaymentMethodUser::query()->where('user_id', $id)->update(['rule' => MethodRule::Allow->value]);
        $this->send($this->press("up:r:{$id}:{$method}:b:y"));
        self::assertSame(MethodRule::Allow, $this->rule()?->rule, 'the allow list another admin chose, kept');
        self::assertStringContainsString('عوض شده است', (string) $this->popup());

        // A question kept from before the method was deleted.
        $this->zarinpal->delete();
        $this->send($this->press("up:r:{$id}:{$this->zarinpal->id}:b:y"));
        self::assertSame('این روش پرداخت دیگر پیدا نشد.', $this->popup());

        $this->send($this->press("up:a:{$id}:{$method}:b:x"));
        self::assertSame(['answerCallbackQuery'], $this->calls(), 'anything but «✔️ بله» after the drawn rule: only answered');
    }

    public function testEveryButtonFitsTelegramsCallbackDataWithTheLongestIds(): void
    {
        $id = 9_999_999_999;
        foreach (['a', 'r'] as $action) {
            foreach (['n', 'a', 'b'] as $drawn) {
                self::assertLessThanOrEqual(64, strlen(CustomerCards::data('up:', $action, $id, $id, $drawn, 'y')), "{$action}:{$drawn}:y");
            }
        }
        foreach (['m', 'b', 'bn', 'bs'] as $action) {
            self::assertLessThanOrEqual(64, strlen(CustomerCards::data('up:', $action, $id, $id)), $action);
        }
        self::assertLessThanOrEqual(64, strlen('ask:' . implode(':', ['up', 'b', $id, $id, $id])), 'the question\'s record');
    }

    public function testWhyAnsweredForAMethodDeletedMeanwhileClosesTheQuestion(): void
    {
        $id = $this->ali->id;
        $this->send($this->press("up:bn:{$id}:{$this->zarinpal->id}"));
        $prompt = $this->prompt();
        $this->zarinpal->delete();

        $this->send($this->reply($prompt, 'رسید جعلی'));

        self::assertSame(['editMessageText', 'deleteMessage', 'sendMessage'], $this->calls(), 'the card back on the section, the question gone');
        self::assertSame((string) $prompt, (string) $this->params(1)['message_id']);
        self::assertStringContainsString('📅 عمر حساب', $this->params(0)['text']);
        self::assertStringNotContainsString('زرین‌پال', $this->params(0)['text']);
        self::assertSame('این روش پرداخت دیگر پیدا نشد.', $this->params(2)['text']);
        self::assertSame(0, PaymentMethodUser::query()->count());

        // Replied again: answered already, nothing asked anew.
        $this->send($this->reply($prompt, 'رسید جعلی'));
        self::assertNotContains('editMessageText', $this->calls());
    }

    public function testAnAccountAgeNotKnownIsNotSaid(): void
    {
        $this->ali->forceFill(['created_at' => null])->save();

        $this->send($this->press("up:o:{$this->ali->id}"));
        self::assertStringNotContainsString('عمر حساب', $this->params(0)['text']);
        self::assertStringContainsString("\n▫️ کارت به کارت (ملت): 🟢 روشن\n", $this->params(0)['text'], 'old enough for the age the method asks');

        $this->send($this->press("up:m:{$this->ali->id}:{$this->card->id}"));
        self::assertStringContainsString("🚦 وضعیت برای او: 🟢 روشن\nاین روش: حساب‌های بالای ۳۰ روز\n", $this->params(0)['text']);
    }

    public function testTheirOwnAndAnAgentsAccountReadOnly(): void
    {
        $agent = $this->agent(overrides: ['telegram_id' => 9292, 'username' => 'agent_reza']);
        $locked = [
            ActorRefusedException::OWN_ACCOUNT => [$this->boss, '🔒 حساب خودتان است؛ با مدیر دیگری یا از پنل تغییر می‌کند.'],
            ActorRefusedException::AGENT_ACCOUNT => [$agent, '🔒 حساب نماینده است؛ فقط از پنل یا «⚙️ مدیریت» ربات تغییر می‌کند.'],
        ];
        $this->readOnly($locked);
    }

    public function testATelegramAccountLinkedAsTheOwnerReadOnly(): void
    {
        // Only the owner rules it (the rules' 403): read only here, as an agent's.
        $owners = $this->customer(['telegram_id' => 9393, 'username' => 'the_owner']);
        $this->linkOwner(9393);

        $this->readOnly([OwnersRuleException::MESSAGE => [$owners, '🔒 حساب تلگرام مالک فروشگاه است؛ لیست سفید یا سیاه روش‌های پرداختش را فقط خود مالک تغییر می‌دهد.']]);
    }

    public function testTheBuiltInsAndAMethodGoneTakeNoRule(): void
    {
        $wallet = PaymentMethod::query()->where('driver', 'wallet')->sole();
        $this->send($this->press("up:a:{$this->ali->id}:{$wallet->id}"));
        self::assertStringContainsString('لیست سفید و سیاه ندارد', (string) $this->popup());
        self::assertStringContainsString('📅 عمر حساب', $this->params(0)['text'], 'the section, as it stands');

        $gone = $this->zarinpal->id;
        $this->zarinpal->delete();
        $this->send($this->press("up:m:{$this->ali->id}:{$gone}"));
        self::assertSame('این روش پرداخت دیگر پیدا نشد.', $this->popup());
        $this->send($this->press("up:a:{$this->ali->id}:{$gone}"));
        self::assertSame('این روش پرداخت دیگر پیدا نشد.', $this->popup());
        self::assertSame(0, PaymentMethodUser::query()->count());

        $this->send($this->press("up:a:{$this->ali->id}:x"));
        self::assertSame(['answerCallbackQuery'], $this->calls(), 'a malformed press only answered');
    }

    public function testOnlyTheBotsAdminsPress(): void
    {
        $this->send($this->press("up:a:{$this->ali->id}:{$this->card->id}", from: self::GROUP_MEMBER));

        self::assertSame(GroupButtons::onlyAdmins(CustomerCards::MAY), $this->popup());
        self::assertSame(0, PaymentMethodUser::query()->count());
    }

    /**
     * Each account of `$locked` read only on the card: the section and a method's view say why and offer only the way
     * back; every change pressed is refused in its words (the key), nothing asked.
     *
     * @param array<string, array{User, string}> $locked
     */
    private function readOnly(array $locked): void
    {
        foreach ($locked as $why => [$user, $lock]) {
            $this->send($this->press("up:o:{$user->id}"));
            self::assertStringEndsWith("\n\n" . $lock, $this->params(0)['text'], $why);
            self::assertStringNotContainsString('هر روش را بزنید', $this->params(0)['text'], $why);

            $this->send($this->press("up:m:{$user->id}:{$this->card->id}"));
            self::assertSame(["up:o:{$user->id}"], $this->callbacks(0), "{$why}: only the way back");

            foreach (['a', 'bs', 'r', 'b', 'bn'] as $action) {
                $this->send($this->press("up:{$action}:{$user->id}:{$this->card->id}"));
                self::assertSame($why, $this->popup(), "{$why}: {$action}");
                self::assertNotContains('sendMessage', $this->calls(), "{$why}: nothing asked");
            }
        }
        self::assertSame(0, PaymentMethodUser::query()->count());
        self::assertSame(0, ReportMessage::query()->where('ref', 'like', 'ask:up:%')->count());
    }

    private function rule(): ?PaymentMethodUser
    {
        return PaymentMethodUser::query()->where(['payment_method_id' => $this->card->id, 'user_id' => $this->ali->id])->first();
    }

    /** A press on the card's buttons, by the report group's bot admin unless told otherwise. */
    private function press(string $data, int $from = self::GROUP_ADMIN): Update
    {
        return $this->groupTap($data, self::CARD, $this->threads['users'], $from);
    }

    /** A reply to the bot's question `$prompt`, by the report group's bot admin. */
    private function reply(int $prompt, string $text): Update
    {
        return $this->groupReply('…', $text, $this->threads['users'], $prompt);
    }

    /** The message id of the section's latest question. */
    private function prompt(): int
    {
        return (int) ReportMessage::query()->where('ref', 'like', 'ask:up:%')->latest('id')->value('message_id');
    }

    /** @return list<list<string>> The labels of the n-th call's inline buttons, row by row. */
    private function labels(int $call): array
    {
        return array_map(static fn(array $row): array => array_column($row, 'text'), $this->inlineKeyboard($call));
    }
}
