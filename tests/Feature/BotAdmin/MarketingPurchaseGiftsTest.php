<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Enums\GiftVoid;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\GiftItem;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Telegram\Admin\Sections\Marketing\PurchaseGifts\Gifts;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Users\Enums\UserRole;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Support\GiftRows;

/**
 * «🎁 هدیه همراه خرید» in the bot's management (Sections\Marketing\PurchaseGifts): an offer made step by step — its gifts
 * each on a screen of its own, every kind and way of giving —, the ready starts, what is refused said where it is put
 * right, one gift of a saved offer changed with the others kept as they are, the offer switched and deleted, the report
 * and the gifts given; for the shop's admins, and an agent in their own shop, as for the owner.
 */
final class MarketingPurchaseGiftsTest extends BotTestCase
{
    use GiftRows;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->withoutQr();
    }

    public function testTheOwnerMakesAnOfferStepByStep(): void
    {
        $this->owner();
        $plan = $this->plan(['name' => 'یک‌ماهه', 'price' => '100000.00']);
        $this->tapped('hm');
        self::assertContains(Nav::to('go'), $this->windowButtons(), 'the marketing menu leads to the gifts');
        $this->tapped('go');
        self::assertStringContainsString('🎁 هدیه همراه خرید', $this->said()[0]);

        $this->tapped('gof', 'new');
        self::assertStringContainsString('✍️ اسم این هدیه چه باشد؟', $this->said()[0]);
        self::assertStringContainsString('گام ۱ از ۷', $this->said()[0]);
        $this->typed('هدیه نوروز');
        self::assertStringContainsString('هدیه‌ها چطور داده شوند؟', $this->lastSaid());
        self::assertStringContainsString('جعبه شانس: هنگام تحویل یکی به قرعه می‌آید', $this->lastSaid(), 'each way said');
        $this->tapped('gof', 'pick', 1, 0);
        self::assertStringContainsString('چه هدیه‌ای بدهد؟', $this->said()[0]);

        $this->tapped('gof', 'done', 2);
        self::assertStringContainsString('دست‌کم یک هدیه اضافه کنید.', (string) $this->popup(), 'none added: the step stays');
        self::assertStringContainsString('چه هدیه‌ای بدهد؟', $this->said()[0]);

        // The first gift: five days, typed out of range once.
        $this->tapped('goif', 'new', 0);
        self::assertStringContainsString('چه چیزی هدیه بدهد؟', $this->said()[0]);
        self::assertStringContainsString('هدیه همراه خرید › هدیه نوروز › افزودن هدیه', $this->said()[0], 'asked from inside the offer');
        $this->tapped('goif', 'pick', 0, 0);
        self::assertStringContainsString('چند روز اضافه بدهد؟', $this->said()[0]);
        $this->typed('۴۰۰');
        self::assertStringContainsString('عددی بین ۱ تا ۳۶۵', $this->lastSaid());
        $this->typed('۵');
        self::assertStringContainsString('همه را یک بار ببینید', $this->lastSaid());
        self::assertStringNotContainsString('وزن', $this->lastSaid(), 'no weight outside a lucky box');
        $this->tapped('goif', 'save');
        self::assertStringContainsString('چه هدیه‌ای بدهد؟', $this->said()[0], 'back on the offer\'s own step');
        self::assertStringContainsString('گام ۳ از ۷', $this->said()[0], 'the walk goes on where it was');
        self::assertStringContainsString('۱. ۵ روز زمان اضافه', $this->said()[0]);
        self::assertContains(Nav::to('goi', 'show', 0, 'n1'), $this->windowButtons());

        // The second: ten percent of what is paid, at most fifty thousand.
        $this->tapped('goif', 'new', 0);
        $this->pick('goif', 0, GiftKind::Wallet->value);
        $this->pick('goif', 6, 'percent');
        $this->typed('10');
        self::assertStringContainsString('حداکثر چه مبلغی؟', $this->lastSaid());
        self::assertStringContainsString('رد شدن یعنی بدون سقف.', $this->lastSaid());
        $this->typed('500');
        self::assertStringContainsString('مبلغ باید بین ۱٬۰۰۰ تومان تا', $this->lastSaid(), 'its range said at the step');
        $this->typed('50000');
        self::assertStringContainsString('از هر ۱۰۰٬۰۰۰ تومان پرداختی، ۱۰٬۰۰۰ تومان', $this->lastSaid(), 'a percent by an example');
        self::assertContains('✔️ افزودن', $this->buttonLabels($this->buttonsCall()));
        $this->tapped('goif', 'save');
        self::assertStringContainsString('۲. شارژ کیف پول به اندازه ۱۰٪ مبلغ پرداختی، تا ۵۰٬۰۰۰ تومان', $this->said()[0]);

        $this->tapped('gof', 'done', 2);
        self::assertStringContainsString('با کدام دسته‌ها و پلن‌ها بیاید؟', $this->said()[0]);
        $this->tapped('gof', 'mt', 3, 0, 1, self::mark('p' . $plan->id));
        $this->tapped('gof', 'done', 3);
        self::assertStringContainsString('چه وقت داده شود؟', $this->said()[0]);
        $this->pick('gof', 4, 'both');
        self::assertStringContainsString('فقط برای تمدید زودهنگام باشد؟', $this->said()[0], 'asked of a renewal alone');
        $this->tapped('gof', 'q', 5, 0);
        $this->tapped('gof', 'skip', 6);
        $this->tapped('gof', 'skip', 7);

        $review = $this->said()[0];
        self::assertStringContainsString('مشتری کنار پلن می‌خواند: <b>هدیه نوروز: ۵ روز زمان اضافه و شارژ کیف پول به اندازه ۱۰٪ مبلغ پرداختی، تا ۵۰٬۰۰۰ تومان</b>', $review);
        self::assertStringContainsString('با خرید و تمدید سرویس', $review);
        self::assertStringContainsString('هر بار که بخرد', $review, 'the caps are set from here');
        self::assertSame(0, GiftOffer::query()->count(), 'nothing saved before «ساختن»');

        $this->tapped('gof', 'save');
        $offer = GiftOffer::query()->with('items')->sole();
        self::assertSame(['هدیه نوروز', GiftMode::All, true, true, false, 3, [$plan->id], null, true], [$offer->name, $offer->mode, $offer->on_purchase, $offer->on_renewal, $offer->first_purchase_only, $offer->early_days, $offer->plan_ids, $offer->category_ids, $offer->enabled]);
        self::assertSame([['days', '5.00', false, null], ['wallet', '10.00', true, '50000.00']], array_values($offer->items->map(static fn(GiftItem $item): array => [$item->kind->value, $item->amount, $item->percent, $item->max_amount])->all()));
        self::assertStringContainsString('✅ هدیه ساخته شد', (string) $this->popup());
        self::assertContains(Nav::to('gov', 'off', $offer->id), $this->windowButtons(), 'the offer\'s own screen');
        self::assertStringContainsString('خرید و تمدید زودهنگام، با دست‌کم ۳ روز مانده', $this->said()[0]);
    }

    /** Every kind, each with only its own fields, saved as the panel's form sends it. */
    public function testEveryKindOfGiftIsMadeWithItsOwnFields(): void
    {
        $this->owner();
        $prize = $this->plan(['name' => 'هدیه یک‌هفته‌ای', 'is_active' => false]);
        $usage = $this->plan(['name' => 'مصرفی', 'billing' => 'usage', 'price' => '0', 'usage_price' => '1000', 'traffic_gb' => 0]);
        $offer = $this->giftOfferRow('همه جور', [['kind' => GiftKind::Days, 'amount' => '5']]);
        $id = $offer->id;

        $this->tapped('goif', 'new', $id);
        $this->pick('goif', 0, 'traffic');
        $this->pick('goif', 2, 'fixed');
        $this->typed('2.5 گیگ');
        $this->tapped('goif', 'save');
        self::assertStringContainsString('هدیه اضافه شد', (string) $this->popup());
        self::assertStringContainsString('۲. ۲٫۵ گیگابایت حجم اضافه', $this->said()[0], 'saved at once: the offer\'s own screen');

        $this->tapped('goif', 'new', $id);
        $this->pick('goif', 0, 'traffic');
        $this->pick('goif', 2, 'percent');
        $this->tapped('goif', 'q', 4, 1);
        $this->tapped('goif', 'save');

        $this->tapped('goif', 'new', $id);
        $this->pick('goif', 0, 'devices');
        $this->typed('2');
        $this->tapped('goif', 'save');

        $this->tapped('goif', 'new', $id);
        $this->pick('goif', 0, 'wallet');
        $this->pick('goif', 6, 'fixed');
        $this->typed('20 هزار تومان');
        $this->tapped('goif', 'save');

        $this->tapped('goif', 'new', $id);
        $this->pick('goif', 0, 'service');
        self::assertStringContainsString('سرویس رایگان از کدام پلن؟', $this->said()[0]);
        self::assertContains('هدیه یک‌هفته‌ای (غیرفعال؛ فقط برای هدیه)', $this->buttonLabels($this->buttonsCall()));
        self::assertNotContains('مصرفی', $this->buttonLabels($this->buttonsCall()), 'never a plan paid as it is used: ' . $usage->id);
        $this->pick('goif', 10, $prize->id);
        $this->tapped('goif', 'save');

        $this->tapped('goif', 'new', $id);
        $this->pick('goif', 0, 'code');
        $this->pick('goif', 11, 'percent');
        $this->typed('30');
        $this->tapped('goif', 'skip', 13);
        self::assertStringContainsString('کد چند روز اعتبار داشته باشد؟', $this->said()[0]);
        $this->tapped('goif', 'q', 15, 0);
        $this->pick('goif', 16, 'friend');
        $this->tapped('goif', 'save');

        $this->tapped('goif', 'new', $id);
        $this->pick('goif', 0, 'code');
        $this->pick('goif', 11, 'fixed');
        $this->typed('15000');
        $this->tapped('goif', 'skip', 15);
        $this->pick('goif', 16, 'self');
        $this->tapped('goif', 'save');

        self::assertSame([
            ['days', '5.00', false, null, null, null, false],
            ['traffic', '2.50', false, null, null, null, false],
            ['traffic', '20.00', true, null, null, null, false],
            ['devices', '2.00', false, null, null, null, false],
            ['wallet', '20000.00', false, null, null, null, false],
            ['service', null, false, null, $prize->id, null, false],
            ['code', '30.00', true, null, null, 7, true],
            ['code', '15000.00', false, null, null, 30, false],
        ], array_values(GiftItem::query()->where('gift_offer_id', $id)->orderBy('sort')->get()->map(static fn(GiftItem $item): array => [$item->kind->value, $item->amount, $item->percent, $item->max_amount, $item->plan_id, $item->code_days, $item->code_for_friend])->all()));
        self::assertSame($offer->items->sole()->id, GiftItem::query()->where('gift_offer_id', $id)->orderBy('sort')->value('id'), 'the first is the one it was');
    }

    public function testAChoiceAndABoxNeedTwoGiftsAndABoxSaysEachChance(): void
    {
        $this->owner();
        $this->tapped('gof', 'new');
        $this->typed('جعبه');
        $this->pick('gof', 1, 'random');
        $this->tapped('goif', 'new', 0);
        $this->pick('goif', 0, 'days');
        $this->typed('3');
        self::assertStringContainsString('وزن این هدیه در قرعه چقدر باشد؟', $this->lastSaid());
        $this->typed('3');
        $this->tapped('goif', 'save');
        self::assertStringContainsString('شانس ۱۰۰٪', $this->said()[0]);
        $this->tapped('gof', 'done', 2);
        self::assertStringContainsString('برای «جعبه شانس» دست‌کم ۲ هدیه لازم است.', (string) $this->popup());

        $this->tapped('goif', 'new', 0);
        $this->pick('goif', 0, 'devices');
        $this->typed('1');
        self::assertStringContainsString('وزن بقیه هدیه‌ها روی هم ۳ است.', $this->lastSaid());
        self::assertContains('۱ · شانس ۲۵٪', $this->buttonLabels($this->buttonsCall()), 'what each weight comes to');
        $this->typed('1');
        self::assertStringContainsString('۱ · شانس ۲۵٪', $this->lastSaid());
        $this->tapped('goif', 'save');
        self::assertStringContainsString('۱. ۳ روز زمان اضافه · شانس ۷۵٪', $this->said()[0]);
        self::assertStringContainsString('۲. ۱ کاربر اضافه · شانس ۲۵٪', $this->said()[0]);

        // The draft's gifts are moved and taken out where they are, nothing asked.
        $this->tapped('goi', 'show', 0, 'n2');
        self::assertStringContainsString('۲ از ۲', $this->said()[0]);
        self::assertContains(Nav::to('goi', 'up', 0, 'n2', 2), $this->windowButtons());
        self::assertNotContains(Nav::to('goi', 'dn', 0, 'n2', 2), $this->windowButtons(), 'the last goes no lower');
        $this->tapped('goi', 'up', 0, 'n2', 2);
        self::assertStringContainsString('۱ از ۲', $this->said()[0]);
        $this->tapped('gof', 'at', 2);
        self::assertStringContainsString('۱. ۱ کاربر اضافه', $this->said()[0]);
        $this->tapped('goi', 'del', 0, 'n1');
        self::assertStringContainsString('چه هدیه‌ای بدهد؟', $this->said()[0]);
        self::assertStringNotContainsString('۳ روز زمان اضافه', $this->said()[0]);
        self::assertSame(0, GiftOffer::query()->count());
    }

    public function testAReadyStartOpensTheFormFilledInAndSavesNothing(): void
    {
        $this->owner();
        $this->tapped('go');
        self::assertStringContainsString('هنوز هدیه‌ای نساخته‌اید', $this->said()[0]);
        self::assertStringContainsString('هر که دست‌کم ۳ روز پیش از پایان سرویسش تمدید کند', $this->said()[0], 'each start said');
        self::assertNotContains(Nav::to('go', 'search'), $this->windowButtons(), 'nothing to look for yet');

        $starts = [
            ['۱۰٪ حجم هدیه', GiftMode::All, true, true, false, null, [['traffic', '10.00', true, 1]]],
            ['هدیه خرید اول', GiftMode::All, true, false, true, null, [['days', '3.00', false, 1], ['traffic', '5.00', false, 1]]],
            ['هدیه تمدید زودهنگام', GiftMode::All, false, true, false, 3, [['days', '3.00', false, 1]]],
            ['جعبه شانس', GiftMode::Random, true, false, false, null, [['days', '3.00', false, 5], ['traffic', '5.00', false, 4], ['wallet', '20000.00', false, 1]]],
        ];
        foreach ($starts as $n => $made) {
            $this->tapped('gof', 'start', $n);
            self::assertStringContainsString($made[0], $this->said()[0]);
            self::assertStringContainsString('همه را یک بار ببینید', $this->said()[0], 'at the review');
            self::assertSame($n, GiftOffer::query()->count(), 'not saved yet');
            $this->tapped('gof', 'save');
            $offer = GiftOffer::query()->with('items')->orderByDesc('id')->firstOrFail();
            self::assertSame($made, [$offer->name, $offer->mode, $offer->on_purchase, $offer->on_renewal, $offer->first_purchase_only, $offer->early_days, array_values($offer->items->map(static fn(GiftItem $item): array => [$item->kind->value, $item->amount, $item->percent, $item->weight])->all())]);
        }

        $this->tapped('go');
        self::assertNotContains(Nav::to('gof', 'start', 0), $this->windowButtons(), 'offers made: no starts');
        self::assertContains('🟢 جعبه شانس · جعبه شانس، ۳ هدیه', $this->buttonLabels($this->buttonsCall()));
        self::assertContains('🟢 هدیه تمدید زودهنگام · ۳ روز زمان اضافه', $this->buttonLabels($this->buttonsCall()));
        self::assertContains('🟢 هدیه خرید اول · ۲ هدیه با هم', $this->buttonLabels($this->buttonsCall()));
    }

    public function testWhatTheServerRefusesIsSaidUnderTheFieldItIsOf(): void
    {
        $this->owner();
        $prize = $this->plan(['name' => 'هدیه']);
        $this->tapped('gof', 'start', 1);
        $this->tapped('gof', 'ask', 0);
        $this->typed(str_repeat('ا', 70));
        $this->tapped('goif', 'new', 0);
        $this->pick('goif', 0, 'service');
        $this->pick('goif', 10, $prize->id);
        $this->tapped('goif', 'save');
        self::assertStringContainsString('سرویس رایگان «هدیه»', $this->said()[0], 'named in the draft too');
        $prize->delete();
        $this->tapped('gof', 'show');

        $this->tapped('gof', 'save');

        self::assertStringContainsString('⚠️ نام: ', $this->said()[0]);
        self::assertStringContainsString('⚠️ هدیه‌ها: هدیه ۳ («سرویس رایگان «هدیه»»): ', $this->said()[0], 'by the gift it is of');
        self::assertSame(0, GiftOffer::query()->count());

        // Taken out on its own screen: its refusal goes with it.
        $this->tapped('goi', 'del', 0, 'n3');
        $this->tapped('gof', 'show');
        self::assertStringNotContainsString('⚠️ هدیه‌ها', $this->said()[0]);
        self::assertStringContainsString('⚠️ نام: ', $this->said()[0]);
    }

    public function testASwitchToAnotherKindLeavesNothingUnfinished(): void
    {
        $this->owner();
        $offer = $this->giftOfferRow();
        $item = $offer->items->sole();
        $key = 'i' . $item->id;

        $this->tapped('goi', 'show', $offer->id, $key);
        self::assertStringContainsString('🎁 ۵ روز زمان اضافه', $this->said()[0]);
        $this->tapped('goif', 'edit', $offer->id, $key);
        self::assertStringContainsString('هنوز چیزی را عوض نکرده‌اید', $this->said()[0]);
        $this->pick('goif', 0, 'service');
        $this->tapped('goif', 'save');
        self::assertStringContainsString('پلنی را انتخاب کنید که سرویسش هدیه داده می‌شود.', (string) $this->popup());
        $this->pick('goif', 0, 'devices');
        $this->tapped('goif', 'save');
        self::assertStringContainsString('⚠️ تعداد کاربر: مقدار این هدیه را بنویسید.', $this->said()[0]);
        self::assertSame(GiftKind::Days, $item->refresh()->kind);
    }

    /** One gift changed, moved and removed: every other keeps its id, and what orders were given of them. */
    public function testChangingOneGiftOfASavedOfferKeepsTheOthers(): void
    {
        $this->owner();
        $offer = $this->giftOfferRow('سه‌تایی', [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Traffic, 'amount' => '10', 'percent' => true], ['kind' => GiftKind::Wallet, 'amount' => '20000']], ['early_days' => 4, 'on_renewal' => true, 'max_uses' => 9]);
        [$days, $traffic, $wallet] = $offer->items->all();

        $this->tapped('gov', 'show', $offer->id);
        self::assertContains(Nav::to('goi', 'show', $offer->id, 'i' . $traffic->id), $this->windowButtons());
        $this->tapped('goif', 'edit', $offer->id, 'i' . $traffic->id);
        $this->tapped('goif', 'ask', 4);
        $this->typed('25');
        $this->tapped('goif', 'save');
        self::assertStringContainsString('۲. ۲۵٪ حجم اضافه', $this->said()[0]);
        self::assertSame([$days->id, $traffic->id, $wallet->id], $this->ids($offer));
        self::assertSame('25.00', $traffic->refresh()->amount);
        self::assertSame([4, 9], [$offer->refresh()->early_days, $offer->max_uses], 'the rest of the offer as it was');

        $this->tapped('goi', 'up', $offer->id, 'i' . $wallet->id, 3);
        self::assertSame([$days->id, $wallet->id, $traffic->id], $this->ids($offer));
        $this->tapped('goi', 'up', $offer->id, 'i' . $wallet->id, 3);
        self::assertSame([$days->id, $wallet->id, $traffic->id], $this->ids($offer), 'tapped twice: moved once');

        $this->tapped('goi', 'del', $offer->id, 'i' . $days->id);
        self::assertStringContainsString('این هدیه از «سه‌تایی» حذف شود؟', $this->said()[0], 'asked first');
        self::assertCount(3, $this->ids($offer));
        $this->tapped('goi', 'gone', $offer->id, 'i' . $days->id);
        self::assertSame([$wallet->id, $traffic->id], $this->ids($offer));
        $this->tapped('goi', 'gone', $offer->id, 'i' . $days->id);
        self::assertStringContainsString('این مورد دیگر در این هدیه نیست', (string) $this->popup(), 'tapped twice: gone already');
        self::assertCount(2, $this->ids($offer));

        // A free service whose plan is gone holds none of the others.
        $plan = $this->plan(['name' => 'هدیه']);
        $broken = GiftItem::query()->create(['gift_offer_id' => $offer->id, 'kind' => GiftKind::Service, 'plan_id' => $plan->id, 'sort' => 5]);
        $plan->delete();
        $this->tapped('goi', 'dn', $offer->id, 'i' . $wallet->id, 1);
        self::assertSame([$traffic->id, $wallet->id, $broken->id], $this->ids($offer));
        $this->tapped('goi', 'gone', $offer->id, 'i' . $broken->id);

        // The last two of a choice: neither may go.
        $offer->update(['mode' => GiftMode::Choice]);
        $this->tapped('goi', 'gone', $offer->id, 'i' . $wallet->id);
        self::assertStringContainsString('دست‌کم 2 هدیه لازم است', (string) $this->popup());
        self::assertCount(2, $this->ids($offer));
    }

    /**
     * A free service whose plan was deleted is given to nobody, said; its other fields change all the same, as the API and
     * the panel take it — while one that never had a plan is still asked for it.
     */
    public function testAFreeServiceWhosePlanWasDeletedKeepsItsOtherChanges(): void
    {
        $this->owner();
        $plan = $this->plan(['name' => 'هدیه']);
        $offer = $this->giftOfferRow('شانس', [['kind' => GiftKind::Service, 'plan_id' => $plan->id], ['kind' => GiftKind::Days, 'amount' => '5']], ['mode' => GiftMode::Random]);
        [$service, $days] = $offer->items->all();
        $plan->delete();

        $this->tapped('goi', 'show', $offer->id, 'i' . $service->id);
        self::assertStringContainsString('پلنی که این هدیه می‌داد حذف شده است؛ تا پلن دیگری انتخاب نکنید، این هدیه به کسی داده نمی‌شود.', $this->said()[0]);
        $this->tapped('goif', 'edit', $offer->id, 'i' . $service->id);
        $this->tapped('goif', 'q', 17, 1);
        $this->tapped('goif', 'save');
        self::assertSame('✅ هدیه عوض شد', $this->popup());
        self::assertSame([5, null], [$service->refresh()->weight, $service->plan_id], 'its weight changed, no plan picked for it');

        $this->tapped('goif', 'edit', $offer->id, 'i' . $days->id);
        $this->pick('goif', 0, GiftKind::Service->value);
        $this->tapped('goif', 'save');
        self::assertStringContainsString('پلنی را انتخاب کنید که سرویسش هدیه داده می‌شود.', $this->lastSaid(), 'any other names its plan');
        self::assertSame(GiftKind::Days, $days->refresh()->kind);
    }

    /** Another admin's save meanwhile stands: the form opened before it — the offer's, or one gift's — is refused, said why. */
    public function testAFormOpenedBeforeAnotherAdminsSaveChangesNothing(): void
    {
        $this->owner();
        $offer = $this->giftOfferRow('عید', [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Wallet, 'amount' => '20000']]);
        [$days, $wallet] = $offer->items->all();

        foreach ([['gof', 'edit', $offer->id], ['goif', 'edit', $offer->id, 'i' . $days->id]] as $n => $form) {
            $this->tapped(...$form);
            $this->breathe();
            $offer->refresh()->update(['max_uses' => 10 + $n]);
            $form[0] === 'gof' ? $this->tapped('gof', 'ask', 0) : $this->tapped('goif', 'ask', 1);
            $this->typed('۷');
            $this->tapped($form[0], 'save');
            self::assertStringContainsString('کس دیگری همین مورد را تغییر داده است', (string) $this->popup() . $this->said()[0]);
            self::assertSame(['عید', 10 + $n, '5.00'], [$offer->refresh()->name, $offer->max_uses, $days->refresh()->amount]);
        }

        $this->tapped('goif', 'edit', $offer->id, 'i' . $days->id);
        $this->tapped('goif', 'ask', 1);
        $this->typed('۷');
        $this->tapped('goif', 'save');
        self::assertSame(['7.00', [$days->id, $wallet->id]], [$days->refresh()->amount, $this->ids($offer)], 'opened again: saved');
    }

    /** «✖️ انصراف» of the gifts' step puts back what was added, moved and removed in it. */
    public function testCancellingTheGiftsStepUndoesIt(): void
    {
        $this->owner();
        $offer = $this->giftOfferRow('عید', [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Devices, 'amount' => '1']]);
        $this->tapped('gof', 'edit', $offer->id);
        $this->tapped('gof', 'ask', 2);
        $this->tapped('goi', 'del', 0, 'i' . $offer->items->all()[0]->id);
        self::assertStringNotContainsString('۵ روز زمان اضافه', $this->said()[0]);
        self::assertContains(Nav::to('gof', 'undo', 'items'), $this->windowButtons());

        $this->tapped('gof', 'undo', 2);
        self::assertStringContainsString('هدیه‌ها: <b>۵ روز زمان اضافه و ۱ کاربر اضافه</b>', $this->said()[0]);
        self::assertStringContainsString('هنوز چیزی را عوض نکرده‌اید', $this->said()[0]);
    }

    /** One shop's empty list says nothing of the next one drawn: the bot's screens live as long as it does. */
    public function testAnEmptyListOfAnotherShopLeavesThisOnesFilterAlone(): void
    {
        $this->owner();
        $bot = $this->agentBot($this->agent(overrides: ['telegram_id' => 7200]));
        $this->giftOfferRow('روشن');
        $this->giftOfferRow('خاموش', overrides: ['enabled' => false]);
        $this->tapped('go');
        $this->sendTo($bot, $this->tap(Nav::to('go'), chat: 7200));
        $this->tapped('go', 'f', 'state', 'off');
        $offers = implode(' ', $this->buttonLabels($this->buttonsCall()));
        self::assertStringContainsString('خاموش · ۵ روز', $offers);
        self::assertStringNotContainsString('روشن · ۵ روز', $offers);
    }

    public function testAnOfferIsSwitchedEditedAndDeletedWithItsOrdersKept(): void
    {
        $this->owner();
        $offer = $this->giftOfferRow(overrides: ['max_uses' => 100, 'per_user' => 2, 'plan_ids' => [987654], 'category_ids' => []]);
        $customer = $this->customer();
        $order = $this->topUpOrder($customer, '50000');
        $order->update(['status' => OrderStatus::Fulfilled]);
        $this->orderGiftRow($order, $offer->items->sole());

        $this->tapped('gov', 'show', $offer->id);
        self::assertStringContainsString('۱ از ۱۰۰ سفارش · هر مشتری تا ۲', $this->said()[0]);
        self::assertStringContainsString('هیچ پلنی', $this->said()[0], 'the plan it named is gone');
        self::assertStringContainsString('⚠️ ', $this->said()[0], 'the server\'s warning of it');
        $this->tapped('gov', 'off', $offer->id);
        self::assertFalse($offer->refresh()->enabled);
        self::assertContains(Nav::to('gov', 'on', $offer->id), $this->windowButtons());
        $this->tapped('gov', 'on', $offer->id);
        self::assertTrue($offer->refresh()->enabled);

        $this->tapped('gof', 'edit', $offer->id);
        self::assertStringContainsString('«پلن‌ها» چیزی انتخاب نشده', $this->said()[0]);
        $this->tapped('gof', 'ask', 'max_uses');
        self::assertStringContainsString('تا حالا ۱ سفارش این هدیه را گرفته است.', $this->said()[0], 'where its cap is asked');
        $this->tapped('gof', 'ask', 3);
        $this->tapped('gof', 'all', 3);
        $this->tapped('gof', 'done', 3);
        $this->pick('gof', 1, 'choice');
        $this->tapped('gof', 'save');
        self::assertStringContainsString('⚠️ هدیه‌ها: برای «یکی به انتخاب مشتری» دست‌کم 2 هدیه لازم است.', $this->said()[0]);
        $this->pick('gof', 1, 'all');
        $this->tapped('gof', 'save');
        self::assertStringContainsString('✅ هدیه ذخیره شد', (string) $this->popup());
        self::assertNull($offer->refresh()->plan_ids);

        $this->tapped('gov', 'del', $offer->id);
        self::assertStringContainsString('«هدیه نوروز» حذف شود؟', $this->said()[0]);
        self::assertStringContainsString('۱ سفارشی که این هدیه را گرفته‌اند یا قرار است بگیرند، آن را همان‌طور نگه می‌دارند.', $this->said()[0]);
        $this->tapped('gov', 'gone', $offer->id);
        self::assertSame(0, GiftOffer::query()->count());
        self::assertSame(1, OrderGift::query()->count(), 'the order\'s gift stays');
        $this->tapped('gov', 'show', $offer->id);
        self::assertStringContainsString('هنوز هدیه‌ای نساخته‌اید', $this->said()[0], 'gone: the list');
    }

    /** The panel's warning of a renewal no customer can make, on the review of the offer it is of. */
    public function testAnEarlyRenewalBeforeTheRenewalOpensIsWarnedOf(): void
    {
        $this->owner();
        $this->botSettings('renewal', ['renew_window_days' => 4, 'renew_window_percent' => 0]);
        $this->tapped('gof', 'start', 2);
        self::assertStringNotContainsString('به کسی نمی‌رسد', $this->said()[0]);

        $this->tapped('gof', 'ask', 5);
        $this->typed('۴');
        self::assertStringContainsString('تمدید در فروشگاه شما از ۴ روز مانده به پایان باز می‌شود؛ با این عدد هدیه به کسی نمی‌رسد.', $this->said()[0], 'as many days as the renewal opens at: nobody is that early');

        $this->botSettings('renewal', ['renew_window_percent' => 10]);
        $this->tapped('gof', 'ask', 5);
        $this->typed('۵');
        self::assertStringNotContainsString('به کسی نمی‌رسد', $this->said()[0], 'little traffic left opens it earlier');
    }

    /** The early renewal's ready start asks for days a customer of this shop can be early by, and is none where no day is. */
    public function testTheEarlyRenewalStartFitsTheShopsRenewalWindow(): void
    {
        $this->owner();
        $this->botSettings('renewal', ['renew_window_days' => 2, 'renew_window_percent' => 0]);
        $this->tapped('go');
        self::assertStringContainsString('هر که دست‌کم ۱ روز پیش از پایان سرویسش تمدید کند، ۳ روز زمان اضافه می‌گیرد.', $this->said()[0]);
        $this->tapped('gof', 'start', 2);
        self::assertStringContainsString('فقط تمدید زودهنگام: <b>۱ روز مانده به پایان</b>', $this->said()[0]);
        self::assertStringNotContainsString('به کسی نمی‌رسد', $this->said()[0]);

        $this->botSettings('renewal', ['renew_window_days' => 1]);
        $this->tapped('go');
        self::assertStringNotContainsString('تمدید زودهنگام', $this->said()[0], 'opened on the last day alone: nobody can be early');
        self::assertNotContains(Nav::to('gof', 'start', 2), $this->windowButtons());
        self::assertContains(Nav::to('gof', 'start', 3), $this->windowButtons(), 'the others keep their places');
        $this->tapped('gof', 'start', 2);
        self::assertStringContainsString('هنوز هدیه‌ای نساخته‌اید', $this->said()[0], 'an older window\'s button: the list');
    }

    public function testTheReportSaysWhatTheGiftsBroughtAndCostAndLeadsToThoseWaiting(): void
    {
        $this->owner();
        $customer = $this->customer(['first_name' => 'علی']);
        $offer = $this->giftOfferRow('عید', [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Wallet, 'amount' => '20000']], ['mode' => GiftMode::Choice]);
        [$days, $wallet] = $offer->items->all();
        $server = $this->sellingServer();
        $plan = $this->plan(['price' => '100000.00'], $server);
        $orders = [];
        foreach ([[$days, OrderGiftStatus::Given], [$days, OrderGiftStatus::Given], [$days, OrderGiftStatus::Given], [$wallet, OrderGiftStatus::Given], [$wallet, OrderGiftStatus::Void]] as [$item, $status]) {
            $order = $this->purchaseOrder($customer, $plan, $server, ['status' => OrderStatus::Fulfilled, 'paid_at' => now()]);
            $this->orderGiftRow($order, $item, $status, $status === OrderGiftStatus::Void ? ['reason' => GiftVoid::Failed] : []);
            $orders[] = $order;
        }

        $this->tapped('gor');
        $said = $this->said()[0];
        self::assertStringContainsString('📊 گزارش هدیه‌ها', $said);
        self::assertStringContainsString('⚠️ ۱ هدیه داده نشد؛ برایشان «دوباره بده» را بزنید.', $said);
        self::assertStringContainsString('سفارش‌های هدیه‌دار: <b>۴</b>', $said);
        self::assertStringContainsString('(کیف پول ' . Fmt::money('20000') . ')', $said);
        self::assertStringContainsString('۱۵ روز', $said);
        self::assertStringContainsString('یکی به انتخاب مشتری · ۴ سفارش · فروش ' . Fmt::money('400000') . ' · هزینه ' . Fmt::money('20000'), $said);
        self::assertStringContainsString('• ۵ روز زمان اضافه: ۳ بار انتخاب شد (در ۷۵٪ سفارش‌ها)', $said);
        self::assertStringContainsString('• ۲۰٬۰۰۰ تومان شارژ کیف پول: ۱ بار انتخاب شد (در ۲۵٪ سفارش‌ها)', $said);
        $this->tapped('gor', 'r', 'all');
        self::assertStringContainsString('بازه: <b>همه زمان‌ها</b>', $this->said()[0]);

        $this->tapped('gog', 'st', 'failed');
        self::assertStringContainsString('۱ هدیه · 🆘 نیازمند رسیدگی', Fmt::plain($this->said()[0]));
        self::assertContains(Nav::to('orv', 'show', $orders[4]->id, 'from.gog'), $this->windowButtons());
        self::assertContains('🆘 ۲۰٬۰۰۰ تومان شارژ کیف پول · علی', $this->buttonLabels($this->buttonsCall()));
        $this->tapped('orv', 'show', $orders[4]->id, 'from.gog');
        self::assertContains(Nav::to('gog'), $this->windowButtons(), 'its order leads back here');

        $this->tapped('gog', 'o', $offer->id);
        self::assertStringContainsString('۵ هدیه · «عید»', Fmt::plain($this->said()[0]));
        $this->tapped('gog', 'k');
        $this->tapped('gog', 'kp', 'wallet');
        self::assertStringContainsString('۲ هدیه · «عید» · شارژ کیف پول', Fmt::plain($this->said()[0]));
        $this->tapped('gog', 'all');
        self::assertStringContainsString('۵ هدیه', Fmt::plain($this->said()[0]));
    }

    public function testALongReportIsPaged(): void
    {
        $this->owner();
        $customer = $this->customer();
        foreach (range(1, 7) as $n) {
            $offer = $this->giftOfferRow("پیشنهاد {$n}");
            $order = $this->topUpOrder($customer, '50000');
            $order->update(['status' => OrderStatus::Fulfilled, 'paid_at' => now()]);
            $this->orderGiftRow($order, $offer->items->sole());
        }
        $this->tapped('gor');
        self::assertSame(5, substr_count($this->said()[0], 'همه هدیه‌ها ·'));
        self::assertContains(Nav::to('gor', 'page', 2), $this->windowButtons());
        $this->tapped('gor', 'page', 2);
        self::assertSame(2, substr_count($this->said()[0], 'همه هدیه‌ها ·'));
    }

    /** Pages are told by what fits: with the longest names, every offer is still on one of them, none cut off its end. */
    public function testALongReportLosesNoOffer(): void
    {
        $this->owner();
        $customer = $this->customer();
        $prize = $this->plan(['name' => mb_substr(str_repeat('پلن هدیه خیلی بلند ', 6), 0, 100)]);
        foreach (range(1, 6) as $n) {
            $offer = $this->giftOfferRow(str_repeat('نام بسیار بلند ', 3) . "شماره {$n}", array_fill(0, 10, ['kind' => GiftKind::Service, 'plan_id' => $prize->id]));
            foreach ($offer->items as $item) {
                $order = $this->topUpOrder($customer, '50000');
                $order->update(['status' => OrderStatus::Fulfilled, 'paid_at' => now()]);
                $this->orderGiftRow($order, $item, columns: ['worth' => '1000']);
            }
        }
        $seen = '';
        $this->tapped('gor');
        for ($page = 2; $page <= 8; $page++) {
            $seen .= $this->said()[0];
            if (!in_array(Nav::to('gor', 'page', $page), $this->windowButtons(), true)) {
                break;
            }
            $this->tapped('gor', 'page', $page);
        }
        foreach (range(1, 6) as $n) {
            self::assertSame(1, substr_count($seen, "شماره {$n}</b>"), "offer {$n}");
        }
        self::assertSame(60, substr_count($seen, '۱ بار داده شد'), 'each with all of its gifts');
    }

    /** An admin of the shop as the owner; an agent in their own shop, their own offers and plans alone. */
    public function testAnAgentKeepsTheirOwnShopsGifts(): void
    {
        $this->giftOfferRow('هدیه فروشگاه اصلی');
        $this->customer(['telegram_id' => 7100, 'role' => UserRole::Admin]);
        $this->send($this->tap(Nav::to('go'), chat: 7100));
        self::assertStringContainsString('هدیه فروشگاه اصلی', implode(' ', $this->buttonLabels($this->buttonsCall())));

        $agent = $this->agent(overrides: ['telegram_id' => 7200]);
        $bot = $this->agentBot($agent);
        $this->sendTo($bot, $this->tap(Nav::to('go'), chat: 7200));
        self::assertStringContainsString('هنوز هدیه‌ای نساخته‌اید', $this->lastSaid());
        $this->sendTo($bot, $this->tap(Nav::to('gof', 'start', 1), chat: 7200));
        $this->sendTo($bot, $this->tap(Nav::to('gof', 'save'), chat: 7200));
        $offer = GiftOffer::query()->withoutGlobalScopes()->orderByDesc('id')->firstOrFail();
        self::assertSame([$bot->id, 'هدیه خرید اول'], [$offer->bot_id, $offer->name]);
        $main = GiftOffer::query()->withoutGlobalScopes()->orderBy('id')->firstOrFail();
        $this->sendTo($bot, $this->tap(Nav::to('gov', 'gone', $main->id), chat: 7200));
        self::assertSame(2, GiftOffer::query()->withoutGlobalScopes()->count(), 'another shop\'s offer is none of theirs');
    }

    /** A Latin name first in a line or a button would lay the Persian after it out left to right: set apart, as a plan's is. */
    public function testAnOffersLatinNameIsSetApartWhereALineStartsWithIt(): void
    {
        $this->owner();
        $server = $this->sellingServer();
        $plan = $this->plan(['price' => '100000.00'], $server);
        $customer = $this->customer();
        $offer = $this->giftOfferRow('VIP box');
        $order = $this->purchaseOrder($customer, $plan, $server, ['status' => OrderStatus::Fulfilled, 'paid_at' => now()]);
        $this->orderGiftRow($order, $offer->items->first());
        $name = "\u{200F}\u{2068}VIP box\u{2069}";

        $this->tapped('go');
        self::assertContains("🟢 {$name} · ۵ روز زمان اضافه", $this->buttonLabels($this->buttonsCall()));
        $this->tapped('gor');
        self::assertStringContainsString("<b>{$name}</b>\n", $this->said()[0]);
        $offer->delete();
        $this->tapped('gor');
        self::assertStringContainsString("<b>{$name} (حذف‌شده)</b>\n", $this->said()[0]);

        $this->giftOfferRow('VIP box');
        $this->tapped('plv', 'show', $plan->id);
        self::assertStringContainsString("• <b>{$name}</b> · ", $this->said()[0]);
        foreach ([['new', $customer->id], ['k', $customer->id, 'plan'], ['p', $customer->id, $plan->id], ['pm', $customer->id, 'outside'], ['amtp', $customer->id, 100000]] as $tap) {
            $this->tapped('uso', ...$tap);
        }
        self::assertStringContainsString("• <b>{$name}</b>: ۵ روز زمان اضافه", $this->lastSaid());
    }

    public function testTheWordsOfAnOffer(): void
    {
        $days = ['kind' => 'days', 'amount' => '5'];
        $code = ['kind' => 'code', 'amount' => '20', 'percent' => true, 'max_amount' => '50000', 'code_for_friend' => true];
        $gone = ['kind' => 'service', 'plan' => null];
        self::assertSame('کد ۲۰٪ تخفیف تا سقف ۵۰٬۰۰۰ تومان برای خرید اول یک دوست', Gifts::words($code));
        self::assertSame('سرویس رایگان (پلن آن حذف شده)', Gifts::words($gone));
        self::assertSame('یکی به انتخاب مشتری: ۵ روز زمان اضافه یا سرویس رایگان (پلن آن حذف شده)', Gifts::giving('choice', [$days, $gone]));
        self::assertSame('۵ روز زمان اضافه، ۵ روز زمان اضافه و ۵ روز زمان اضافه', Gifts::giving('all', [$days, $days, $days]));
        self::assertSame('۵ روز زمان اضافه', Gifts::giving('choice', [$days]), 'one alone is no choice');
        $open = ['servers' => [['sells_packages' => false, 'limits_devices' => false], ['sells_packages' => true, 'limits_devices' => true]]];
        self::assertTrue(Gifts::takes(['duration_hours' => 720] + $open, $days));
        self::assertFalse(Gifts::takes(['duration_hours' => 0, 'price' => '1000'] + $open, $days), 'no end to put off');
        self::assertFalse(Gifts::takes(['duration_hours' => 720, 'servers' => [$open['servers'][1]]], $days), 'a package\'s terms stay as they are');
        self::assertFalse(Gifts::takes(['duration_hours' => 720, 'servers' => [['connector_missing' => true] + $open['servers'][0]]], $days), 'a panel this installation cannot reach');
        self::assertFalse(Gifts::takes(['ip_limit' => 2] + $open, ['kind' => 'devices']), 'no panel of the plan\'s limits devices');
        self::assertFalse(Gifts::takes(['price' => '0.00'] + $open, $code), 'nothing is paid');
        self::assertFalse(Gifts::takes(['duration_hours' => 720, 'billing' => 'usage'] + $open, $days));
    }

    /** «مشتری کنار پلن می‌خواند» in the bot's own words: a choice after its name's «،», one gift alone simply said. */
    public function testThePreviewReadsAsTheCustomerWillBesideThePlan(): void
    {
        $two = [['kind' => 'days', 'amount' => '5'], ['kind' => 'devices', 'amount' => '1']];
        self::assertSame('نوروز: ۵ روز زمان اضافه و ۱ کاربر اضافه', Gifts::preview(['name' => 'نوروز', 'mode' => 'all', 'items' => $two]));
        self::assertSame('نوروز، یکی به انتخاب شما: ۵ روز زمان اضافه یا ۱ کاربر اضافه', Gifts::preview(['name' => 'نوروز', 'mode' => 'choice', 'items' => $two]));
        self::assertSame('نوروز، یکی از این‌ها به قید قرعه: ۵ روز زمان اضافه یا ۱ کاربر اضافه', Gifts::preview(['name' => 'نوروز', 'mode' => 'random', 'items' => $two]));
        self::assertSame('نوروز: ۵ روز زمان اضافه', Gifts::preview(['name' => 'نوروز', 'mode' => 'random', 'items' => [$two[0]]]));
        self::assertSame('جعبه شانس، یکی از این‌ها به قید قرعه: ۵ روز زمان اضافه یا ۱ کاربر اضافه', Gifts::preview(['name' => '', 'mode' => 'random', 'items' => $two]));
        self::assertSame('نوروز: کد ۲۰٪ تخفیف برای خرید یا تمدید بعدی با ۱۴ روز مهلت', Gifts::preview(['name' => 'نوروز', 'mode' => 'all', 'items' => [['kind' => 'code', 'amount' => '20', 'percent' => true, 'code_days' => '14']]]));
        self::assertNull(Gifts::preview(['name' => 'نوروز', 'mode' => 'all', 'items' => []]));
    }

    private function tapped(string $screen, string $action = Nav::SHOW, int|string ...$args): void
    {
        $this->breathe();
        $this->send($this->tap(Nav::to($screen, $action, ...$args), chat: self::OWNER));
    }

    private function typed(string $text): void
    {
        $this->breathe();
        $this->send($this->message($text, chat: self::OWNER));
    }

    /** A moment between two updates, at the pace of a person: a form's many taps are no flood (ReceivedUpdates). */
    private function breathe(): void
    {
        Carbon::setTestNow(now()->addSeconds(2));
    }

    /** Tap a step's choice by its value, whatever its place. */
    private function pick(string $form, int $step, int|string $value): void
    {
        $this->tapped($form, 'pick', $step, 99, self::mark($value));
    }

    /** @return list<int> The offer's gifts in order */
    private function ids(GiftOffer $offer): array
    {
        return array_map(intval(...), GiftItem::query()->where('gift_offer_id', $offer->id)->orderBy('sort')->pluck('id')->all());
    }
}
