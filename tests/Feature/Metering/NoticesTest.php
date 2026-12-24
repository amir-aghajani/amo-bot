<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Services\UsageWarnings;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Handlers\TopUpHandler;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Support\Money;
use App\Support\Traffic;
use Monolog\LogRecord;
use Tests\DatabaseTestCase;

/**
 * What a metered service's customer is told of their wallet (Metering\Services\UsageWarnings): the low-balance reminder
 * once the wallet pays for fewer GB than «یادآوری کم شدن موجودی» at the service's price — once, until the balance rose
 * past it by the least charge —, never for a service switched off (for the balance, or by support) nor with the reminder
 * off; switched off for the balance with a top-up button — or for a while, the wallet paying still —, and on again —
 * each kept for the website, about the service.
 */
final class NoticesTest extends DatabaseTestCase
{
    use MeteredServices;

    private Server $server;
    private Plan $plan;
    private User $ali;
    private Subscription $service;
    private UsageWarnings $warnings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->telegram();
        $this->fakePanel();
        $this->server = $this->fakeServer();
        $this->plan = $this->usagePlan($this->server);
        $this->ali = $this->customer(['username' => 'ali']);
        $this->service = $this->meteredService($this->ali, $this->plan, $this->server, 'ali_1');
        $this->warnings = $this->service(UsageWarnings::class);
        // Told below 2 GB at 5,000 Toman a GB: a room of 10,000 Toman over the stop; again past 11,000.
        $this->botSettings('payg', ['payg_warn_gb' => 2, 'payg_least_charge' => '1000', 'payg_stop_balance' => '0']);
    }

    public function testALowWalletIsToldOnceUntilItRoseAgainPastTheLeastCharge(): void
    {
        $this->wallet($this->ali, '8000');
        $this->warnings->check($this->service);

        $notice = Notification::query()->where('type', NoticeType::UsageLow->value)->sole();
        self::assertSame(self::text(BotText::UsageLow, [
            'client' => 'ali_1',
            'balance' => Money::format('8000'),
            'unit_price' => Money::format('5000'),
            'remaining' => Messages::bytes((int) (8000 * Traffic::GIGABYTE / 5000)),
        ]), $notice->text);
        self::assertSame(['subscription', $this->service->id], [$notice->subject_type?->value, $notice->subject_id], 'about the service');
        self::assertContains($notice->text, $this->telegram()->sentTo(self::TELEGRAM_ID));
        self::assertSame(TopUpHandler::START, $this->telegram()->buttonsSentTo(self::TELEGRAM_ID)[0][0]['callback_data'] ?? null, 'a top-up button under it');
        self::assertNotNull($this->service->refresh()->meter_warned_at);

        $this->warnings->check($this->service);
        $this->wallet($this->ali, '10500');
        $this->warnings->check($this->service);
        self::assertSame(1, $this->lows(), 'once');
        self::assertNotNull($this->service->refresh()->meter_warned_at, 'risen, but not past the least charge: not told again yet');

        $this->wallet($this->ali, '11500');
        $this->warnings->check($this->service);
        self::assertNull($this->service->refresh()->meter_warned_at, 'risen past it: ready again');
        self::assertSame(1, $this->lows());

        $this->wallet($this->ali, '3000');
        $this->warnings->check($this->service);
        self::assertSame(2, $this->lows(), 'low again: told again');
    }

    public function testNoReminderForAServiceSwitchedOffNorWithTheReminderOff(): void
    {
        $this->wallet($this->ali, '1000');
        $this->service->forceFill(['meter_off_at' => now(), 'meter_panel_off' => true])->save();
        $this->warnings->check($this->service);
        $this->service->forceFill(['meter_off_at' => null, 'meter_panel_off' => false, 'status' => SubscriptionStatus::Disabled, 'disabled_at' => now()])->save();
        $this->warnings->check($this->service);
        self::assertSame(0, $this->lows(), 'switched off for the balance (that has its own notice), or by support');

        $this->service->forceFill(['status' => SubscriptionStatus::Active, 'disabled_at' => null])->save();
        $this->botSettings('payg', ['payg_warn_gb' => 0]);
        $this->warnings->check($this->service);
        self::assertSame(0, $this->lows(), 'the reminder off');

        $this->botSettings('payg', ['payg_warn_gb' => 2]);
        $this->warnings->check($this->service);
        self::assertSame(1, $this->lows());
    }

    public function testSwitchedOffForTheBalanceAndOnAgainAreTold(): void
    {
        $this->wallet($this->ali, '-2500');
        // Switched off for the wallet, as the meter leaves it.
        $this->service->forceFill(['meter_off_at' => now(), 'meter_off_reason' => Meter::WALLET])->save();
        $this->warnings->switchedOff($this->service);

        $off = Notification::query()->where('type', NoticeType::UsageOff->value)->latest('id')->firstOrFail();
        $need = $this->service(Meter::class)->resumeNeed($this->service->refresh());
        self::assertTrue(Money::isPositive($need), 'the debt and the margin to pay');
        self::assertSame(self::text(BotText::UsageOff, ['client' => 'ali_1', 'balance' => Messages::balance('-2500'), 'need' => Money::format($need)]), $off->text, 'with what a top-up must come to');
        self::assertSame(TopUpHandler::START, $this->telegram()->buttonsSentTo(self::TELEGRAM_ID)[0][0]['callback_data'] ?? null, 'a top-up button under it');

        // The wallet over the stop still, off for the agent's traffic: off for a while, nothing for them to do.
        $this->wallet($this->ali, '20000');
        $this->service->forceFill(['meter_off_reason' => Meter::POOL])->save();
        $this->warnings->switchedOff($this->service);
        self::assertSame(self::text(BotText::UsagePaused, ['client' => 'ali_1']), Notification::query()->where('type', NoticeType::UsageOff->value)->latest('id')->value('text'));
        self::assertSame([], $this->telegram()->buttonsSentTo(self::TELEGRAM_ID), 'no top-up to make');

        $this->warnings->switchedOn($this->service);

        $on = Notification::query()->where('type', NoticeType::UsageOn->value)->sole();
        self::assertSame(self::text(BotText::UsageOn, ['client' => 'ali_1', 'balance' => Money::format('20000')]), $on->text);
        self::assertSame(['subscription', $this->service->id], [$on->subject_type?->value, $on->subject_id]);
    }

    public function testANoticeThatBreaksNeverBreaksTheMeter(): void
    {
        $logs = $this->logs();
        // A row of a shop that is gone: its shop cannot be found to tell anything in.
        $lost = $this->service->replicate();
        $lost->forceFill(['id' => 999_999, 'bot_id' => 4242])->setRelation('bot', null);
        $this->warnings->check($lost);
        $this->warnings->switchedOff($lost);
        $this->warnings->switchedOn($lost);

        self::assertSame(0, Notification::query()->count(), 'nothing told, nothing thrown at the meter');
        self::assertCount(3, array_filter($logs->getRecords(), static fn(LogRecord $record): bool => preg_match('/of service (\{id\}|999999) failed/', $record->message) === 1), 'each logged');
        self::assertSame(0, UsageWarnings::covered('-5.00', '5000.00'));
        self::assertSame(Traffic::GIGABYTE, UsageWarnings::covered('5000.00', '5000.00'));
    }

    private function lows(): int
    {
        return Notification::query()->where('type', NoticeType::UsageLow->value)->count();
    }
}
