<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Exceptions\OwnersRuleException;
use App\Modules\Payments\Exceptions\OwnRuleException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\MethodSettings;
use App\Modules\Payments\Models\PaymentCard;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Telegram\Admin\AdminSeats;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Door\PanelBridge;
use App\Modules\Telegram\Admin\Sections\Panel\Search\SettingsEntry;
use App\Modules\Telegram\Admin\Sections\Panel\Search\SettingsIndex;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Users\Models\User;
use Illuminate\Database\Connection;
use Tests\BotTestCase;
use Tests\Support\FakeZarinpal;

/**
 * Who may use a payment method, from «⚙️ مدیریت»: its screen says the account age it asks and how many are on its two
 * lists — not the wallet's, which takes neither —; the age is set at a question (or cleared) and saved with the whole
 * form, a card method's cards and a gateway's secret kept; each list is paged, a customer added by their number, a
 * @username or a message of theirs forwarded, with why or without, and taken off after a question. The settings search
 * finds them.
 */
final class OwnerPaymentAccessTest extends BotTestCase
{
    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
        $this->card = $this->cardMethod();
    }

    public function testTheMethodSaysItsAgeRuleAndListsAndTheWalletHasNone(): void
    {
        PaymentMethodUser::query()->create(['payment_method_id' => $this->card->id, 'user_id' => $this->customer(['telegram_id' => 5401])->id, 'rule' => MethodRule::Block]);

        $this->tapAs(Nav::to('pmv', 'show', $this->card->id));
        self::assertStringContainsString('حداقل عمر حساب: <b>بدون شرط</b>', $this->said()[0]);
        self::assertContains(Nav::to('pmv', 'age', $this->card->id), $this->callbacks(0));
        self::assertContains('✅ لیست سفید', $this->buttonLabels(0));
        self::assertContains('🚫 لیست سیاه (۱)', $this->buttonLabels(0), 'how many are on it');
        self::assertContains(Nav::to('pml', 'show', $this->card->id, 'block'), $this->callbacks(0));

        $wallet = $this->walletMethod();
        $this->tapAs(Nav::to('pmv', 'show', $wallet->id));
        self::assertStringNotContainsString('حداقل عمر حساب', $this->said()[0]);
        self::assertSame([], array_filter($this->callbacks(0), static fn(string $data): bool => str_contains($data, ':age:') || str_starts_with($data, Nav::to('pml'))), 'the wallet takes neither');

        $this->tapAs(Nav::to('pml', 'show', $wallet->id, 'allow'));
        self::assertStringContainsString('روش‌های پرداخت', $this->said()[0], 'no list of the wallet\'s: the methods instead');
        self::assertStringNotContainsString('لیست سفید', $this->said()[0]);
    }

    public function testTheAgeRuleIsSetAndClearedWithTheCardsAndASecretKept(): void
    {
        $this->paymentCard($this->card);
        $this->tapAs(Nav::to('pmv', 'age', $this->card->id));
        self::assertStringContainsString('✍️ ⏳ حداقل عمر حساب (روز)', $this->said()[0]);
        self::assertStringContainsString('فقط به مشتری‌هایی پیشنهاد می‌شود که دست‌کم این تعداد روز از عضویتشان گذشته باشد؛', $this->said()[0], 'as the panel says it');

        $this->sayAs('۵۰۰۰');
        self::assertNull($this->card->refresh()->min_account_days);
        self::assertStringContainsString('حداقل عمر حساب باید عددی از ۰ تا ۳٬۶۵۰ روز باشد', implode("\n", $this->said()), 'the API\'s refusal over the question again');

        $this->sayAs('۳۰');
        self::assertSame(30, $this->card->refresh()->min_account_days);
        self::assertSame(2, PaymentCard::query()->where('payment_method_id', $this->card->id)->count(), 'its cards kept');
        self::assertStringContainsString('✅ فقط برای حساب‌های بالای ۳۰ روز', $this->lastSaid());
        self::assertStringContainsString('حداقل عمر حساب: <b>۳۰ روز</b>', $this->lastSaid());

        $this->tapAs(Nav::to('pmv', 'age', $this->card->id));
        self::assertContains(Words::CLEAR, $this->buttonLabels($this->windowCall()), 'a rule set can be cleared');
        $this->tapAs(Nav::to('pmv', 'age0', $this->card->id));
        self::assertNull($this->card->refresh()->min_account_days);
        self::assertSame('✅ شرط عمر حساب برداشته شد', $this->popup());

        $zarinpal = $this->zarinpalMethod();
        $this->tapAs(Nav::to('pmv', 'age', $zarinpal->id));
        $this->sayAs('7');
        $zarinpal->refresh();
        self::assertSame(7, $zarinpal->min_account_days);
        $gateway = $this->service(GatewayRegistry::class)->find('zarinpal');
        self::assertNotNull($gateway);
        self::assertSame(FakeZarinpal::MERCHANT, $this->service(MethodSettings::class)->read($gateway, $zarinpal->config)['merchant_id'] ?? null, 'its secret kept');
    }

    public function testACustomerIsAddedByNumberHandleOrForwardWithOrWithoutWhyAndTakenOff(): void
    {
        $ali = $this->customer(['telegram_id' => 5501, 'username' => 'ali_k', 'first_name' => 'Ali']);
        $reza = $this->customer(['telegram_id' => 5502, 'first_name' => 'Reza']);

        $this->tapAs(Nav::to('pml', 'show', $this->card->id, 'allow'));
        self::assertStringContainsString('<b>✅ لیست سفید</b>', $this->said()[0]);
        self::assertStringContainsString('هنوز کسی در این لیست نیست', $this->said()[0]);
        self::assertStringContainsString('را حتی وقتی خاموش است', $this->said()[0], 'what the list does');

        // By the customer's number, with why.
        self::assertContains(Nav::to('pml', 'add', $this->card->id, 'allow'), $this->callbacks(0), '«➕ افزودن مشتری» names the method and the list');
        $this->tapAs(Nav::to('pml', 'add', $this->card->id, 'allow'));
        self::assertStringContainsString('✍️ افزودن به لیست سفید', $this->said()[0]);
        $this->sayAs('#' . $ali->id);
        self::assertStringContainsString('✍️ توضیح', $this->said()[0]);
        self::assertContains(Words::SKIP, $this->buttonLabels($this->windowCall()));
        $this->sayAs('مشتری قدیمی و مطمئن');
        $row = PaymentMethodUser::query()->where(['payment_method_id' => $this->card->id, 'user_id' => $ali->id])->sole();
        self::assertSame([MethodRule::Allow, 'مشتری قدیمی و مطمئن'], [$row->rule, $row->note]);
        self::assertStringContainsString("✅ \u{2068}Ali\u{2069} به لیست سفید اضافه شد", $this->lastSaid());
        self::assertContains("👤 \u{2068}Ali\u{2069} · مشتری قدیمی و مطم…", $this->buttonLabels($this->windowCall()), 'his row: his name and why, cut to fit');

        // A message of his forwarded, without why — onto the block list.
        $this->tapAs(Nav::to('pml', 'show', $this->card->id, 'block'));
        $this->tapAs(Nav::to('pml', 'add'));
        $this->send($this->message('سلام', ['forward_origin' => ['type' => 'hidden_user', 'sender_user_name' => 'X', 'date' => 1]], chat: self::OWNER));
        self::assertStringContainsString('حسابش را در فوروارد پنهان کرده', implode("\n", $this->said()), 'a hidden sender: asked again');
        $this->send($this->message(null, ['sticker' => ['file_id' => 's'], 'forward_origin' => ['type' => 'user', 'sender_user' => ['id' => 5502, 'is_bot' => false, 'first_name' => 'Reza'], 'date' => 1]], chat: self::OWNER));
        self::assertStringContainsString('✍️ توضیح', $this->lastSaid(), 'a forwarded sticker names its sender too');
        self::assertContains(Nav::to('pml', 'skip', $this->card->id, 'block', $reza->id, 'n'), $this->callbacks($this->windowCall()), '«⏭ رد شدن» carries where he was asked: on neither list');
        $this->tapAs(Nav::to('pml', 'skip', $this->card->id, 'block', $reza->id, 'n'));
        $row = PaymentMethodUser::query()->where(['payment_method_id' => $this->card->id, 'user_id' => $reza->id])->sole();
        self::assertSame([MethodRule::Block, null], [$row->rule, $row->note]);
        self::assertNotNull($row->created_by, 'who put him there kept');

        // By his @username: on the allow list, he moves.
        $this->tapAs(Nav::to('pml', 'add'));
        $this->sayAs('@ali_k');
        self::assertStringContainsString('الان در لیست سفید است و از آن به این لیست می‌رود', $this->lastSaid());
        $this->tapAs(Nav::to('pml', 'skip', $this->card->id, 'block', $ali->id, 'a'));
        self::assertSame(MethodRule::Block, PaymentMethodUser::query()->where(['payment_method_id' => $this->card->id, 'user_id' => $ali->id])->sole()->rule);

        // One on this list already opens his row; nobody is found.
        $this->tapAs(Nav::to('pml', 'add'));
        $this->sayAs('5502');
        self::assertStringContainsString('همین حالا در لیست سیاه است', $this->lastSaid());
        self::assertStringContainsString('<b>👤 Reza</b>', str_replace(["\u{2068}", "\u{2069}"], '', $this->lastSaid()));
        $this->tapAs(Nav::to('pml', 'add'));
        $this->sayAs('@nobody_here');
        self::assertStringContainsString('مشتری‌ای با «@nobody_here» در این فروشگاه پیدا نشد', implode("\n", $this->said()));

        // A bot admin's own account is refused before why is asked (the owner's seat has none of its own).
        $sara = $this->admin(['telegram_id' => 7302, 'first_name' => 'Sara']);
        $this->send($this->tap(Nav::to('pml', 'show', $this->card->id, 'allow'), chat: 7302));
        $this->send($this->tap(Nav::to('pml', 'add'), chat: 7302));
        $this->send($this->message('#' . $sara->id, chat: 7302));
        self::assertStringContainsString(OwnRuleException::MESSAGE, implode("\n", $this->said()));
        self::assertStringContainsString('✍️ افزودن به لیست سفید', implode("\n", $this->said()), 'asked again');
        self::assertFalse(PaymentMethodUser::query()->where('user_id', $sara->id)->exists());

        // His row: why, who and when — who as a decision's reviewer reads, never `tg:<id>` —; taken off after a question.
        PaymentMethodUser::query()->where('user_id', $reza->id)->update(['created_by' => 'tg:777']);
        $this->tapAs(Nav::to('pmr', 'show', $this->card->id, $reza->id));
        self::assertStringContainsString('لیست: <b>🚫 لیست سیاه</b>', $this->said()[0]);
        self::assertStringContainsString(" · توسط شناسه تلگرام \u{2068}777\u{2069}</b>", $this->said()[0]);
        self::assertContains(Nav::to('usv', 'show', $reza->id), $this->callbacks(0), 'his page');
        self::assertContains(Nav::to('pmr', 'del', $this->card->id, $reza->id, 'block'), $this->callbacks(0), 'the way off names the list it is drawn on');
        $this->tapAs(Nav::to('pmr', 'del', $this->card->id, $reza->id, 'block'));
        self::assertStringContainsString('❓ از لیست سیاه برداشته شود؟', $this->said()[0]);
        self::assertContains(Nav::to('pmr', 'gone', $this->card->id, $reza->id, 'block'), $this->callbacks(0));
        self::assertTrue(PaymentMethodUser::query()->where('user_id', $reza->id)->exists(), 'asked, not done');
        $this->tapAs(Nav::to('pmr', 'gone', $this->card->id, $reza->id, 'block'));
        self::assertFalse(PaymentMethodUser::query()->where('user_id', $reza->id)->exists());
        self::assertSame('🗑 Reza از لیست سیاه برداشته شد', str_replace(["\u{2068}", "\u{2069}"], '', (string) $this->popup()));
        self::assertStringContainsString('<b>🚫 لیست سیاه</b>', $this->lastSaid(), 'back on the list');
    }

    public function testAWayOffDrawnOnOneListNeverTakesOffTheOtherSetSince(): void
    {
        $ali = $this->customer(['telegram_id' => 5521, 'first_name' => 'Ali']);
        PaymentMethodUser::query()->create(['payment_method_id' => $this->card->id, 'user_id' => $ali->id, 'rule' => MethodRule::Allow, 'note' => 'مشتری قدیمی']);
        $moved = 'این مشتری در این فاصله جابه‌جا شده و الان در «لیست سیاه» این روش است؛ چیزی تغییر نکرد. دوباره نگاه کنید و اگر هنوز لازم است، دوباره انجام دهید.';
        $block = fn() => PaymentMethodUser::query()->where('user_id', $ali->id)->update(['rule' => MethodRule::Block->value, 'note' => 'رسید جعلی']);

        // Asked while he was on the allow list; another admin blocks him; «🗑 برداشته شود» pressed.
        $this->tapAs(Nav::to('pmr', 'del', $this->card->id, $ali->id, 'allow'));
        self::assertContains(Nav::to('pmr', 'gone', $this->card->id, $ali->id, 'allow'), $this->callbacks(0));
        $block();
        $this->tapAs(Nav::to('pmr', 'gone', $this->card->id, $ali->id, 'allow'));
        self::assertSame([MethodRule::Block, 'رسید جعلی'], [PaymentMethodUser::query()->where('user_id', $ali->id)->sole()->rule, PaymentMethodUser::query()->where('user_id', $ali->id)->sole()->note], 'the block stays');
        self::assertSame($moved, $this->popup());
        self::assertStringContainsString('لیست: <b>🚫 لیست سیاه</b>', $this->said()[0], 'his row as it now is');
        self::assertContains(Nav::to('pmr', 'del', $this->card->id, $ali->id, 'block'), $this->callbacks($this->windowCall()));

        // The question drawn on the allow list, pressed after the block: asks nothing; nor does a button naming no list.
        foreach ([Nav::to('pmr', 'del', $this->card->id, $ali->id, 'allow') => $moved, Nav::to('pmr', 'gone', $this->card->id, $ali->id) => null] as $tap => $popup) {
            $this->tapAs($tap);
            self::assertSame($popup, $this->popup(), $tap);
            self::assertStringContainsString('لیست: <b>🚫 لیست سیاه</b>', $this->said()[0], $tap);
            self::assertTrue(PaymentMethodUser::query()->where('user_id', $ali->id)->exists(), "{$tap}: nothing taken off");
        }

        // Pressed on the list he is on now: taken off (the removal names it: `?rule=block`).
        $this->tapAs(Nav::to('pmr', 'gone', $this->card->id, $ali->id, 'block'));
        self::assertFalse(PaymentMethodUser::query()->where('user_id', $ali->id)->exists(), 'pressed on what it is: taken off');
    }

    public function testARowMovedBetweenTheScreensReadAndTheRemovalIsShownAsItIs(): void
    {
        $ali = $this->customer(['telegram_id' => 5523, 'first_name' => 'Ali']);
        PaymentMethodUser::query()->create(['payment_method_id' => $this->card->id, 'user_id' => $ali->id, 'rule' => MethodRule::Block, 'note' => 'رسید جعلی']);
        // Another admin moves him to the allow list in the very moment before the removal runs.
        $db = PaymentMethodUser::query()->getConnection();
        self::assertInstanceOf(Connection::class, $db);
        $moved = false;
        $db->beforeExecuting(static function (string $query) use ($db, $ali, &$moved): void {
            if (!$moved && preg_match('/^\s*delete\b.*payment_method_users/i', $query) === 1) {
                $moved = true;
                $db->table('payment_method_users')->where('user_id', $ali->id)->update(['rule' => MethodRule::Allow->value]);
            }
        });

        $this->tapAs(Nav::to('pmr', 'gone', $this->card->id, $ali->id, 'block'));

        self::assertTrue($moved, 'the removal was sent');
        self::assertSame(MethodRule::Allow, PaymentMethodUser::query()->where('user_id', $ali->id)->sole()->rule, 'the server took nothing off');
        self::assertStringContainsString('الان در «لیست سفید» این روش است', (string) $this->popup(), 'the server\'s words');
        self::assertStringContainsString('لیست: <b>✅ لیست سفید</b>', $this->lastSaid(), 'his row as it now is');
    }

    public function testTheRemovalTheScreenSendsIsRefusedByTheServerOnAnotherList(): void
    {
        $ali = $this->customer(['telegram_id' => 5522]);
        PaymentMethodUser::query()->create(['payment_method_id' => $this->card->id, 'user_id' => $ali->id, 'rule' => MethodRule::Block]);
        $seat = $this->service(AdminSeats::class)->of(User::query()->where('telegram_id', self::OWNER)->sole());
        self::assertNotNull($seat);
        $bridge = $this->service(PanelBridge::class)->for($seat);

        // What «🗑 برداشته شود» sends when the row moves between the screen reading it and the removal (the screen's own
        // check missed it): the server keeps the block.
        try {
            $bridge->delete("/payment-methods/{$this->card->id}/users/{$ali->id}?rule=allow");
            self::fail('a block lifted by a removal drawn on the allow list');
        } catch (ApiRefusal $refusal) {
            self::assertSame(422, $refusal->status);
            self::assertNotNull($refusal->field('rule'));
        }
        self::assertTrue(PaymentMethodUser::query()->where('user_id', $ali->id)->exists());
        $bridge->delete("/payment-methods/{$this->card->id}/users/{$ali->id}?rule=block");
        self::assertFalse(PaymentMethodUser::query()->where('user_id', $ali->id)->exists());
    }

    public function testABlockSetWhileWhyIsAskedIsNeverLiftedByTheAdd(): void
    {
        $ali = $this->customer(['telegram_id' => 5601, 'username' => 'ali_v4', 'first_name' => 'Ali']);
        $reza = $this->customer(['telegram_id' => 5602, 'username' => 'reza_v4', 'first_name' => 'Reza']);
        $moved = 'این مشتری در این فاصله جابه‌جا شده و الان در «لیست سیاه» این روش است؛ چیزی تغییر نکرد. دوباره نگاه کنید و اگر هنوز لازم است، دوباره انجام دهید.';
        $kept = fn(User $user): array => [PaymentMethodUser::query()->where('user_id', $user->id)->sole()->rule, PaymentMethodUser::query()->where('user_id', $user->id)->sole()->note];

        // «⏭ رد شدن» after another admin blocked him while «توضیح» waited (V4's probe).
        $this->tapAs(Nav::to('pml', 'show', $this->card->id, 'allow'));
        $this->tapAs(Nav::to('pml', 'add', $this->card->id, 'allow'));
        $this->sayAs('#' . $ali->id);
        self::assertContains(Nav::to('pml', 'skip', $this->card->id, 'allow', $ali->id, 'n'), $this->callbacks($this->windowCall()));
        PaymentMethodUser::query()->create(['payment_method_id' => $this->card->id, 'user_id' => $ali->id, 'rule' => MethodRule::Block, 'note' => 'رسید جعلی']);
        $this->tapAs(Nav::to('pml', 'skip', $this->card->id, 'allow', $ali->id, 'n'));
        self::assertSame([MethodRule::Block, 'رسید جعلی'], $kept($ali), 'the block and why kept');
        self::assertSame($moved, $this->popup());
        self::assertStringContainsString('لیست: <b>🚫 لیست سیاه</b>', $this->lastSaid(), 'his row as it now is');

        // Why typed after the same: the same.
        $this->tapAs(Nav::to('pml', 'show', $this->card->id, 'allow'));
        $this->tapAs(Nav::to('pml', 'add', $this->card->id, 'allow'));
        $this->sayAs('@reza_v4');
        PaymentMethodUser::query()->create(['payment_method_id' => $this->card->id, 'user_id' => $reza->id, 'rule' => MethodRule::Block, 'note' => 'رسید جعلی']);
        $this->sayAs('مشتری قدیمی');
        self::assertSame([MethodRule::Block, 'رسید جعلی'], $kept($reza));
        self::assertStringContainsString('⚠️ ' . $moved, $this->lastSaid());
        self::assertStringContainsString('لیست: <b>🚫 لیست سیاه</b>', $this->lastSaid());

        // A «⏭ رد شدن» from before it carried where he was: asked again as he now stands, nothing set.
        $this->tapAs(Nav::to('pml', 'show', $this->card->id, 'allow'));
        $this->tapAs(Nav::to('pml', 'skip', $this->card->id, 'allow', $reza->id));
        self::assertSame([MethodRule::Block, 'رسید جعلی'], $kept($reza));
        self::assertStringContainsString('الان در لیست سیاه است و از آن به این لیست می‌رود', $this->lastSaid());
        self::assertContains(Nav::to('pml', 'skip', $this->card->id, 'allow', $reza->id, 'b'), $this->callbacks($this->windowCall()));
    }

    public function testAnAccountLinkedAsTheOwnerIsRuledByTheOwnerAlone(): void
    {
        $amir = User::query()->where('telegram_id', self::OWNER)->sole();
        $this->admin(['telegram_id' => 7304, 'first_name' => 'Sara']);
        PaymentMethodUser::query()->create(['payment_method_id' => $this->card->id, 'user_id' => $amir->id, 'rule' => MethodRule::Block, 'note' => 'test']);

        // Another bot admin: no way off his row, and no adding him (V4's probe).
        $this->send($this->tap(Nav::to('pmr', 'show', $this->card->id, $amir->id), chat: 7304));
        self::assertSame([], array_filter($this->callbacks(0), static fn(string $data): bool => str_starts_with($data, Nav::to('pmr', 'del'))));
        $this->send($this->tap(Nav::to('pmr', 'gone', $this->card->id, $amir->id, 'block'), chat: 7304));
        self::assertTrue(PaymentMethodUser::query()->where('user_id', $amir->id)->exists(), 'a button from before sends nothing');
        self::assertStringContainsString('لیست: <b>🚫 لیست سیاه</b>', $this->said()[0], 'the row as it is');
        $this->send($this->tap(Nav::to('pml', 'show', $this->card->id, 'allow'), chat: 7304));
        $this->send($this->tap(Nav::to('pml', 'add', $this->card->id, 'allow'), chat: 7304));
        $this->send($this->message('#' . $amir->id, chat: 7304));
        self::assertStringContainsString(OwnersRuleException::MESSAGE, implode("\n", $this->said()), 'refused before why is asked');
        self::assertStringNotContainsString('✍️ توضیح', implode("\n", $this->said()));

        // The owner: the way off is theirs.
        $this->tapAs(Nav::to('pmr', 'show', $this->card->id, $amir->id));
        self::assertContains(Nav::to('pmr', 'del', $this->card->id, $amir->id, 'block'), $this->callbacks(0));
    }

    public function testTheSeatsOwnRowOffersNoWayOff(): void
    {
        $sara = $this->admin(['telegram_id' => 7303, 'first_name' => 'Sara']);
        PaymentMethodUser::query()->create(['payment_method_id' => $this->card->id, 'user_id' => $sara->id, 'rule' => MethodRule::Allow]);

        $this->send($this->tap(Nav::to('pmr', 'show', $this->card->id, $sara->id), chat: 7303));
        self::assertStringContainsString('لیست: <b>✅ لیست سفید</b>', $this->said()[0]);
        self::assertSame([], array_filter($this->callbacks(0), static fn(string $data): bool => str_starts_with($data, Nav::to('pmr', 'del'))), 'nobody takes themselves off (the server says 403)');

        $this->tapAs(Nav::to('pmr', 'show', $this->card->id, $sara->id));
        self::assertContains(Nav::to('pmr', 'del', $this->card->id, $sara->id, 'allow'), $this->callbacks(0), 'another admin may');
    }

    public function testEveryButtonOfTheListsFitsTelegramsCallbackDataWithTheLongestIds(): void
    {
        $id = 9_999_999_999;
        foreach ([
            Nav::to('pmr', 'del', $id, $id, 'allow'), Nav::to('pmr', 'gone', $id, $id, 'block'), Nav::to('pml', 'pick', $id, 'block', $id),
            Nav::to('pml', 'skip', $id, 'block', $id, 'b'), Nav::to('pml', 'add', $id, 'block'),
        ] as $data) {
            self::assertLessThanOrEqual(64, strlen($data), $data);
        }
    }

    public function testAWindowKeptFromBeforeAddsToItsOwnList(): void
    {
        $ali = $this->customer(['telegram_id' => 5511, 'username' => 'ali_w', 'first_name' => 'Ali']);
        $other = $this->zarinpalMethod();

        // The card's allow list drawn; the chat then opens the gateway's block list.
        $this->tapAs(Nav::to('pml', 'show', $this->card->id, 'allow'));
        $this->tapAs(Nav::to('pml', 'show', $other->id, 'block'));

        // «➕ افزودن مشتری» pressed on the window kept from before: the card's allow list, not the one the state has.
        $this->tapAs(Nav::to('pml', 'add', $this->card->id, 'allow'));
        self::assertStringContainsString('✍️ افزودن به لیست سفید', $this->said()[0]);
        $this->sayAs('@ali_w');
        self::assertStringContainsString('«' . $this->card->label . '»', $this->lastSaid());
        $this->tapAs(Nav::to('pml', 'skip', $this->card->id, 'allow', $ali->id, 'n'));

        self::assertSame([[$this->card->id, MethodRule::Allow]], PaymentMethodUser::query()->where('user_id', $ali->id)->get()->map(static fn(PaymentMethodUser $row): array => [$row->payment_method_id, $row->rule])->all());
    }

    public function testAListGoesByPages(): void
    {
        foreach (range(1, 10) as $i) {
            PaymentMethodUser::query()->create(['payment_method_id' => $this->card->id, 'user_id' => $this->customer(['telegram_id' => 5600 + $i, 'first_name' => "C{$i}"])->id, 'rule' => MethodRule::Allow]);
        }

        $this->tapAs(Nav::to('pml', 'show', $this->card->id, 'allow'));
        self::assertStringContainsString('۱۰ مشتری', $this->said()[0], '«مشتری», as the panel: «کاربر» is a device slot too');
        self::assertStringContainsString('این مشتری‌ها «', $this->said()[0]);
        self::assertContains('➕ افزودن مشتری', $this->buttonLabels(0));
        $rows = static fn(array $labels): array => array_values(array_filter($labels, static fn(string $label): bool => str_starts_with($label, '👤')));
        self::assertCount(8, $rows($this->buttonLabels(0)));
        self::assertContains(Nav::to('pml', 'page', 2), $this->callbacks(0));

        $this->tapAs(Nav::to('pml', 'page', 2));
        self::assertCount(2, $rows($this->buttonLabels(0)));

        // Another list opens on its first page.
        $this->tapAs(Nav::to('pml', 'show', $this->card->id, 'block'));
        self::assertStringContainsString('۰ مشتری', $this->said()[0]);
    }

    public function testTheSettingsSearchFindsTheListsAndTheAgeRule(): void
    {
        $first = static fn(string $query): ?SettingsEntry => SettingsIndex::find($query, static fn(): bool => true)[0] ?? null;
        foreach (['لیست سفید', 'لیست سیاه', 'مسدود کارت به کارت', 'blacklist'] as $query) {
            self::assertSame('لیست سفید و لیست سیاه روش پرداخت', $first($query)?->title, $query);
        }
        foreach (['Card Blacklist', 'Card Whitelist'] as $query) {
            self::assertSame('لیست سفید و لیست سیاه روش پرداخت', $first($query)?->title, $query);
        }
        foreach (['حداقل عمر حساب', 'سابقه عضویت', 'فیلتر امنیتی'] as $query) {
            self::assertSame('حداقل عمر حساب', $first($query)?->title, $query);
        }
        // The unpaid order's lifetime before a discount code's hold, which «مهلت» alone found first.
        foreach (['مهلت سفارش', 'لغو خودکار فاکتور', 'انقضای فاکتور', 'فاکتور پرداخت‌نشده', 'لغو خودکار', 'مهلت سفارش پرداخت نشده'] as $query) {
            $entry = $first($query);
            self::assertNotNull($entry, $query);
            self::assertSame('مهلت سفارش پرداخت‌نشده', $entry->title, $query);
            self::assertSame(Nav::to('ppj'), $entry->button('x')->markup()['callback_data'] ?? null, "{$query}: the schedule, where its task is");
        }
        self::assertSame(Nav::to('pm'), $first('لیست سیاه')?->button('x')->markup()['callback_data'] ?? null, 'the methods, where each one\'s lists are');

        // Through «🔎 جستجوی تنظیمات» itself.
        $this->tapAs(Nav::to('ss'));
        $this->sayAs('لیست سیاه');
        self::assertSame(Nav::to('pm'), $this->callbacks($this->windowCall())[0] ?? null, 'found first, opening the methods');
        self::assertStringContainsString('لیست سفید و لیست سیاه روش پرداخت', $this->buttonLabels($this->windowCall())[0] ?? '');
    }
}
