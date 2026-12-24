<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Discounts\Models\DiscountCode;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Discounts\Services\DiscountForm;
use App\Modules\Discounts\Services\DiscountSettings;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Telegram\Admin\Sections\Marketing\Words as Marketing;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Moment;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Models\TelegramSession;
use App\Modules\Telegram\Update\Update;
use App\Modules\Users\Enums\UserRole;
use App\Support\LocalTime;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;

/**
 * «🏷 کدهای تخفیف» in the bot's management (Sections\Marketing\Discounts): a code made step by step — typed answers, a
 * choice, several kinds ticked, a Jalali day — then saved at once through the panel's route, its refusals marked on the
 * summary; a code switched, edited and deleted (one an order keeps refused up front); the settings card over its two
 * groups; and the section the shop's admins' as the owner's.
 */
final class MarketingDiscountsTest extends BotTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The days typed below are ahead of this one, whenever the suite runs.
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->config(['telegram.username' => 'amo_shop_bot']);
    }

    public function testTheOwnerMakesACodeStepByStepAndSavesItOnce(): void
    {
        $this->owner();
        $this->send($this->message('/admin', chat: self::OWNER));
        $this->send($this->tap(Nav::to('hm'), chat: self::OWNER));
        self::assertContains(Nav::to('dc'), $this->windowButtons(), 'the marketing menu leads to the codes');

        $this->send($this->tap(Nav::to('dc'), chat: self::OWNER));
        self::assertStringContainsString('کدهای تخفیف', $this->said()[0]);
        self::assertContains(Nav::to('dcf', 'new'), $this->windowButtons());

        $this->send($this->tap(Nav::to('dcf', 'new'), chat: self::OWNER));
        self::assertStringContainsString('✍️ مشتری چه کدی بنویسد؟', $this->said()[0], 'each step a question');
        self::assertStringContainsString('گام ۱ از ۹', $this->said()[0], 'where the walk is');
        self::assertStringContainsString('کدهای تخفیف › افزودن کد تخفیف', $this->said()[0], 'asked from inside the form');
        self::assertContains(Nav::to('dcf', 'q', 'code', 0), $this->windowButtons(), 'a random code at a tap');
        self::assertNotContains(Nav::to('dcf', 'prev', 'code'), $this->windowButtons(), 'no step before the first');
        self::assertNotContains(Nav::to('dcf', 'skip', 'code'), $this->windowButtons(), 'the code may not be left empty');

        $this->send($this->message('nowruz', chat: self::OWNER));
        self::assertStringContainsString('تخفیف از چه نوعی باشد؟', $this->lastSaid());
        self::assertStringContainsString('گام ۲ از ۹', $this->lastSaid());
        self::assertContains(Nav::to('dcf', 'prev', 'type'), $this->windowButtons(), 'back a step');
        self::assertStringContainsString('✅ درصدی', json_encode($this->inlineKeyboard($this->buttonsCall()), JSON_UNESCAPED_UNICODE) ?: '', 'the choice in force marked');

        // Back a step: the code asked again, its value now said; a second tap of the same button lands there too.
        $this->send($this->tap(Nav::to('dcf', 'prev', 1), chat: self::OWNER));
        self::assertStringContainsString('مشتری چه کدی بنویسد؟', $this->said()[0]);
        self::assertStringContainsString('مقدار فعلی: <code>NOWRUZ</code>', $this->said()[0]);
        self::assertContains(Nav::to('dcf', 'skip', 'code'), $this->windowButtons(), 'a value kept: «⏭ همین بماند»');
        $this->send($this->tap(Nav::to('dcf', 'prev', 1), chat: self::OWNER));
        self::assertStringContainsString('مشتری چه کدی بنویسد؟', $this->said()[0], 'tapped twice: one step back');
        $this->send($this->tap(Nav::to('dcf', 'skip', 0), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'pick', 1, 0), chat: self::OWNER));
        self::assertStringContainsString('چند درصد کم شود؟', $this->said()[0]);
        self::assertStringContainsString('محدوده: از ۱ تا ۱۰۰ درصد', $this->said()[0]);

        $this->send($this->message('۲۰۰', chat: self::OWNER));
        self::assertStringContainsString('عددی بین ۱ تا ۱۰۰', $this->lastSaid(), 'out of range: asked again');
        self::assertContains(Nav::to('dcf', 'prev', 'percent'), $this->windowButtons(), 'the way back kept on the question asked again');
        $this->send($this->message('۲۰', chat: self::OWNER));
        self::assertStringContainsString('تخفیف تا چه مبلغی باشد؟', $this->lastSaid());
        self::assertContains(Nav::to('dcf', 'skip', 'max_discount'), $this->windowButtons(), 'an optional step: «⏭ رد شدن»');
        $this->send($this->message('۵۰ هزار تومان', chat: self::OWNER));
        self::assertStringContainsString('برای چه سفارش‌هایی کار کند؟', $this->lastSaid());

        $this->send($this->tap(Nav::to('dcf', 'mt', 5, 0), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'mt', 5, 1), chat: self::OWNER));
        self::assertStringContainsString('✅ تمدید', json_encode($this->inlineKeyboard($this->buttonsCall()), JSON_UNESCAPED_UNICODE) ?: '');
        $this->send($this->tap(Nav::to('dcf', 'done', 5), chat: self::OWNER));
        self::assertStringContainsString('از کی کار کند؟', $this->said()[0]);
        self::assertStringContainsString('بدون ساعت، ۰۰:۰۰ همان روز', $this->said()[0], 'what a day typed alone means');
        $this->send($this->tap(Nav::to('dcf', 'skip', 6), chat: self::OWNER));
        $this->send($this->message('1406/01/15 18', chat: self::OWNER));
        self::assertStringContainsString('روی هم چند بار استفاده شود؟', $this->lastSaid());
        $this->send($this->tap(Nav::to('dcf', 'skip', 8), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'q', 9, 0), chat: self::OWNER));

        $summary = $this->said()[0];
        self::assertStringContainsString('NOWRUZ', $summary);
        self::assertStringContainsString('۲۰٪', $summary);
        self::assertStringContainsString('خرید، تمدید', $summary);
        self::assertStringContainsString('یک‌بار مصرف', $summary);
        self::assertStringContainsString('<blockquote>', $summary, 'the review card');
        self::assertStringContainsString('محدودیت‌های بیشتر', $summary, 'the fields not walked, a section of their own');
        self::assertContains(Nav::to('dcf', 'ask', 'plans'), $this->windowButtons(), 'the plans, from the review alone');
        self::assertStringContainsString('"text":"✔️ ساختن","callback_data":"a:dcf:save","style":"success"', json_encode($this->inlineKeyboard($this->buttonsCall()), JSON_UNESCAPED_UNICODE) ?: '');
        self::assertSame(0, DiscountCode::query()->count(), 'nothing saved before «ساختن»');

        $this->send($this->tap(Nav::to('dcf', 'save'), chat: self::OWNER));
        $code = DiscountCode::query()->sole();
        self::assertSame(['NOWRUZ', 'percent', '20.00', '50000.00', ['purchase', 'renewal'], 1], [$code->code, $code->type->value, $code->value, $code->max_discount, $code->order_types, $code->per_user]);
        self::assertSame('2027-04-04 18:00', LocalTime::of($code->ends_at ?? self::fail('no end'))->format('Y-m-d H:i'));
        self::assertStringContainsString('ساخته شد', (string) $this->popup());
        self::assertContains(Nav::to('dcv', 'off', $code->id), $this->windowButtons(), 'the new code\'s own screen');
    }

    public function testARefusedSaveIsMarkedBesideItsField(): void
    {
        $this->owner();
        $this->send($this->message('/admin', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'new'), chat: self::OWNER));

        $this->send($this->tap(Nav::to('dcf', 'save'), chat: self::OWNER));

        self::assertStringContainsString('کد را بنویسید', (string) $this->popup());
        self::assertStringContainsString('⚠️', $this->said()[0], 'the summary, the refusal under the field');
        self::assertContains(Nav::to('dcf', 'save'), $this->windowButtons());
        self::assertSame(0, DiscountCode::query()->count());
    }

    public function testATickTappedTwiceIsOneTickAndARefusalNamesTheFieldShown(): void
    {
        $this->owner();
        $this->send($this->message('/admin', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'new'), chat: self::OWNER));
        $this->send($this->message('nowruz', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'pick', 1, 0), chat: self::OWNER));
        $this->send($this->message('۲۰', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'skip', 4), chat: self::OWNER));
        $purchase = self::mark('purchase');
        self::assertContains(Nav::to('dcf', 'mt', 'order_types', 0, 1, $purchase), $this->windowButtons(), 'a tick\'s button carries the tick it sets, and a mark of its choice');

        $this->send($this->tap(Nav::to('dcf', 'mt', 5, 0, 1, $purchase), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'mt', 5, 0, 1, $purchase), chat: self::OWNER));
        self::assertContains(Nav::to('dcf', 'mt', 'order_types', 0, 0, $purchase), $this->windowButtons(), 'tapped twice: still ticked');
        self::assertStringContainsString('✅ خرید', json_encode($this->inlineKeyboard($this->buttonsCall()), JSON_UNESCAPED_UNICODE) ?: '');

        // A fixed code saved without its amount: the API's `value` is the amount's here, not the percent's.
        $this->send($this->tap(Nav::to('dcf', 'ask', 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'pick', 1, 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'save'), chat: self::OWNER));
        self::assertSame('مبلغ تخفیف: مبلغ تخفیف را به تومان بنویسید.', $this->popup());
        self::assertStringContainsString('⚠️ مبلغ تخفیف: <b>—</b>', $this->said()[0], 'marked on its field');
        self::assertSame(0, DiscountCode::query()->count());
    }

    public function testACodeIsHeldToCategoriesAndPlansFromOneList(): void
    {
        $this->owner();
        $monthly = $this->category(['name' => 'ماهانه']);
        $plan = $this->plan(['name' => 'ویژه']);
        $code = $this->code('SPRING');
        $this->send($this->message('/admin', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'edit', $code->id), chat: self::OWNER));

        $this->send($this->tap(Nav::to('dcf', 'ask', 10), chat: self::OWNER));
        self::assertStringContainsString('برای کدام دسته‌ها و پلن‌ها؟', $this->said()[0]);
        $keyboard = json_encode($this->inlineKeyboard($this->buttonsCall()), JSON_UNESCAPED_UNICODE) ?: '';
        self::assertMatchesRegularExpression('/🗂 ماهانه.*ویژه/u', $keyboard, 'the categories first, marked, then the plans');
        $this->send($this->tap(Nav::to('dcf', 'mt', 10, 0, 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'mt', 10, 1, 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'done', 10), chat: self::OWNER));
        self::assertStringContainsString('🗂 ماهانه، ویژه', $this->said()[0], 'the review names both');
        $this->send($this->tap(Nav::to('dcf', 'save'), chat: self::OWNER));

        $code->refresh();
        self::assertSame([[$monthly->id], [$plan->id]], [$code->category_ids, $code->plan_ids], 'one list, sent as the two the API takes');
        $this->send($this->tap(Nav::to('dcv', 'show', $code->id), chat: self::OWNER));
        self::assertStringContainsString('دسته «ماهانه» و پلن «ویژه»', $this->said()[0]);

        // Back to every plan: «همه پلن‌ها» clears both.
        $this->send($this->tap(Nav::to('dcf', 'edit', $code->id), chat: self::OWNER));
        self::assertStringContainsString('🗂 ماهانه، ویژه', $this->said()[0], 'an edit starts from both');
        $this->send($this->tap(Nav::to('dcf', 'ask', 10), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'all', 10), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'done', 10), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'save'), chat: self::OWNER));
        self::assertSame([null, null], [$code->refresh()->category_ids, $code->plan_ids]);
    }

    public function testACodeWhoseCategoriesAreGoneIsNeverSavedAsEveryPlan(): void
    {
        $this->owner();
        $code = $this->code('GONE');
        $code->forceFill(['category_ids' => [999]])->save();
        $this->send($this->message('/admin', chat: self::OWNER));

        $this->send($this->tap(Nav::to('dcv', 'show', $code->id), chat: self::OWNER));
        self::assertStringContainsString('هیچ پلنی', $this->said()[0], 'it holds for no plan now, not for every one');
        $this->send($this->tap(Nav::to('dcf', 'edit', $code->id), chat: self::OWNER));
        self::assertStringContainsString('در «پلن‌ها» چیزی انتخاب نشده؛ دسته یا پلنی انتخاب کنید، یا «همه پلن‌ها».', $this->said()[0]);

        // Another field changed and saved: refused at the plans, the code as it was.
        $this->send($this->tap(Nav::to('dcf', 'ask', 2), chat: self::OWNER));
        $this->send($this->message('35', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'save'), chat: self::OWNER));
        self::assertStringContainsString(DiscountForm::NO_PLAN_CHOSEN, (string) $this->popup());
        self::assertSame(['10.00', [999], null], [$code->refresh()->value, $code->category_ids, $code->plan_ids]);
    }

    public function testNothingTickedInThePlansIsRefusedAndEveryPlanIsItsOwnButton(): void
    {
        $this->owner();
        $this->category(['name' => 'ماهانه']);
        $code = $this->code('TICK');
        $this->send($this->message('/admin', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'edit', $code->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'ask', 10), chat: self::OWNER));

        // Ticked and unticked: nothing chosen — refused, the question still asked, never taken for every plan.
        $this->send($this->tap(Nav::to('dcf', 'mt', 10, 0, 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'mt', 10, 0, 0), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'done', 10), chat: self::OWNER));
        self::assertSame(Marketing::REACH_NONE, $this->popup());
        self::assertStringContainsString('برای کدام دسته‌ها و پلن‌ها؟', $this->said()[0]);

        $this->send($this->tap(Nav::to('dcf', 'all', 10), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'done', 10), chat: self::OWNER));
        self::assertNull($this->popup());
        self::assertStringContainsString('پلن‌ها: <b>همه پلن‌ها</b>', $this->said()[0], 'the review: «همه پلن‌ها» chosen, at its own button');
    }

    public function testACategoryDeletedBeforeTheSaveIsMarkedOnThePlansAndLetGoThere(): void
    {
        $this->owner();
        $monthly = $this->category(['name' => 'ماهانه']);
        $plan = $this->plan(['name' => 'ویژه']);
        $code = $this->code('STALE');
        $this->send($this->message('/admin', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'edit', $code->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'ask', 10), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'mt', 10, 0, 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'mt', 10, 1, 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'done', 10), chat: self::OWNER));
        self::assertStringContainsString('🗂 ماهانه، ویژه', $this->said()[0]);

        // Deleted meanwhile (from the panel): said so on the review, and the panel's refusal of it marked on «پلن‌ها».
        $monthly->delete();
        $this->send($this->tap(Nav::to('dcf', 'sum'), chat: self::OWNER));
        self::assertStringContainsString('حذف‌شده، ویژه', $this->said()[0], 'not its key');
        $this->send($this->tap(Nav::to('dcf', 'save'), chat: self::OWNER));
        self::assertSame('پلن‌ها: یکی از دسته‌های انتخاب‌شده دیگر وجود ندارد.', $this->popup(), 'the categories\' refusal named by the field shown');
        self::assertStringContainsString('⚠️ پلن‌ها: <b>حذف‌شده، ویژه</b>', $this->said()[0], 'marked on «پلن‌ها»');
        self::assertStringContainsString('⚠️ پلن‌ها: یکی از دسته‌های انتخاب‌شده دیگر وجود ندارد.', $this->said()[0]);
        self::assertSame([null, null], [$code->refresh()->category_ids, $code->plan_ids], 'nothing saved');

        // «✔️ تایید» lets it go: the plan kept, the mark gone, the save through.
        $this->send($this->tap(Nav::to('dcf', 'ask', 10), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'done', 10), chat: self::OWNER));
        self::assertStringContainsString('پلن‌ها: <b>ویژه</b>', $this->said()[0]);
        self::assertStringNotContainsString('⚠️', $this->said()[0]);
        $this->send($this->tap(Nav::to('dcf', 'save'), chat: self::OWNER));
        self::assertSame([null, [$plan->id]], [$code->refresh()->category_ids, $code->plan_ids]);
    }

    public function testADraftLeftFromBefore0110KeepsItsPlans(): void
    {
        $this->owner();
        $plan = $this->plan(['name' => 'ویژه']);
        $code = $this->code('OLD');
        $this->send($this->message('/admin', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'edit', $code->id), chat: self::OWNER));
        // As 0.10 left it: the plans under `plan_ids` — one ticked, the code as saved for every plan.
        $this->oldDraft('dcf', ['plan_ids' => [$plan->id]], ['plan_ids' => null]);

        $this->send($this->tap(Nav::to('dcf', 'sum'), chat: self::OWNER));
        self::assertStringContainsString('پلن‌ها: <b>ویژه</b>', $this->said()[0], 'its plan, not every plan');
        $this->send($this->tap(Nav::to('dcf', 'save'), chat: self::OWNER));
        self::assertSame([null, [$plan->id]], [$code->refresh()->category_ids, $code->plan_ids], 'never widened');
    }

    public function testACodeIsSwitchedEditedAndDeleted(): void
    {
        $this->owner();
        $code = $this->code('YALDA');
        $this->send($this->message('/admin', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dc'), chat: self::OWNER));
        self::assertContains(Nav::to('dcv', 'show', $code->id), $this->windowButtons());

        $this->send($this->tap(Nav::to('dcv', 'show', $code->id), chat: self::OWNER));
        self::assertStringContainsString('YALDA', $this->said()[0]);
        $this->send($this->tap(Nav::to('dcv', 'off', $code->id), chat: self::OWNER));
        self::assertFalse($code->refresh()->enabled, 'switched off through the panel\'s route');

        $this->send($this->tap(Nav::to('dcf', 'edit', $code->id), chat: self::OWNER));
        self::assertStringContainsString('ویرایش کد', $this->said()[0]);
        $this->send($this->tap(Nav::to('dcf', 'ask', 2), chat: self::OWNER));
        $this->send($this->message('35', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'save'), chat: self::OWNER));
        self::assertSame('35.00', $code->refresh()->value);
        self::assertFalse($code->enabled, 'the rest of the form as it was');

        $this->send($this->tap(Nav::to('dcv', 'del', $code->id), chat: self::OWNER));
        self::assertContains(Nav::to('dcv', 'gone', $code->id), $this->windowButtons(), 'asked first');
        $this->send($this->tap(Nav::to('dcv', 'gone', $code->id), chat: self::OWNER));
        self::assertNull(DiscountCode::query()->find($code->id));
    }

    public function testAnEditStartsFromTheCodeAsThePanelHasItNow(): void
    {
        $this->owner();
        $code = $this->code('SPRING');
        $this->send($this->message('/admin', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dc'), chat: self::OWNER));
        // Changed on the panel after the list was read: renamed, capped, noted.
        $code->forceFill(['code' => 'SUMMER', 'max_uses' => 50, 'note' => 'از پنل'])->save();

        $this->send($this->tap(Nav::to('dcf', 'edit', $code->id), chat: self::OWNER));
        self::assertStringContainsString('SUMMER', $this->said()[0], 'the code read afresh, not the list\'s kept row');
        self::assertStringContainsString('از پنل', $this->said()[0]);
        self::assertStringContainsString('هنوز چیزی را عوض نکرده‌اید', $this->said()[0]);
        self::assertNotContains(Nav::to('dcf', 'save'), $this->windowButtons(), 'nothing changed: nothing to save');
        self::assertContains(Nav::to('dcv', 'show', $code->id), $this->windowButtons(), 'the way back instead');
        self::assertContains(Nav::to('dcf', 'pick', 'enabled', 1), $this->windowButtons(), 'the switch sets "off", the value its tap gives');
        $this->send($this->tap(Nav::to('dcf', 'pick', 15, 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'pick', 15, 1), chat: self::OWNER));
        self::assertContains(Nav::to('dcf', 'pick', 'enabled', 0), $this->windowButtons(), 'tapped twice: still off');
        self::assertStringContainsString('💾 ذخیره', json_encode($this->inlineKeyboard($this->buttonsCall()), JSON_UNESCAPED_UNICODE) ?: '', 'changed: the save offered');
        $this->send($this->tap(Nav::to('dcf', 'ask', 2), chat: self::OWNER));
        $this->send($this->message('15', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'save'), chat: self::OWNER));

        $code->refresh();
        self::assertSame(['SUMMER', '15.00', 50, 'از پنل', false], [$code->code, $code->value, $code->max_uses, $code->note, $code->enabled], 'the panel\'s changes kept');
    }

    public function testACodeOfDigitsAndAZeroAmountAreChangesToSave(): void
    {
        $this->owner();
        $code = $this->code('0100');
        $this->send($this->message('/admin', chat: self::OWNER));

        // Two codes of digits are one number («0100», «100»), yet not one code.
        $this->send($this->tap(Nav::to('dcf', 'edit', $code->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'ask', 0), chat: self::OWNER));
        $this->send($this->message('100', chat: self::OWNER));
        self::assertContains(Nav::to('dcf', 'save'), $this->windowButtons());
        $this->send($this->tap(Nav::to('dcf', 'save'), chat: self::OWNER));
        self::assertSame('100', $code->refresh()->code);

        // Zero typed where there was no amount: not the same as none.
        $this->send($this->tap(Nav::to('dcf', 'edit', $code->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'ask', 12), chat: self::OWNER));
        $this->send($this->message('0', chat: self::OWNER));
        self::assertContains(Nav::to('dcf', 'save'), $this->windowButtons());

        // Emptied again: as it was, nothing to save.
        $this->send($this->tap(Nav::to('dcf', 'clr', 12), chat: self::OWNER));
        self::assertNotContains(Nav::to('dcf', 'save'), $this->windowButtons());
    }

    public function testALongSearchIsCutOnAListNarrowedByState(): void
    {
        $this->owner();
        $this->send($this->message('/admin', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dc', 'f', 'state', 'off'), chat: self::OWNER));
        $this->send($this->tap(Nav::to('dc', 'search'), chat: self::OWNER));
        $this->send($this->message(str_repeat('الف', 100), chat: self::OWNER));

        self::assertStringContainsString('🔎 «الف', $this->lastSaid());
        self::assertStringNotContainsString(str_repeat('الف', 20), $this->lastSaid(), 'as every other list cuts it');
    }

    public function testTheCodesAreNarrowedByTheirStateAndACodeIsCopiedAtATap(): void
    {
        $this->owner();
        $on = $this->code('SPRING');
        $off = $this->code('WINTER');
        $off->forceFill(['enabled' => false])->save();
        $this->send($this->message('/admin', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dc'), chat: self::OWNER));
        self::assertStringContainsString('۲ کد', $this->said()[0]);
        self::assertContains(Nav::to('dc', 'f', 'state', 'off'), $this->windowButtons(), 'the state chips');

        $this->send($this->tap(Nav::to('dc', 'f', 'state', 'off'), chat: self::OWNER));
        self::assertStringContainsString('۱ کد · ⏸ غیرفعال', $this->said()[0]);
        self::assertContains(Nav::to('dcv', 'show', $off->id), $this->windowButtons());
        self::assertNotContains(Nav::to('dcv', 'show', $on->id), $this->windowButtons(), 'narrowed here: the panel\'s list has no state filter');
        self::assertStringContainsString('● ⏸ غیرفعال', json_encode($this->inlineKeyboard($this->buttonsCall()), JSON_UNESCAPED_UNICODE) ?: '', 'the chip in force marked');

        $this->send($this->tap(Nav::to('dc', 'f', 'state', 'active'), chat: self::OWNER));
        self::assertContains(Nav::to('dcv', 'show', $on->id), $this->windowButtons());
        self::assertNotContains(Nav::to('dcv', 'show', $off->id), $this->windowButtons());

        $this->send($this->tap(Nav::to('dcv', 'show', $on->id), chat: self::OWNER));
        self::assertStringContainsString('"copy_text":{"text":"SPRING"}', json_encode($this->inlineKeyboard($this->buttonsCall()), JSON_UNESCAPED_UNICODE) ?: '', 'the code copied at a tap');
    }

    public function testANarrowedListPastItsPagesSaysTheOldestCodesWereNotRead(): void
    {
        $this->owner();
        $now = now()->toDateTimeString();
        $rows = [];
        for ($i = 1; $i <= 1001; $i++) {
            // The oldest one off: on the 41st of the panel's pages, past the 40 a narrowed list reads.
            $rows[] = ['code' => 'BULK' . $i, 'type' => 'percent', 'value' => 10, 'enabled' => $i !== 1, 'created_at' => $now, 'updated_at' => $now];
        }
        DiscountCode::query()->insert($rows);
        $this->send($this->message('/admin', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dc'), chat: self::OWNER));
        self::assertStringContainsString('۱٬۰۰۱ کد', $this->said()[0]);

        $this->send($this->tap(Nav::to('dc', 'f', 'state', 'off'), chat: self::OWNER));
        self::assertStringContainsString('۰ کد · ⏸ غیرفعال', $this->said()[0]);
        self::assertStringContainsString('فقط ۱٬۰۰۰ کد تازه‌تر بررسی شد', $this->said()[0], 'the count is of the newest codes, said so');

        $this->send($this->tap(Nav::to('dc', 'f', 'state', '_'), chat: self::OWNER));
        self::assertStringNotContainsString('تازه‌تر بررسی شد', $this->said()[0], 'every code: the panel\'s own pages');
    }

    /** The codes orders' gifts made («هدیه همراه خرید») are left out of the shop's own unless asked for, each with whose it is. */
    public function testAGiftedCodeIsListedApartWithWhoseItIs(): void
    {
        $this->owner();
        $ali = $this->customer(['first_name' => 'علی', 'username' => 'ali_r']);
        $own = $this->code('SPRING');
        $this->send($this->tap(Nav::to('dc', 'f', 'gifted', '1'), chat: self::OWNER));
        self::assertStringContainsString('هنوز کدی هدیه داده نشده است.', $this->said()[0]);

        $bound = $this->discountCode('GIFT-ABC234', 20, ['gifted' => true, 'user_id' => $ali->id, 'max_uses' => 1]);
        $friend = $this->discountCode('GIFT-XYZ789', 10, ['gifted' => true, 'not_user_id' => $ali->id, 'max_uses' => 1, 'enabled' => false]);
        $this->send($this->tap(Nav::to('dc', 'f', 'gifted', '_'), chat: self::OWNER));
        self::assertContains(Nav::to('dcv', 'show', $own->id), $this->windowButtons());
        self::assertNotContains(Nav::to('dcv', 'show', $bound->id), $this->windowButtons(), 'the shop\'s own alone');

        $this->send($this->tap(Nav::to('dc', 'f', 'gifted', '1'), chat: self::OWNER));
        self::assertStringContainsString('۲ کد · 🎁 هدیه همراه خرید', Fmt::plain($this->said()[0]));
        self::assertNotContains(Nav::to('dcv', 'show', $own->id), $this->windowButtons());
        self::assertStringContainsString('GIFT-ABC234', $label = $this->buttonLabels($this->buttonsCall())[1]);
        self::assertStringEndsWith('· ۲۰٪ · علی', $label);
        $this->send($this->tap(Nav::to('dc', 'f', 'state', 'off'), chat: self::OWNER));
        self::assertStringContainsString('۱ کد · 🎁 هدیه همراه خرید · ⏸ غیرفعال', Fmt::plain($this->said()[0]), 'narrowed by its state, still the gifted');

        $this->send($this->tap(Nav::to('dcv', 'show', $friend->id), chat: self::OWNER));
        self::assertStringContainsString('صاحب کد: برای یک دوست، از طرف علی', Fmt::plain($this->said()[0]));
        self::assertContains(Nav::to('usv', 'show', $ali->id), $this->windowButtons(), 'to the customer');
        $this->send($this->tap(Nav::to('dcv', 'show', $bound->id), chat: self::OWNER));
        self::assertStringContainsString('صاحب کد: فقط برای علی', Fmt::plain($this->said()[0]));
        $this->send($this->tap(Nav::to('dcv', 'show', $own->id), chat: self::OWNER));
        self::assertStringNotContainsString('صاحب کد', $this->said()[0]);
    }

    public function testACodeAnOrderKeepsIsNotDeleted(): void
    {
        $this->owner();
        $code = $this->code('KEPT');
        $buyer = $this->customer(['telegram_id' => 7500]);
        $server = $this->fakeServer();
        $this->purchaseOrder($buyer, $this->plan(on: $server), $server, ['discount_code_id' => $code->id, 'status' => OrderStatus::Paid]);
        $this->send($this->message('/admin', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dc'), chat: self::OWNER));

        $this->send($this->tap(Nav::to('dcv', 'del', $code->id), chat: self::OWNER));

        self::assertStringContainsString('برای سابقه می‌ماند', (string) $this->popup());
        self::assertNotContains(Nav::to('dcv', 'gone', $code->id), $this->windowButtons());
        self::assertNotNull(DiscountCode::query()->find($code->id));
    }

    public function testTheSettingsCardSavesEachFieldWithItsGroup(): void
    {
        $this->owner();
        $this->send($this->message('/admin', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcs'), chat: self::OWNER));
        self::assertStringContainsString('تنظیمات تخفیف‌ها', $this->said()[0]);
        self::assertStringContainsString('سرویس دلخواه', $this->said()[0], 'the main shop\'s words');

        $this->send($this->tap(Nav::to('dcs', 'e', 0), chat: self::OWNER));
        $this->send($this->message('۳۰', chat: self::OWNER));
        self::assertSame(30, $this->service(DiscountSettings::class)->holdMinutes());

        $this->send($this->tap(Nav::to('dcs', 'e', 1), chat: self::OWNER));
        self::assertTrue($this->service(DiscountSettings::class)->agentsWithoutPerks());
        self::assertSame(30, $this->service(DiscountSettings::class)->holdMinutes(), 'the other group untouched');
    }

    public function testAShopsAdminHasTheMarketingAsTheOwnerDoes(): void
    {
        $this->customer(['telegram_id' => 7100, 'role' => UserRole::Admin]);
        $this->code('STAFF');

        $this->send($this->message('/admin', chat: 7100));
        self::assertContains(Nav::to('hm'), $this->windowButtons(), 'on the home');

        $this->send($this->tap(Nav::to('dc'), chat: 7100));
        self::assertStringNotContainsString('مدیریت فروشگاه', $this->said()[0], 'the codes, not the home');
        self::assertContains(Nav::to('dcf', 'new'), $this->windowButtons());
        $this->makeCode('yalda', fn(Update $update) => $this->send($update), 7100);
        $made = DiscountCode::query()->where('code', 'YALDA')->sole();
        self::assertSame(['20.00', true], [$made->value, $made->enabled]);
        $this->send($this->tap(Nav::to('dcv', 'gone', $made->id), chat: 7100));
        self::assertFalse(DiscountCode::query()->whereKey($made->id)->exists());
    }

    public function testAnAgentManagesTheirOwnShopsCodes(): void
    {
        $ours = $this->code('SPRING');
        $bot = $this->agentBot();
        $send = fn(Update $update) => $this->sendTo($bot, $update);
        $send($this->message('/admin', chat: self::AGENT_TELEGRAM_ID));
        $this->makeCode('spring', $send, self::AGENT_TELEGRAM_ID);
        $theirs = DiscountCode::query()->withoutGlobalScopes()->where('bot_id', $bot->id)->sole();
        self::assertSame(['SPRING', '20.00'], [$theirs->code, $theirs->value], 'the main shop\'s code of the same name is no obstacle');

        $send($this->tap(Nav::to('dc'), chat: self::AGENT_TELEGRAM_ID));
        self::assertContains(Nav::to('dcv', 'show', $theirs->id), $this->windowButtons());
        self::assertNotContains(Nav::to('dcv', 'show', $ours->id), $this->windowButtons(), 'the main shop\'s is not theirs to see');
        $send($this->tap(Nav::to('dcf', 'edit', $ours->id), chat: self::AGENT_TELEGRAM_ID));
        self::assertStringNotContainsString('SPRING', $this->lastSaid(), 'nor to edit');

        $send($this->tap(Nav::to('dcs'), chat: self::AGENT_TELEGRAM_ID));
        self::assertStringContainsString('تنظیمات تخفیف‌ها', $this->said()[0]);
        self::assertStringNotContainsString('سرویس دلخواه', $this->said()[0], 'an agent\'s shop has no custom builder');
    }

    /** What is typed for a percent, an amount or a day is what it says, or is asked again: nothing kept of a refused one. */
    public function testAnAnswerThatIsNoPercentAmountOrDayIsAskedAgain(): void
    {
        $this->owner();
        $code = $this->code('SPRING');
        foreach ([
            'percent' => ['چند درصد کم شود؟', ['0', '۱۰۱', '-5', '۱٬۵', '۱۲٫۵', '1e1']],
            'max_discount' => ['تخفیف تا چه مبلغی باشد؟', ['۱٬۵', '۵۰،۰۰', '-5000', '1e3', '۵۰ دلار']],
            // Esfand's 30th in a common year, a 31st the month has not, an hour past the day's, a Gregorian day, words.
            'ends_at' => ['تا کی کار کند؟', ['۱۴۰۵/۱۲/۳۰', '1406/07/31', '1406/01/15 24', '2027/03/20', 'فردا', '۱۵']],
        ] as $field => [$question, $answers]) {
            Carbon::setTestNow(now()->addMinute());
            $this->tapAs(Nav::to('dcf', 'edit', $code->id));
            $this->tapAs(Nav::to('dcf', 'ask', $field));
            foreach ($answers as $typed) {
                $this->sayAs($typed);
                self::assertStringContainsString($question, $this->lastSaid(), "{$field} «{$typed}»: asked again");
                self::assertStringContainsString('⚠️', $this->lastSaid(), "{$field} «{$typed}»");
            }
        }

        // A day copied with its direction marks is that day; an end before the start is the panel's refusal.
        $this->sayAs("\u{200F}۱۴۰۶/۰۱/۱۵ ۱۸\u{200E}");
        self::assertStringContainsString('۱۵ فروردین ۱۴۰۶، ۱۸:۰۰', $this->lastSaid());
        $this->tapAs(Nav::to('dcf', 'ask', 'starts_at'));
        $this->sayAs('1406/01/16');
        $this->tapAs(Nav::to('dcf', 'save'));
        self::assertStringContainsString('زمان پایان باید بعد از زمان شروع باشد', (string) $this->popup());
        $code->refresh();
        self::assertSame(['10.00', null, null, null], [$code->value, $code->max_discount, $code->starts_at, $code->ends_at], 'nothing saved');
    }

    public function testAJalaliDayIsReadAsTheShopsMoment(): void
    {
        self::assertSame('2026-10-12T00:00', Moment::parse('1405/07/20', 0));
        self::assertSame('2026-10-12T18:30', Moment::parse('۱۴۰۵/۰۷/۲۰ ساعت ۱۸:۳۰', 0));
        self::assertSame('2025-03-20T23:00', Moment::parse('1403/12/30', 23), 'a leap year\'s last day');
        self::assertNull(Moment::parse('1404/12/30', 0), 'not in a common year');
        self::assertNull(Moment::parse('1405/13/01', 0));
        self::assertNull(Moment::parse('فردا', 0));
        self::assertNull(Moment::parse('2027/03/20', 0), 'a Gregorian day, never the Jalali year 2027');
        self::assertSame('2026-10-12T18:00', Moment::parse("\u{2068}۱۴۰۵/۰۷/۲۰\u{2069} ۱۸", 0), 'the direction marks a day is copied with are no part of it');
    }

    public function testAQuickEndAndAnExampleAreCountedOnTheShopsClock(): void
    {
        // 00:50 on 2 June in Tehran, where UTC is still on the 1st: a day more, and an hour whole at half past UTC's.
        Carbon::setTestNow('2030-06-01 21:20:00');
        self::assertSame('2030-06-09T01:00', Moment::inDays(7), 'the next whole hour');
        self::assertSame('۱۴۰۹/۰۳/۱۹ ۱۸', Moment::example(), 'a week from now');

        Carbon::setTestNow('2030-06-01 21:30:00');
        self::assertSame('2030-06-03T01:00', Moment::inDays(1), 'an hour whole already');
    }

    public function testAFieldsButtonForAWayTheFieldDoesNotTakeChangesNothing(): void
    {
        $this->owner();
        $this->send($this->message('/admin', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'new'), chat: self::OWNER));
        $this->send($this->message('nowruz', chat: self::OWNER));
        $this->send($this->tap(Nav::to('dcf', 'sum'), chat: self::OWNER));

        // Forged, or of an older window: the code emptied though it may not be, «همه» on a field of no ticks, a choice put
        // into the kinds' ticks, a field's button that names no field.
        foreach ([Nav::to('dcf', 'clr', 0), Nav::to('dcf', 'all', 0), Nav::to('dcf', 'pick', 5, 0), Nav::to('dcf', 'clr')] as $tap) {
            $this->send($this->tap($tap, chat: self::OWNER));
            self::assertStringContainsString('<code>NOWRUZ</code>', $this->said()[0], "{$tap}: the code kept");
            $draft = (TelegramSession::of(self::OWNER) ?? self::fail('no chat'))->data[Admin::FACT]['screens']['dcf']['draft'] ?? self::fail('no form open');
            self::assertSame(['NOWRUZ', null], [$draft['code'] ?? null, array_key_exists('order_types', $draft) ? $draft['order_types'] : 'missing'], "{$tap}: the draft as it was");
        }
    }

    public function testACodesButtonNamingNoCodeOpensTheListWithoutReadingEveryCode(): void
    {
        $this->owner();
        foreach (range(1, 60) as $n) {
            $this->code('BULK' . $n);
        }
        $this->send($this->message('/admin', chat: self::OWNER));
        $codeQueries = function (string $tap): int {
            $this->db()->flushQueryLog();
            $this->send($this->tap($tap, chat: self::OWNER));

            return count(array_filter($this->db()->getQueryLog(), static fn(array $query): bool => str_contains((string) $query['query'], 'discount_codes')));
        };
        $this->db()->enableQueryLog();
        try {
            $list = $codeQueries(Nav::to('dc'));
            $forged = $codeQueries(Nav::to('dcv'));
        } finally {
            $this->db()->disableQueryLog();
            $this->db()->flushQueryLog();
        }

        self::assertStringContainsString(Marketing::DISCOUNTS, $this->said()[0], 'the list opens');
        self::assertSame($list, $forged, 'no code is looked for page after page: the list\'s own reads alone');
    }

    /**
     * A code of 20% made in the form by whoever's chat it is: its name, its kind and its percent, then saved.
     *
     * @param \Closure(Update): mixed $send
     */
    private function makeCode(string $text, \Closure $send, int $chat): void
    {
        $send($this->tap(Nav::to('dcf', 'new'), chat: $chat));
        $send($this->message($text, chat: $chat));
        $send($this->tap(Nav::to('dcf', 'pick', 'type', 0), chat: $chat));
        $send($this->message('۲۰', chat: $chat));
        $send($this->tap(Nav::to('dcf', 'save'), chat: $chat));
    }

    private function code(string $text): DiscountCode
    {
        return $this->service(DiscountCodes::class)->create(['code' => $text, 'type' => 'percent', 'value' => 10, 'first_purchase_only' => false, 'enabled' => true]);
    }

    /**
     * The open form's draft (and the row it was opened from) as a version before 0.11.0 kept them: no `plans`, these keys
     * instead.
     *
     * @param array<string, mixed> $draft
     * @param array<string, mixed> $was
     */
    private function oldDraft(string $screen, array $draft, array $was): void
    {
        $session = TelegramSession::of(self::OWNER) ?? self::fail('no chat');
        $data = $session->data ?? [];
        $state = $data[Admin::FACT]['screens'][$screen] ?? self::fail('no form open');
        foreach (['draft' => $draft, 'was' => $was] as $key => $old) {
            unset($state[$key]['plans']);
            $state[$key] = $old + $state[$key];
        }
        $data[Admin::FACT]['screens'][$screen] = $state;
        $session->forceFill(['data' => $data])->save();
    }
}
