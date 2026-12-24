<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Discounts\Models\LoyaltyTier;
use App\Modules\Discounts\Models\Sale;
use App\Modules\Rewards\Models\CashbackRule;
use App\Modules\Rewards\Services\CashbackSettings;
use App\Modules\Telegram\Admin\Sections\Marketing\Words as Marketing;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Models\TelegramSession;
use Tests\BotTestCase;

/**
 * «🔥 فروش ویژه», «🏅 سطوح وفاداری» and «💸 کش‌بک» in the bot's management (Sections\Marketing): each made as a wizard and
 * saved once through the panel's route, switched, edited and deleted from its own screen, and the cashback switch.
 */
final class MarketingProgramsTest extends BotTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
        $this->send($this->message('/admin', chat: self::OWNER));
    }

    public function testASaleIsMadeForOnePlanSwitchedAndDeleted(): void
    {
        $plan = $this->plan(['name' => 'یک ماهه']);
        $this->tapAs(Nav::to('sl'));
        self::assertStringContainsString('هنوز فروش ویژه‌ای نساخته‌اید', $this->said()[0]);
        self::assertStringContainsString('<blockquote expandable>❔ فروش ویژه درصدی', $this->said()[0], 'the panel\'s ⓘ folded under the list');
        $this->tapAs(Nav::to('sl', 'info'));
        self::assertStringContainsString('هنوز فروش ویژه‌ای نساخته‌اید', $this->said()[0], 'an older window\'s «❔ راهنما»: the list, its help in it');

        $this->tapAs(Nav::to('slf', 'new'));
        $this->send($this->message('فروش ویژه نوروز', chat: self::OWNER));
        self::assertStringContainsString('چند درصد از قیمت کم شود؟', $this->said()[0]);
        self::assertStringContainsString('گام ۲ از ۶', $this->said()[0]);
        $this->tapAs(Nav::to('slf', 'q', 1, 1));
        $this->tapAs(Nav::to('slf', 'done', 2));
        self::assertStringContainsString('پلن‌ها', $this->said()[0]);
        self::assertStringContainsString('یک ماهه', json_encode($this->inlineKeyboard($this->buttonsCall()), JSON_UNESCAPED_UNICODE) ?: '');
        $this->tapAs(Nav::to('slf', 'mt', 3, 0));
        $this->tapAs(Nav::to('slf', 'done', 3));
        $this->tapAs(Nav::to('slf', 'skip', 4));
        $this->tapAs(Nav::to('slf', 'q', 5, 1));
        self::assertStringContainsString('افزودن فروش ویژه', $this->said()[0], 'the review');

        self::assertContains(Nav::to('slf', 'pick', 'enabled', 1), $this->windowButtons(), 'the switch sets "off"');
        $this->tapAs(Nav::to('slf', 'save'));
        $sale = Sale::query()->sole();
        self::assertSame(['فروش ویژه نوروز', 20, null, [$plan->id], true], [$sale->name, $sale->percent, $sale->order_types, $sale->plan_ids, $sale->enabled]);
        self::assertNotNull($sale->ends_at);

        $this->tapAs(Nav::to('slv', 'off', $sale->id));
        self::assertFalse($sale->refresh()->enabled);
        $this->tapAs(Nav::to('slv', 'del', $sale->id));
        self::assertStringContainsString('تخفیفشان را همان‌طور نگه می‌دارند', $this->said()[0]);
        $this->tapAs(Nav::to('slv', 'gone', $sale->id));
        self::assertSame(0, Sale::query()->count());
        self::assertContains(Nav::to('slf', 'new'), $this->windowButtons(), 'the list again');
    }

    public function testASaleIsMadeForACategoryAndAPlanFromOneList(): void
    {
        $monthly = $this->category(['name' => 'ماهانه']);
        $plan = $this->plan(['name' => 'یک ماهه']);

        $this->tapAs(Nav::to('slf', 'new'));
        $this->send($this->message('فروش ماهانه', chat: self::OWNER));
        $this->tapAs(Nav::to('slf', 'q', 1, 1));
        $this->tapAs(Nav::to('slf', 'done', 2));
        self::assertStringContainsString('روی کدام دسته‌ها و پلن‌ها باشد؟', $this->said()[0]);
        self::assertMatchesRegularExpression('/🗂 ماهانه.*یک ماهه/u', json_encode($this->inlineKeyboard($this->buttonsCall()), JSON_UNESCAPED_UNICODE) ?: '', 'the categories first, then the plans');
        $this->tapAs(Nav::to('slf', 'mt', 3, 0));
        $this->tapAs(Nav::to('slf', 'mt', 3, 1));
        $this->tapAs(Nav::to('slf', 'done', 3));
        $this->tapAs(Nav::to('slf', 'skip', 4));
        $this->tapAs(Nav::to('slf', 'skip', 5));
        $this->tapAs(Nav::to('slf', 'save'));

        $sale = Sale::query()->sole();
        self::assertSame([[$monthly->id], [$plan->id]], [$sale->category_ids, $sale->plan_ids]);
        $this->tapAs(Nav::to('slv', 'show', $sale->id));
        self::assertStringContainsString('دسته «ماهانه» و پلن «یک ماهه»', $this->said()[0]);
    }

    public function testASalesPlansWithNothingTickedAreRefusedOnTheWayThrough(): void
    {
        $plan = $this->plan(['name' => 'یک ماهه']);

        $this->tapAs(Nav::to('slf', 'new'));
        $this->send($this->message('فروش آزمایشی', chat: self::OWNER));
        $this->tapAs(Nav::to('slf', 'q', 1, 1));
        $this->tapAs(Nav::to('slf', 'done', 2));
        $this->tapAs(Nav::to('slf', 'mt', 3, 0, 1));
        $this->tapAs(Nav::to('slf', 'mt', 3, 0, 0));
        $this->tapAs(Nav::to('slf', 'done', 3));
        self::assertSame(Marketing::REACH_NONE, $this->popup(), 'nothing ticked: refused');
        self::assertStringContainsString('روی کدام دسته‌ها و پلن‌ها باشد؟', $this->said()[0], 'the same step');

        $this->tapAs(Nav::to('slf', 'all', 3));
        $this->tapAs(Nav::to('slf', 'done', 3));
        self::assertStringContainsString('از کی شروع شود؟', $this->said()[0], '«همه پلن‌ها»: on to the next');
        $this->tapAs(Nav::to('slf', 'skip', 4));
        $this->tapAs(Nav::to('slf', 'skip', 5));
        $this->tapAs(Nav::to('slf', 'save'));
        $sale = Sale::query()->sole();
        self::assertSame([null, null], [$sale->category_ids, $sale->plan_ids], 'every plan');

        // A draft as 0.10 left it — its plans under `plan_ids` — keeps them, never every plan.
        $this->tapAs(Nav::to('slf', 'edit', $sale->id));
        $session = TelegramSession::of(self::OWNER) ?? self::fail('no chat');
        $data = $session->data ?? [];
        $draft = $data[Admin::FACT]['screens']['slf']['draft'] ?? self::fail('no form open');
        unset($draft['plans']);
        $data[Admin::FACT]['screens']['slf']['draft'] = ['plan_ids' => [$plan->id]] + $draft;
        $session->forceFill(['data' => $data])->save();
        $this->tapAs(Nav::to('slf', 'sum'));
        self::assertStringContainsString('پلن‌ها: <b>یک ماهه</b>', $this->said()[0]);
        $this->tapAs(Nav::to('slf', 'save'));
        self::assertSame([null, [$plan->id]], [$sale->refresh()->category_ids, $sale->plan_ids]);
    }

    public function testALoyaltyTierIsAddedEditedAndDeleted(): void
    {
        $this->tapAs(Nav::to('ly'));
        self::assertStringContainsString('هنوز سطحی تعریف نشده است', $this->said()[0]);

        $this->tapAs(Nav::to('lyf', 'new'));
        $this->send($this->message('طلایی', chat: self::OWNER));
        $this->send($this->message('۵۰۰ هزار تومان', chat: self::OWNER));
        $this->send($this->message('۵', chat: self::OWNER));
        $this->tapAs(Nav::to('lyf', 'q', 3, 0));
        $this->tapAs(Nav::to('lyf', 'save'));
        $tier = LoyaltyTier::query()->sole();
        self::assertSame(['طلایی', '500000.00', 5, 0], [$tier->name, $tier->min_spent, $tier->discount_percent, $tier->cashback_percent]);
        self::assertStringContainsString('از ۵۰۰٬۰۰۰ تومان', $this->said()[0]);

        $this->tapAs(Nav::to('lyf', 'edit', $tier->id));
        $this->tapAs(Nav::to('lyf', 'ask', 3));
        $this->send($this->message('۲', chat: self::OWNER));
        $this->tapAs(Nav::to('lyf', 'save'));
        self::assertSame(2, $tier->refresh()->cashback_percent);

        $this->tapAs(Nav::to('lyv', 'del', $tier->id));
        self::assertStringContainsString('هیچ مشتری‌ای روی این سطح نیست', $this->said()[0]);
        $this->tapAs(Nav::to('lyv', 'gone', $tier->id));
        self::assertSame(0, LoyaltyTier::query()->count());
    }

    public function testACashbackRuleNeedsAKindAndTakesAGroup(): void
    {
        $group = $this->customerGroup('VIP');
        $this->tapAs(Nav::to('cb'));
        self::assertStringContainsString('کش‌بک: ⏸ خاموش', $this->said()[0]);

        $this->tapAs(Nav::to('cbf', 'new'));
        $this->send($this->message('۱۰', chat: self::OWNER));
        self::assertStringContainsString('✅ خرید', json_encode($this->inlineKeyboard($this->buttonsCall()), JSON_UNESCAPED_UNICODE) ?: '', 'purchases and renewals to start with');
        $this->tapAs(Nav::to('cbf', 'mt', 1, 0));
        $this->tapAs(Nav::to('cbf', 'mt', 1, 1));
        $this->tapAs(Nav::to('cbf', 'done', 1));
        self::assertSame('دست‌کم یکی را انتخاب کنید.', $this->popup(), 'no kind: asked again');
        $this->tapAs(Nav::to('cbf', 'mt', 1, 2));
        $this->tapAs(Nav::to('cbf', 'done', 1));
        self::assertStringContainsString('VIP', json_encode($this->inlineKeyboard($this->buttonsCall()), JSON_UNESCAPED_UNICODE) ?: '');
        $this->tapAs(Nav::to('cbf', 'pick', 2, 1));
        $this->tapAs(Nav::to('cbf', 'pick', 3, 0));
        $this->tapAs(Nav::to('cbf', 'save'));

        $rule = CashbackRule::query()->sole();
        self::assertSame([10, ['extra_traffic'], $group->id, null, true], [$rule->percent, $rule->order_types, $rule->customer_group_id, $rule->payment_method_id, $rule->enabled]);
        $this->tapAs(Nav::to('cbv', 'off', $rule->id));
        self::assertFalse($rule->refresh()->enabled);

        // The card once opened from an older window's «🤖 تنظیمات ربات»: turned on from the list, its way back is the list.
        $this->tapAs(Nav::to('cbs', 'show', 'from.bs'));
        $this->tapAs(Nav::to('cb'));
        self::assertContains(Nav::to('cbs'), $this->windowButtons(), 'its settings card, from its own list');
        self::assertContains(Nav::to('cbs', 'on'), $this->windowButtons(), 'off: turned on at a tap, through its card');
        $this->tapAs(Nav::to('cbs', 'on'));
        self::assertTrue($this->service(CashbackSettings::class)->enabled());
        self::assertStringContainsString('تنظیمات کش‌بک', $this->said()[0], 'the card it was saved on');
        self::assertContains(Nav::to('cb'), $this->windowButtons(), 'its way back: the list it was turned on from');
        self::assertNotContains(Nav::to('bs'), $this->windowButtons());
        $this->tapAs(Nav::to('cb'));
        self::assertNotContains(Nav::to('cbs', 'on'), $this->windowButtons(), 'on: no turn-on button');
        self::assertStringContainsString('کش‌بک: 🟢 روشن', $this->said()[0]);
        $this->tapAs(Nav::to('cbs', 'on'));
        self::assertTrue($this->service(CashbackSettings::class)->enabled(), 'a second tap changes nothing');
    }

    /** Every list of discounts and rewards is its shop's own: an agent's made-up button switches off and deletes nothing of the main shop's. */
    public function testAnAgentReachesNoDiscountNorRewardOfTheMainShop(): void
    {
        $code = $this->discountCode();
        $sale = $this->sale();
        $tier = $this->loyaltyTier();
        $rule = $this->cashbackRule();
        $slice = $this->wheelPrize();
        $gift = $this->giftCode();
        $bot = $this->agentBot();

        foreach (['dcv' => $code, 'slv' => $sale, 'lyv' => $tier, 'cbv' => $rule, 'whv' => $slice, 'gcv' => $gift] as $screen => $row) {
            foreach (['off', 'del', 'gone'] as $action) {
                $this->sendTo($bot, $this->tap(Nav::to($screen, $action, $row->id), chat: self::AGENT_TELEGRAM_ID));
                self::assertNotContains(Nav::to($screen, 'gone', $row->id), $this->offered(), "{$screen} {$action}: not even asked");
            }
            $kept = $row->newQuery()->find($row->id);
            self::assertNotNull($kept, "{$screen}: not deleted");
        }
        self::assertSame([true, true, true, true], [$code->refresh()->enabled, $sale->refresh()->enabled, $rule->refresh()->enabled, $slice->refresh()->enabled], 'nor switched off');
    }
}
