<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Services\UsageWarnings;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;

/**
 * What the doors ask of a metered service: what its customer must add for one their wallet switched off to run again
 * (Meter::resumeNeed(): to the stop line and the least charge, with what it owes; nothing while it runs, or is off for
 * another reason), and whether their wallet runs low for it (UsageWarnings::isLow(): the low-balance reminder's rule).
 */
final class MeterHelpersTest extends DatabaseTestCase
{
    use MeteredServices;

    private User $ali;
    private Server $server;
    private Plan $plan;
    private Meter $meter;
    private UsageWarnings $warnings;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->server = $this->sellingServer();
        $this->plan = $this->usagePlan($this->server);
        $this->ali = $this->customer(['username' => 'ali']);
        $this->botSettings('payg', ['payg_enabled' => true, 'payg_stop_balance' => '0', 'payg_least_charge' => '1000', 'payg_warn_gb' => 2]);
        $this->meter = $this->service(Meter::class);
        $this->warnings = $this->service(UsageWarnings::class);
    }

    public function testWhatATopUpMustBringIsTheGapToTheMarginInWholeToman(): void
    {
        $this->wallet($this->ali, '-250.50');
        $off = $this->metered('ali_1', ['meter_off_at' => Carbon::now(), 'meter_off_reason' => Meter::WALLET]);

        self::assertSame('1251', $this->meter->resumeNeed($off), '1,250.50 to the margin, in whole Toman');
        $this->wallet($this->ali, '-2500');
        self::assertSame('3500', $this->meter->resumeNeed($off), 'whole Toman already: none more');
        $this->wallet($this->ali, '-250.50');

        $off->forceFill(['meter_unbilled_bytes' => intdiv(Traffic::GIGABYTE, 8)])->save();
        self::assertSame('1876', $this->meter->resumeNeed($off->refresh()), 'with the 625 Toman it owes');

        $this->wallet($this->ali, '999');
        self::assertSame('626', $this->meter->resumeNeed($off->refresh()), 'a Toman to the margin, with what it owes');

        // What a list worked out of its customers' wallets is taken as given.
        self::assertSame('626', $this->meter->resumeNeed($off, Meter::walletLeft($this->ali)));
        self::assertSame('100', $this->meter->resumeNeed($off, '900.00'));
    }

    public function testNothingIsNeededWhileItRunsOrIsOffForAnotherReason(): void
    {
        $this->wallet($this->ali, '-100');

        self::assertSame('0', $this->meter->resumeNeed($this->metered('ali_1')), 'it runs');
        self::assertSame('0', $this->meter->resumeNeed($this->metered('ali_2', ['meter_off_at' => Carbon::now(), 'status' => SubscriptionStatus::Disabled])), 'support switched it off');
        $this->wallet($this->ali, '5000');
        self::assertSame('0', $this->meter->resumeNeed($this->metered('ali_3', ['meter_off_at' => Carbon::now(), 'meter_off_reason' => Meter::WALLET])), 'the wallet pays for it again: the next run switches it on');
        self::assertSame('0', $this->meter->resumeNeed($this->subscription($this->ali, $this->plan([], $this->server), $this->server, 'ali_4')), 'not metered');
    }

    public function testTheWalletRunsLowByTheRemindersRule(): void
    {
        $service = $this->metered('ali_1');

        $this->wallet($this->ali, '8000');
        self::assertTrue($this->warnings->isLow($service), 'under 2 GB at 5,000 Toman');
        self::assertTrue($this->warnings->isLow($service, '9999.00'), 'a wallet a list worked out, as given');
        $this->wallet($this->ali, '10000');
        self::assertFalse($this->warnings->isLow($service), 'exactly 2 GB');
        $this->wallet($this->ali, '0');
        self::assertFalse($this->warnings->isLow($service), 'nothing left: it is off, not low');

        $this->wallet($this->ali, '8000');
        self::assertFalse($this->warnings->isLow($this->metered('ali_2', ['meter_off_at' => Carbon::now()])), 'off for the balance');
        $this->botSettings('payg', ['payg_warn_gb' => 0]);
        self::assertFalse($this->warnings->isLow($service), 'the reminder is off');
    }

    /**
     * A metered service of Ali's, the meter's columns as `$meter` says.
     *
     * @param array<string, mixed> $meter
     */
    private function metered(string $name, array $meter = []): Subscription
    {
        $service = $this->subscription($this->ali, $this->plan, $this->server, $name, ['metered' => true, 'meter_gb_price' => '5000.00']);
        $service->forceFill($meter)->save();

        return $service->refresh();
    }
}
