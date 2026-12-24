<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Rewards\Models\GiftCode;
use App\Modules\Rewards\Models\WheelPrize;
use App\Modules\Rewards\Services\GiftCodes;
use App\Modules\Rewards\Services\GiftCodeSettings;
use App\Modules\Rewards\Services\WheelPrizes;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Words;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Support\FakeTelegram;

/**
 * «🎟 کدهای هدیه» in the bot's management (Sections\Marketing\GiftCodes): a batch made as a wizard — its codes sent as a
 * file —, the batch's unused codes as a file again, its codes listed, one deleted, the rest discarded, and the redeem
 * switch.
 */
final class MarketingGiftCodesTest extends BotTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
        $this->send($this->message('/admin', chat: self::OWNER));
    }

    public function testABatchIsMadeSentHandedOutAgainAndDiscarded(): void
    {
        // Half past midnight on 2 June in Tehran, where UTC is still on the 1st.
        Carbon::setTestNow('2030-06-01 21:00:00');
        $this->tapAs(Nav::to('gc'));
        self::assertStringContainsString('استفاده از کد هدیه: ⏸ خاموش', $this->said()[0]);
        self::assertStringContainsString('هنوز کد هدیه‌ای نساخته‌اید', $this->said()[0]);

        $this->tapAs(Nav::to('gcf', 'new'));
        $this->tapAs(Nav::to('gcf', 'pick', 0, 0));
        $this->send($this->message('۲۰ هزار تومان', chat: self::OWNER));
        $this->send($this->message('3', chat: self::OWNER));
        $this->send($this->message('نوروز', chat: self::OWNER));
        $this->send($this->message('nw', chat: self::OWNER));
        $this->tapAs(Nav::to('gcf', 'q', 6, 1));
        self::assertStringContainsString('۳۰ روز — تا پایان', $this->said()[0], 'the summary says the last day');
        self::assertSame(0, GiftCode::query()->count());

        $this->tapAs(Nav::to('gcf', 'save'));
        $codes = GiftCode::query()->orderBy('id')->get();
        self::assertCount(3, $codes);
        self::assertSame(['نوروز', 'wallet', '20000.00'], [$codes[0]->batch, $codes[0]->kind->value, $codes[0]->amount]);
        self::assertStringStartsWith('NW', $codes[0]->code);
        self::assertSame('2030-07-02 20:30:00', $codes[0]->expires_at?->toDateTimeString(), "good to the end of the 30th day from today on the shop's clock, 2 July");
        self::assertSame($codes->pluck('code')->all(), $this->sentFile(), 'the codes made, as a file');
        self::assertStringContainsString('سری «نوروز»', $this->lastSaid(), 'the new batch');

        self::assertStringContainsString('"copy_text":{"text":"' . implode('\n', $codes->pluck('code')->all()) . '"}', json_encode($this->inlineKeyboard($this->buttonsCall()), JSON_UNESCAPED_UNICODE) ?: '', 'a few unused codes copied at a tap');
        $this->tapAs(Nav::to('gcb', 'file'));
        self::assertSame($codes->pluck('code')->all(), $this->sentFile());

        $this->tapAs(Nav::to('gcb', 'codes'));
        self::assertStringContainsString('سری «نوروز»', $this->said()[0]);
        self::assertContains(Nav::to('gcv', 'show', $codes[0]->id), $this->windowButtons());
        $this->tapAs(Nav::to('gcv', 'show', $codes[0]->id));
        self::assertStringContainsString($codes[0]->code, $this->said()[0]);
        $this->tapAs(Nav::to('gcv', 'del', $codes[0]->id));
        $this->tapAs(Nav::to('gcv', 'gone', $codes[0]->id));
        self::assertSame(2, GiftCode::query()->count());

        $this->tapAs(Nav::to('gc'));
        self::assertContains(Nav::to('gcb', 'show', 0), $this->windowButtons());
        $this->tapAs(Nav::to('gcb', 'show', 0));
        $this->tapAs(Nav::to('gcb', 'drop'));
        self::assertStringContainsString('۲ کدی که کسی استفاده نکرده حذف می‌شود', $this->said()[0]);
        $yes = $this->marked(Nav::to('gcb', 'dropped'));
        $this->tapAs(Nav::to('gcb', 'dropped'));
        self::assertSame(2, GiftCode::query()->count(), 'a yes that names no batch discards none');
        $this->tapAs($yes);
        self::assertSame(0, GiftCode::query()->count());
        self::assertStringContainsString('کدهای هدیه', $this->said()[0], 'the batch gone: the codes\' menu');
    }

    /** A code is money: what is typed for its worth or for how many is that number, or is asked again. */
    public function testACodesWorthAndHowManyAreReadWholeOrAskedAgain(): void
    {
        $this->tapAs(Nav::to('gcf', 'new'));
        $this->tapAs(Nav::to('gcf', 'pick', 'kind', 0));
        foreach (['هر کد چه مبلغی بدهد؟' => ['۲۰،۰۰', '۲۰۰۰۰٫۵', '-20000', '0', '۲۰ دلار'], 'چند کد ساخته شود؟' => ['0', (string) (GiftCodes::COUNT_MAX + 1), '۱٬۵', '-3']] as $question => $answers) {
            foreach ($answers as $typed) {
                $this->sayAs($typed);
                self::assertStringContainsString($question, $this->lastSaid(), "«{$typed}»: asked again");
                self::assertStringContainsString('⚠️', $this->lastSaid(), $typed);
            }
            Carbon::setTestNow(now()->addMinute());
            $this->sayAs(str_contains($question, 'مبلغی') ? '۲۰،۰۰۰' : '۲');
        }
        $this->sayAs('نوروز');
        $this->tapAs(Nav::to('gcf', 'save'));
        self::assertSame(['20000.00', '20000.00'], GiftCode::query()->pluck('amount')->all());
    }

    /** «🗑 حذف کدهای استفاده‌نشده»: a code somebody took is the record of the money it gave. */
    public function testDiscardingABatchKeepsTheCodesTaken(): void
    {
        $ali = $this->customer(['telegram_id' => 1111, 'first_name' => 'Ali']);
        $taken = $this->giftCode('TAKEN7K3M9QXAPT', ['redeemed_by' => $ali->id, 'redeemed_at' => now()]);
        $this->giftCode('FREE7K3M9QXAPTZ');

        $this->tapAs(Nav::to('gc'));
        $this->tapAs(Nav::to('gcb', 'show', 0));
        $this->tapAs(Nav::to('gcb', 'drop'));
        $this->tapAs($this->marked(Nav::to('gcb', 'dropped')));
        self::assertSame([$taken->id], GiftCode::query()->pluck('id')->all());
    }

    public function testAnOlderWindowsYesDiscardsOnlyTheBatchItAskedAbout(): void
    {
        $codes = $this->service(GiftCodes::class);
        $codes->make(['count' => 2, 'kind' => 'wallet', 'amount' => 10000, 'batch' => 'یلدا']);
        $codes->make(['count' => 3, 'kind' => 'wallet', 'amount' => 20000, 'batch' => 'نوروز']);
        $this->tapAs(Nav::to('gc'));
        $this->tapAs(Nav::to('gcb', 'show', 0));
        self::assertStringContainsString('سری «نوروز»', $this->said()[0], 'the newest first');
        $this->tapAs(Nav::to('gcb', 'drop'));
        $yes = $this->marked(Nav::to('gcb', 'dropped'));

        // Another batch opened since (a newer window): the first window's yes discards nothing.
        $this->tapAs(Nav::to('gc'));
        $this->tapAs(Nav::to('gcb', 'show', 1));
        self::assertStringContainsString('سری «یلدا»', $this->said()[0]);
        $this->tapAs($yes);
        self::assertSame(Words::CHANGED_SINCE, $this->popup());
        self::assertSame(5, GiftCode::query()->count());

        $this->tapAs(Nav::to('gcb', 'drop'));
        $this->tapAs($this->marked(Nav::to('gcb', 'dropped')));
        self::assertSame(['نوروز'], GiftCode::query()->distinct()->pluck('batch')->all(), 'its own yes: that batch alone');
    }

    public function testAPlanCodeNeedsItsPlanAndTheSwitchTurnsOn(): void
    {
        $plan = $this->plan(['name' => 'هدیه یک ماهه', 'is_active' => false]);
        $this->tapAs(Nav::to('gcf', 'new'));
        $this->tapAs(Nav::to('gcf', 'pick', 0, 1));
        self::assertStringContainsString('غیرفعال؛ فقط برای هدیه', json_encode($this->inlineKeyboard($this->buttonsCall()), JSON_UNESCAPED_UNICODE) ?: '');
        $this->tapAs(Nav::to('gcf', 'pick', 2, 0));
        $this->tapAs(Nav::to('gcf', 'q', 3, 0));
        $this->send($this->message('یلدا', chat: self::OWNER));
        $this->tapAs(Nav::to('gcf', 'skip', 5));
        $this->tapAs(Nav::to('gcf', 'skip', 6));
        $this->tapAs(Nav::to('gcf', 'save'));
        self::assertSame(10, GiftCode::query()->where('plan_id', $plan->id)->whereNull('expires_at')->count());

        $this->tapAs(Nav::to('gcs'));
        $this->tapAs(Nav::to('gcs', 'e', 0));
        self::assertTrue($this->service(GiftCodeSettings::class)->enabled());
    }

    public function testTelegramRefusingTheFileLeavesNoDraftToMakeASecondBatch(): void
    {
        $this->telegram()->on('sendDocument', static fn(): Response => FakeTelegram::error(400, 'Bad Request: file is too big'));
        $this->tapAs(Nav::to('gcf', 'new'));
        $this->tapAs(Nav::to('gcf', 'pick', 0, 0));
        $this->send($this->message('۲۰ هزار تومان', chat: self::OWNER));
        $this->send($this->message('3', chat: self::OWNER));
        $this->send($this->message('یلدا', chat: self::OWNER));
        $this->tapAs(Nav::to('gcf', 'skip', 5));
        $this->tapAs(Nav::to('gcf', 'skip', 6));

        $this->tapAs(Nav::to('gcf', 'save'));
        self::assertSame(3, GiftCode::query()->count());
        self::assertContains('sendDocument', $this->calls(), 'the file was tried');
        self::assertStringContainsString('تلگرام فایل', (string) $this->popup(), 'its refusal said');
        self::assertStringContainsString('سری «یلدا»', $this->lastSaid(), 'the codes stand: the new batch opens');

        $this->tapAs(Nav::to('gcf', 'save'));
        self::assertSame(3, GiftCode::query()->count(), 'a second tap finds no draft: no second batch');
        self::assertStringContainsString('🎟 کدهای هدیه', $this->said()[0], 'the form left for the codes\' menu');
    }

    public function testAPlansButtonPicksItsOwnPlanThoughThePlansChangedSinceItWasDrawn(): void
    {
        $first = $this->plan(['name' => 'یک‌ماهه', 'sort' => 1]);
        $second = $this->plan(['name' => 'سه‌ماهه', 'sort' => 2]);
        $this->tapAs(Nav::to('gcf', 'new'));
        $this->tapAs(Nav::to('gcf', 'pick', 0, 1));
        $button = Nav::to('gcf', 'pick', 'plan_id', 1, self::mark($second->id));
        self::assertContains($button, $this->windowButtons());

        // A plan put first meanwhile, in the panel: the button drawn before still picks its own plan, not the one now in
        // its place.
        $this->plan(['name' => 'هفتگی', 'sort' => 0]);
        $this->tapAs($button);
        self::assertStringContainsString('چند کد ساخته شود؟', $this->said()[0], 'picked: the next field');
        $this->tapAs(Nav::to('gcf', 'q', 3, 0));
        $this->send($this->message('جابه‌جا', chat: self::OWNER));
        $this->tapAs(Nav::to('gcf', 'skip', 5));
        $this->tapAs(Nav::to('gcf', 'skip', 6));
        $this->tapAs(Nav::to('gcf', 'save'));
        self::assertSame(10, GiftCode::query()->where('plan_id', $second->id)->count());

        // A plan deleted meanwhile: said so, and its step asked again — never another plan in its place.
        $this->tapAs(Nav::to('gcf', 'new'));
        $this->tapAs(Nav::to('gcf', 'pick', 0, 1));
        $button = Nav::to('gcf', 'pick', 'plan_id', 1, self::mark($first->id));
        self::assertContains($button, $this->windowButtons());
        Plan::query()->whereKey($first->id)->delete();
        $this->tapAs($button);
        self::assertStringContainsString('این گزینه دیگر در فهرست نیست', (string) $this->popup());
        self::assertStringContainsString('سرویس رایگان از کدام پلن؟', $this->said()[0], 'the plan asked again');
    }

    public function testAShopOfManyPlansPicksAPlanFromItsPages(): void
    {
        $plans = [];
        for ($n = 1; $n <= 45; $n++) {
            $plans[] = $this->plan(['name' => 'پلن ' . $n]);
        }
        $pick = static fn(int $n): string => Nav::to('gcf', 'pick', 'plan_id', $n, self::mark($plans[$n]->id));
        $this->tapAs(Nav::to('gcf', 'new'));
        $this->tapAs(Nav::to('gcf', 'pick', 0, 1));
        self::assertContains($pick(39), $this->windowButtons());
        self::assertNotContains($pick(40), $this->windowButtons(), 'forty plans a page');
        self::assertContains(Nav::to('gcf', 'pg', 'plan_id', 2), $this->windowButtons(), 'the way to the next page');

        $this->tapAs(Nav::to('gcf', 'pg', 2, 2));
        self::assertContains($pick(44), $this->windowButtons());
        self::assertNotContains($pick(0), $this->windowButtons());
        $this->tapAs($pick(44));
        self::assertStringContainsString('چند کد ساخته شود؟', $this->said()[0], 'picked: the next field');
        $this->tapAs(Nav::to('gcf', 'q', 3, 0));
        $this->send($this->message('آخر', chat: self::OWNER));
        $this->tapAs(Nav::to('gcf', 'skip', 5));
        $this->tapAs(Nav::to('gcf', 'skip', 6));
        $this->tapAs(Nav::to('gcf', 'ask', 2));
        self::assertContains($pick(44), $this->windowButtons(), 'asked again: on the page of its plan');

        $this->tapAs(Nav::to('gcf', 'save'));
        self::assertSame(10, GiftCode::query()->where('plan_id', $plans[44]->id)->count());
    }

    /**
     * A plan the owner keeps from an agent's shop is refused as a prize of theirs: no picker of the bot offers it — but on
     * a prize picked before it was hidden, which stands.
     */
    public function testAPlanKeptFromTheAgentsShopIsOfferedForNoPrizeButTheOneItIsKeptOn(): void
    {
        $bot = $this->agentBot();
        [$open, $hidden] = CurrentBot::run($bot, fn(): array => [$this->plan(['name' => 'باز']), $this->plan(['name' => 'پنهان'])]);
        $slice = CurrentBot::run($bot, fn(): WheelPrize => $this->service(WheelPrizes::class)->create(['label' => 'یک ماه', 'kind' => 'plan', 'plan_id' => $hidden->id, 'weight' => 1]));
        $hidden->forceFill(['hidden_by_owner' => true])->save();
        CurrentBot::run($bot, fn() => $this->botSettings('referral', ['referral_enabled' => true]));
        $tap = fn(string $data) => $this->sendTo($bot, $this->tap($data, chat: self::AGENT_TELEGRAM_ID));
        $this->sendTo($bot, $this->message('/admin', chat: self::AGENT_TELEGRAM_ID));

        $tap(Nav::to('gcf', 'new'));
        $tap(Nav::to('gcf', 'pick', 'kind', 1));
        self::assertContains(Nav::to('gcf', 'pick', 'plan_id', 0, self::mark($open->id)), $this->windowButtons());
        self::assertNotContains('پنهان', array_column(array_merge(...$this->inlineKeyboard($this->buttonsCall())), 'text'), 'a code\'s plan');

        $tap(Nav::to('bsf', 'e', 'referral_reward_plan_id'));
        self::assertContains(Nav::to('bsf', 'pk', 'referral_reward_plan_id', $open->id), $this->windowButtons());
        self::assertNotContains(Nav::to('bsf', 'pk', 'referral_reward_plan_id', $hidden->id), $this->windowButtons(), 'the invitation\'s');

        $tap(Nav::to('wh', 'show'));
        self::assertContains('🟢 یک ماه · پلنش از فروش پنهان شده', array_column(array_merge(...$this->inlineKeyboard($this->buttonsCall())), 'text'), 'nobody wins the slice: no chance is said of it');

        $tap(Nav::to('whf', 'edit', $slice->id));
        self::assertStringContainsString('پلن جایزه: <b>پنهان</b>', $this->said()[0], 'picked before: it stands');
        $tap(Nav::to('whf', 'ask', 'plan_id'));
        self::assertContains(Words::PICKED . 'پنهان', array_column(array_merge(...$this->inlineKeyboard($this->buttonsCall())), 'text'));
    }

    /**
     * The codes in the file sent last.
     *
     * @return list<string>
     */
    private function sentFile(): array
    {
        $file = null;
        foreach ($this->telegram()->history as $call) {
            if ($call['method'] === 'sendDocument') {
                $file = $call['files']['document'] ?? null;
            }
        }

        return $file === null ? [] : array_values(array_filter(explode("\n", $file)));
    }
}
