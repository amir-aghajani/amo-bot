<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Accounts\Services\AccountMerger;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Auth\StaffGrant;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\RefundQuotes;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Subscriptions\Tasks\NextPeriodTask;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Modules\Users\Services\WalletService;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * «بازگشت وجه» with support's delete of a service: what was paid for what it still has — the orders since its term or its
 * traffic count began, as renewals and extras start them, by its customer now, less the cashback they earned —, what is
 * left of each by the shop's rule, less the fee, rounded down (GET /subscriptions/{id}/refund-quote); and the delete that
 * gives it back (`refund_amount`, with the quote it was chosen from: `refund_fingerprint`): within what was paid and as it was
 * seen, worked out again as the service is removed, never for a service that ended, under the `refunds` grant, never for
 * one's own service, credited in the commit that removes the service and never otherwise, each counted order keeping its
 * share — so its payment is never refunded in full after — and the customer told. The walk of usage through the orders
 * and the agents' pool: RefundWalkTest.
 */
final class SubscriptionRefundsTest extends HttpTestCase
{
    private User $ali;
    private Server $server;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-01 12:00:00');
        $this->fakePanel();
        $this->telegram();
        $this->withoutQr();
        $this->loginAsAdmin();

        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali_r']);
        $this->server = $this->sellingServer();
        // 120,000 Toman for 30 days and 30 GB.
        $this->plan = $this->plan([], $this->server);
    }

    public function testAPurchaseAloneGivesBackTheLessOfItsTrafficAndTimeLeft(): void
    {
        $service = $this->running();
        $purchase = $this->sold($service);
        $this->day(10, $service, usedGb: 15);

        self::assertSame([
            'paid' => '120000.00',
            'traffic_left' => 0.5,
            'time_left' => 0.6667,
            'fraction' => 0.5,
            'fee_percent' => 0,
            'amount' => '60000.00',
            'basis' => 'both',
            'reason' => null,
            'synced_at' => $service->refresh()->last_synced_at?->toIso8601String(),
            'fingerprint' => $this->seen($service),
            'orders' => [['id' => $purchase->id, 'type' => 'purchase', 'amount' => '120000.00', 'left' => '0.5000', 'worth' => '60000.00']],
            'gifts' => null,
        ], $this->quoteOverHttp($service), 'half its traffic used, a third of its time: the traffic counts');
    }

    public function testEachRuleAndTheFeeRoundDownToWholeToman(): void
    {
        $service = $this->running();
        $this->sold($service, '100000.00');
        $this->day(10, $service, usedGb: 15);

        self::assertSame(['50000.00', 0.5], $this->amountAndFraction($service), 'both: the less, the traffic');
        $this->botSettings('refunds', ['refund_basis' => 'time']);
        self::assertSame(['66666.00', 0.6667], $this->amountAndFraction($service), 'two thirds of 100,000, rounded down');
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        self::assertSame(['50000.00', 0.5], $this->amountAndFraction($service));
        $this->botSettings('refunds', ['refund_basis' => 'time', 'refund_fee_percent' => 3]);
        $quote = $this->quote($service);
        self::assertSame(['64666.00', 3, 'time'], [$quote['amount'], $quote['fee_percent'], $quote['basis']], '66,666.67 less 3%: 64,666.67, rounded down once');
        $this->botSettings('refunds', ['refund_fee_percent' => 25]);
        self::assertSame('50000.00', $this->quote($service)['amount'], 'two thirds less a quarter: 50,000 exactly, never a Toman short');
    }

    public function testAnExtendRenewalQueuedBehindThePeriodInUseCountsWhole(): void
    {
        $service = $this->running();
        $purchase = $this->sold($service);
        $this->day(20, $service, usedGb: 10);
        $renewal = $this->renewBy($service, RenewalMethod::Extend);

        self::assertNotNull($service->period_ends_at, 'its traffic queued behind the period in use (unused traffic is not carried)');
        $quote = $this->quote($service);
        self::assertSame(['240000.00', 0.8333, 0.6667, '160000.00'], [$quote['paid'], $quote['traffic_left'], $quote['time_left'], $quote['amount']], 'the renewal whole (120,000), the purchase\'s ten days left of thirty (40,000)');
        self::assertSame([$purchase->id, $renewal->id], array_column($quote['orders'], 'id'));
    }

    public function testAQueuedPeriodBegunCountsTheTrafficItBroughtNotWhatThePanelStartedAfresh(): void
    {
        $service = $this->running();
        $this->sold($service);
        $this->day(20, $service, usedGb: 10);
        $this->renewBy($service, RenewalMethod::Extend);
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);

        // The period's end passed, NextPeriodTask yet to run: at most the 30 GB queued are left of the 50.
        $this->day(31, $service, usedGb: 10);
        self::assertSame(['120000.00', 0.5], $this->amountAndFraction($service), 'the renewal\'s 30 GB of the 60 the two orders brought');

        $this->service(NextPeriodTask::class)->run();
        self::assertSame([30 * Traffic::GIGABYTE, 0], [$service->refresh()->traffic_limit_bytes, $service->usedBytes()], 'the panel counts the renewed period afresh');
        $this->day(35, $service, usedGb: 6);

        self::assertSame(['96000.00', 0.4], $this->amountAndFraction($service), '24 GB left of the renewal\'s 30, not of what the panel restarted with');
        $this->botSettings('refunds', ['refund_basis' => 'both']);
        self::assertSame('96000.00', $this->quote($service)['amount'], 'the renewal\'s 25 days of 30 (100,000) and its 24 GB of 30 (96,000): the less');
    }

    public function testAResetTimeRenewalStartsTheTermAfreshAndCarriesTheTraffic(): void
    {
        $service = $this->running();
        $purchase = $this->sold($service);
        $this->day(20, $service, usedGb: 10);
        $renewal = $this->renewBy($service, RenewalMethod::ResetTime);

        self::assertTrue($renewal->reset_term);
        self::assertFalse($renewal->reset_traffic);
        $quote = $this->quote($service);
        self::assertSame(['240000.00', 0.8333, 1.0, 0.5, '120000.00'], [$quote['paid'], $quote['traffic_left'], $quote['time_left'], $quote['fraction'], $quote['amount']], 'the time is the renewal\'s alone, all left (120,000); the traffic both orders\' (200,000): the less');
        self::assertSame([$purchase->id, $renewal->id], array_column($quote['orders'], 'id'));

        $this->botSettings('refunds', ['refund_basis' => 'time']);
        $quote = $this->quote($service);
        self::assertSame(['120000.00', 1.0, '120000.00', [$renewal->id]], [$quote['paid'], $quote['fraction'], $quote['amount'], array_column($quote['orders'], 'id')], 'the purchase\'s days were lost to the reset');
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        self::assertSame(['240000.00', 0.8333, '200000.00'], [$this->quote($service)['paid'], $this->quote($service)['fraction'], $this->quote($service)['amount']], 'its traffic carried over');
    }

    public function testAResetTrafficRenewalStartsTheCountAfreshAndExtendsTheTerm(): void
    {
        $service = $this->running();
        $purchase = $this->sold($service);
        $this->day(20, $service, usedGb: 10);
        $renewal = $this->renewBy($service, RenewalMethod::ResetTraffic);

        self::assertSame([true, false], [$renewal->reset_traffic, $renewal->reset_term]);
        $quote = $this->quote($service);
        self::assertSame(['240000.00', 1.0, 0.6667, '120000.00'], [$quote['paid'], $quote['traffic_left'], $quote['time_left'], $quote['amount']], 'the time both orders\' (160,000); the traffic the renewal\'s alone, all left (120,000): the less');

        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        $quote = $this->quote($service);
        self::assertSame(['120000.00', '120000.00', [$renewal->id]], [$quote['paid'], $quote['amount'], array_column($quote['orders'], 'id')], 'the purchase\'s traffic was lost to the reset');
        $this->botSettings('refunds', ['refund_basis' => 'time']);
        self::assertSame(['240000.00', '160000.00', [$purchase->id, $renewal->id]], [$this->quote($service)['paid'], $this->quote($service)['amount'], array_column($this->quote($service)['orders'], 'id')]);
    }

    public function testExtrasCountAndDevicesGoneWithTheirPeriodDoNot(): void
    {
        $this->extraDevicesOnSale();
        $service = $this->running();
        $this->sold($service);
        $this->day(10, $service, usedGb: 10);
        $traffic = $this->paidExtra($service, ExtraKind::Traffic, 10, '30000');
        $time = $this->paidExtra($service, ExtraKind::Time, 10, '20000');
        $devices = $this->paidExtra($service, ExtraKind::Devices, 1, '10000');

        $quote = $this->quote($service);
        self::assertSame(['180000.00', 0.75, 0.75, '140000.00'], [$quote['paid'], $quote['traffic_left'], $quote['time_left'], $quote['amount']], '30 GB left of 40, 30 days of 40: the extras bought now whole (60,000), the purchase\'s 20 GB and 20 days of 30 (80,000)');
        self::assertSame([['extra_traffic', '30000.00'], ['extra_time', '20000.00'], ['extra_devices', '10000.00']], array_map(static fn(array $order): array => [$order['type'], $order['amount']], array_slice($quote['orders'], 1)));

        // The device limit went back to a package's since (a renewed period began): the devices went with their period.
        $service->forceFill(['ip_limit_reset_at' => now()->addMinute()])->save();
        $quote = $this->quote($service);
        self::assertSame(['170000.00', '130000.00'], [$quote['paid'], $quote['amount']]);
        self::assertNotContains($devices->id, array_column($quote['orders'], 'id'));
        self::assertContains($traffic->id, array_column($quote['orders'], 'id'));
        self::assertContains($time->id, array_column($quote['orders'], 'id'));
    }

    public function testOrdersFromBeforeTheServiceChangedHandsNeverCount(): void
    {
        $service = $this->running();
        $this->sold($service);
        $sara = $this->customer(['telegram_id' => 1002, 'username' => 'sara']);
        $service->forceFill(['user_id' => $sara->id])->save();
        $this->day(1, $service->refresh(), usedGb: 0);

        self::assertSame(['0.00', []], [$this->quote($service)['paid'], $this->quote($service)['orders']], 'Ali\'s purchase is no money of Sara\'s');

        $renewal = $this->renewBy($service, RenewalMethod::Extend);
        $quote = $this->quote($service);
        self::assertSame(['120000.00', [$renewal->id]], [$quote['paid'], array_column($quote['orders'], 'id')], 'her own renewal counts');
    }

    public function testAServiceWithNothingPaidHasNothingToGiveBack(): void
    {
        $claimed = $this->mirrored($this->claimedSubscription($this->ali, $this->server, 'hand_made'));
        self::assertSame(['paid' => '0.00', 'traffic_left' => 1.0, 'time_left' => 1.0, 'fraction' => 0.0, 'fee_percent' => 0, 'amount' => '0.00', 'basis' => 'both', 'reason' => 'nothing_paid', 'synced_at' => $claimed->refresh()->last_synced_at?->toIso8601String(), 'fingerprint' => $this->seen($claimed), 'orders' => [], 'gifts' => null], $this->quoteOverHttp($claimed), 'added by its link: no order');

        $gift = $this->running('ali_2');
        $this->sold($gift, '0.00', ['pricing' => OrderPricing::Gift]);
        self::assertSame('0.00', $this->quote($gift)['paid'], 'given free');

        $response = $this->postJson("/api/admin/subscriptions/{$claimed->id}/delete", ['refund_amount' => '1000', 'refund_fingerprint' => $this->seen($claimed)]);
        $this->assertRefusedUnder('refund_amount', SubscriptionActions::NOTHING_PAID, $response);
        self::assertTrue(Subscription::query()->whereKey($claimed->id)->exists());
        self::assertSame([], FakeProvider::$deleted, 'refused before its panel is asked');
        self::assertSame(204, $this->postJson("/api/admin/subscriptions/{$claimed->id}/delete", ['refund_amount' => '0'])->getStatusCode(), '0: no refund asked');
    }

    public function testTheCashbackAnOrderEarnedComesOff(): void
    {
        $this->cashbackOn();
        $this->cashbackRule(10);
        $order = $this->buy($this->ali, $this->plan, $this->server);
        $service = $order->refresh()->subscription ?? self::fail('No service delivered.');

        self::assertSame('12000.00', $this->ali->balance(), 'the cashback earned');
        $quote = $this->quote($service);
        self::assertSame(['108000.00', '108000.00', '108000.00'], [$quote['paid'], $quote['orders'][0]['amount'], $quote['amount']], 'never connected: all of it left, less the cashback');
    }

    public function testUnlimitedTrafficOrNoEndLeavesTheOtherShareAlone(): void
    {
        $unlimited = $this->running('ali_1', $this->plan(['traffic_gb' => 0], $this->server));
        $this->sold($unlimited);
        $this->day(10, $unlimited, usedGb: 25);
        $quote = $this->quote($unlimited);
        self::assertSame([null, 0.6667, '80000.00'], [$quote['traffic_left'], $quote['time_left'], $quote['amount']], 'unlimited traffic: the time alone');

        $endless = $this->running('ali_2', $this->plan(['duration_hours' => 0], $this->server));
        $this->sold($endless);
        $this->used($endless, 12);
        $quote = $this->quote($endless);
        self::assertSame([0.6, null, '72000.00'], [$quote['traffic_left'], $quote['time_left'], $quote['amount']], 'no end: the traffic alone');

        $this->botSettings('refunds', ['refund_basis' => 'time']);
        self::assertSame(['120000.00', 0.0, '0.00', 'not_counted'], [$this->quote($endless)['paid'], $this->quote($endless)['fraction'], $this->quote($endless)['amount'], $this->quote($endless)['reason']], 'the rule counts the time, and it never ends: nothing');
    }

    public function testAServiceNeverConnectedHasAllOfItsTimeLeft(): void
    {
        $service = $this->running('ali_1', null, ['starts_at' => null, 'expires_at' => null]);
        $this->sold($service);

        $quote = $this->quote($service);
        self::assertSame([1.0, 1.0, '120000.00'], [$quote['time_left'], $quote['fraction'], $quote['amount']]);
    }

    public function testTheDeleteGivesBackWhatSupportChoseAndTellsTheCustomer(): void
    {
        $service = $this->running();
        $purchase = $this->sold($service);
        $this->day(10, $service, usedGb: 10);
        $extra = $this->paidExtra($service, ExtraKind::Traffic, 10, '30000');
        self::assertSame('150000.00', $this->quote($service)['paid']);

        // Support gives back less than what was paid, its own choice.
        $response = $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['note' => 'درخواست خود مشتری', 'refund_amount' => '۹۹٬۹۹۹', 'refund_fingerprint' => $this->seen($service)]);

        self::assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        self::assertFalse(Subscription::query()->whereKey($service->id)->exists());
        self::assertSame('99999.00', $this->ali->balance());
        $line = WalletTransaction::query()->where('user_id', $this->ali->id)->latest('id')->firstOrFail();
        self::assertSame(sprintf(RefundQuotes::LINE, 'ali_1', Money::format('150000')), $line->description);
        self::assertSame(['72726.00', '27273.00'], [$purchase->refresh()->refunded_amount, $extra->refresh()->refunded_amount], 'its share kept on each: by what each is worth now (the purchase 80,000, the extra 30,000), what rounding leaves on the newest');
        self::assertSame([
            self::text(BotText::ServiceDeletedBySupport, ['client' => 'ali_1', 'note' => self::text(BotText::AdminNote, ['comment' => 'درخواست خود مشتری']) . self::text(BotText::ServiceDeletedRefund, ['amount' => Money::format('99999')])]),
        ], $this->telegram()->sentTo(1001), 'the amount in the delete notice');

        // An ended service gives nothing back: its quote says why, and money with its delete is refused.
        $this->telegram()->reset();
        $ended = $this->running('ali_2', null, ['status' => SubscriptionStatus::Expired, 'expires_at' => now()->subDay()]);
        $this->sold($ended, '50000.00');
        self::assertSame(['50000.00', '0.00', 'ended'], [$this->quote($ended)['paid'], $this->quote($ended)['amount'], $this->quote($ended)['reason']]);
        $this->assertRefusedUnder('refund_amount', SubscriptionActions::ENDED, $this->postJson("/api/admin/subscriptions/{$ended->id}/delete", ['refund_amount' => '50000', 'refund_fingerprint' => $this->seen($ended)]));
        self::assertTrue(Subscription::query()->whereKey($ended->id)->exists());
        self::assertSame(204, $this->postJson("/api/admin/subscriptions/{$ended->id}/delete", [])->getStatusCode());
        self::assertSame([[], '99999.00'], [$this->telegram()->sentTo(1001), $this->ali->balance()], 'nobody told of an ended service deleted with nothing back');
    }

    public function testTheAmountIsWholeTomanWithinWhatWasPaid(): void
    {
        $service = $this->running();
        $this->sold($service);

        $seen = $this->seen($service);
        foreach (['abc', '1.5', '-10', '1000 ریال'] as $amount) {
            $this->assertRefusedUnder('refund_amount', SubscriptionActions::REFUND_NOT_WHOLE, $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['refund_amount' => $amount, 'refund_fingerprint' => $seen]));
        }
        foreach (['120001', '5000000000', '99999999999999999'] as $amount) {
            $above = $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['refund_amount' => $amount, 'refund_fingerprint' => $seen]);
            $this->assertRefusedUnder('refund_amount', sprintf(SubscriptionActions::ABOVE_PAID, Money::format('120000')), $above);
        }
        $this->assertRefusedUnder('refund_fingerprint', SubscriptionActions::QUOTE_UNSEEN, $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['refund_amount' => '1000']));
        foreach (['120000.00', 'ABCDEFGHIJ', substr($seen, 1), $seen . '0', ' ' . $seen, 'abc'] as $forged) {
            self::assertSame(['refund_fingerprint' => [SubscriptionActions::QUOTE_UNSEEN]], $this->refusedWith(fn() => $this->service(SubscriptionActions::class)->delete($service->refresh(), $this->panelActor(), null, false, giveBack: '1000', fingerprint: $forged)), "a bot button's «{$forged}» is no quote's fingerprint");
        }
        self::assertSame([], FakeProvider::$deleted, 'the panel was not asked');
        self::assertSame('0.00', $this->ali->balance());

        self::assertSame(204, $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['refund_amount' => '120000.00', 'refund_fingerprint' => $seen])->getStatusCode(), 'all of it, at most');
        self::assertSame('120000.00', $this->ali->balance());
    }

    public function testAWebsiteAdminGivesMoneyBackOnlyWithTheRefundsGrantAndNeverForTheirOwn(): void
    {
        $website = $this->website();
        $sara = $this->customer(['telegram_id' => 7001, 'username' => 'sara']);
        $this->loginAsStaff($website, $sara);
        $website->forceFill(['staff_grants' => [StaffGrant::Delete->value]])->save();
        $service = $this->running();
        $this->sold($service);
        $api = fn(string $path): string => $this->storeApi($website, '/admin' . $path);

        self::assertSame('120000.00', $this->decode($this->get($api("/subscriptions/{$service->id}/refund-quote")))['quote']['amount'], 'the quote under the delete\'s grant');
        $refused = $this->postJson($api("/subscriptions/{$service->id}/delete"), ['refund_amount' => '1000', 'refund_fingerprint' => $this->seen($service)]);
        self::assertSame([403, ActorRefusedException::REFUNDS_NOT_GRANTED], [$refused->getStatusCode(), $this->decode($refused)['message']]);
        self::assertTrue(Subscription::query()->whereKey($service->id)->exists());

        $website->forceFill(['staff_grants' => [StaffGrant::Delete->value, StaffGrant::Refunds->value]])->save();
        $hers = $this->running('sara_1', null, ['user_id' => $sara->id]);
        $this->sold($hers, overrides: ['user_id' => $sara->id]);
        $own = $this->postJson($api("/subscriptions/{$hers->id}/delete"), ['refund_amount' => '1000', 'refund_fingerprint' => $this->seen($hers)]);
        self::assertSame([403, ActorRefusedException::OWN_SERVICE], [$own->getStatusCode(), $this->decode($own)['message']]);

        self::assertSame(204, $this->postJson($api("/subscriptions/{$service->id}/delete"), ['refund_amount' => '1000', 'refund_fingerprint' => $this->seen($service)])->getStatusCode());
        self::assertSame('1000.00', $this->ali->balance());
        self::assertSame('0.00', $sara->balance());
    }

    public function testNoMoneyMovesUnlessTheDeleteCommits(): void
    {
        $service = $this->running();
        $purchase = $this->sold($service);
        FakeProvider::$down = [$this->server->id];

        self::assertSame(502, $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['refund_amount' => '50000', 'refund_fingerprint' => $this->seen($service)])->getStatusCode());
        self::assertSame(['0.00', null], [$this->ali->balance(), $purchase->refresh()->refunded_amount], 'the panel failed: nothing given');

        self::assertSame(204, $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['refund_amount' => '50000', 'refund_fingerprint' => $this->seen($service), 'leave_panel' => true])->getStatusCode());
        self::assertSame(['50000.00', '50000.00'], [$this->ali->balance(), $purchase->refresh()->refunded_amount], 'deleted without its panel: given in that commit');

        // An order opened while the panel deleted the client keeps the service: nothing given.
        FakeProvider::$down = [];
        $kept = $this->running('ali_2');
        $sale = $this->sold($kept);
        $renewal = null;
        FakeProvider::$onCall = function (int $server, string $call) use ($kept, &$renewal): void {
            if ($call === 'deleteClient' && $renewal === null) {
                $renewal = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['type' => OrderType::Renewal, 'subscription_id' => $kept->id]);
            }
        };
        $seen = $this->seen($kept);
        $response = $this->postJson("/api/admin/subscriptions/{$kept->id}/delete", ['refund_amount' => '50000', 'refund_fingerprint' => $seen]);
        self::assertNotNull($renewal);
        $this->assertRefusedUnder('status', sprintf(SubscriptionActions::OPEN_ORDER, $renewal->id), $response);
        self::assertSame(['50000.00', null], [$this->ali->balance(), $sale->refresh()->refunded_amount]);
        self::assertSame(SubscriptionStatus::Deleted, $kept->refresh()->status, 'kept, its client gone from the panel');
    }

    public function testMoneyGivenBackGoesToTheAccountThatStaysWhenItsCustomersIsMergedAwayMeanwhile(): void
    {
        $service = $this->running();
        $purchase = $this->sold($service);
        $stays = $this->webCustomer();
        $stays->forceFill(['created_at' => now()->subYear()])->save();
        $merged = false;
        FakeProvider::$onCall = function (int $server, string $call) use ($stays, &$merged): void {
            if ($call === 'deleteClient' && !$merged) {
                $merged = true;
                $this->service(AccountMerger::class)->merge($stays, $this->ali, 'root');
            }
        };

        $response = $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['refund_amount' => '50000', 'refund_fingerprint' => $this->seen($service)]);

        self::assertTrue($merged);
        self::assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        self::assertFalse(Subscription::query()->whereKey($service->id)->exists());
        self::assertSame(['50000.00', '50000.00'], [$stays->refresh()->balance(), $purchase->refresh()->refunded_amount], 'given to the account that has the service now');
        self::assertSame([$stays->id], Notification::query()->where('type', NoticeType::ServiceDeleted->value)->pluck('user_id')->all(), 'and told there');
    }

    public function testAServiceReadBeforeItsCustomersAccountWasMergedAwayIsQuotedAsTheOneThatStaysHasIt(): void
    {
        $service = $this->running();
        $this->sold($service);
        $seen = $this->seen($service);
        $stays = $this->webCustomer();
        $stays->forceFill(['created_at' => now()->subYear()])->save();
        $read = Subscription::query()->with('user')->findOrFail($service->id);

        $this->service(AccountMerger::class)->merge($stays, $this->ali, 'root');
        $this->service(SubscriptionActions::class)->delete($read, $this->panelActor(), null, false, giveBack: '50000', fingerprint: $seen);

        self::assertFalse(Subscription::query()->whereKey($service->id)->exists());
        self::assertSame('50000.00', $stays->refresh()->balance());
    }

    public function testWhatWasPaidChangingMeanwhileKeepsTheService(): void
    {
        $service = $this->running();
        $this->sold($service);
        $this->day(1, $service, usedGb: 0);
        $renewal = $this->renewBy($service, RenewalMethod::Extend);
        self::assertSame(['240000.00', '236000.00'], [$this->quote($service)['paid'], $this->quote($service)['amount']]);
        $seen = $this->seen($service);

        // The renewal's payment is refunded while the panel deletes the client.
        FakeProvider::$onCall = static function (int $server, string $call) use ($renewal): void {
            if ($call === 'deleteClient') {
                Order::query()->whereKey($renewal->id)->update(['status' => OrderStatus::Refunded->value]);
            }
        };
        $response = $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['refund_amount' => '100000', 'refund_fingerprint' => $seen]);

        $this->assertRefusedUnder('refund_amount', sprintf(SubscriptionActions::QUOTE_CHANGED, Money::format('120000'), Money::format('116000')), $response);
        self::assertSame(SubscriptionStatus::Deleted, $service->refresh()->status, 'kept, its client gone from the panel');
        self::assertSame('0.00', $this->ali->balance());

        FakeProvider::$onCall = null;
        // Asked again with the old sum: refused before anything.
        $this->assertRefusedUnder('refund_amount', sprintf(SubscriptionActions::QUOTE_STALE, Money::format('120000'), Money::format('116000')), $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['refund_amount' => '100000', 'refund_fingerprint' => $seen]));
        self::assertSame(204, $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['refund_amount' => '100000', 'refund_fingerprint' => $this->seen($service)])->getStatusCode(), 'asked again with the quote as it is now');
        self::assertSame('100000.00', $this->ali->balance());
    }

    public function testAQuoteSeenBeforeARenewalIsRefused(): void
    {
        $service = $this->running();
        $this->sold($service);
        $this->day(10, $service, usedGb: 15);
        $seen = $this->quote($service);
        self::assertSame(['120000.00', '60000.00'], [$seen['paid'], $seen['amount']]);
        $renewal = $this->renewBy($service, RenewalMethod::Extend);

        // The quoted amount, chosen of the purchase alone, would have spread over the renewal too.
        $response = $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['refund_amount' => $seen['amount'], 'refund_fingerprint' => $seen['fingerprint']]);

        $this->assertRefusedUnder('refund_amount', sprintf(SubscriptionActions::QUOTE_STALE, Money::format('240000'), Money::format('180000')), $response);
        self::assertSame([[], null, '0.00'], [FakeProvider::$deleted, $renewal->refresh()->refunded_amount, $this->ali->balance()], 'refused before the panel: nothing marked, nothing given');
        self::assertTrue(Subscription::query()->whereKey($service->id)->exists());
    }

    public function testAnAgentsCustomerIsCreditedInTheAgentsShop(): void
    {
        $bot = $this->agentBot();
        [$customer, $service, $purchase] = CurrentBot::run($bot, function (): array {
            $customer = $this->customer(['telegram_id' => 2001, 'username' => 'reza']);
            $service = $this->mirrored($this->subscription($customer, $this->plan(['name' => 'پلن نماینده'], $this->server), $this->server, 'reza_1'));

            return [$customer, $service, $this->sold($service, '80000.00', ['user_id' => $customer->id])];
        });
        $pool = $bot->refresh()->trafficBalance();
        $this->loginAsAgent($bot);

        self::assertSame('80000.00', $this->decode($this->get("/api/agent/subscriptions/{$service->id}/refund-quote"))['quote']['amount']);
        $seen = $this->decode($this->get("/api/agent/subscriptions/{$service->id}/refund-quote"))['quote']['fingerprint'];
        self::assertSame(204, $this->postJson("/api/agent/subscriptions/{$service->id}/delete", ['refund_amount' => '80000', 'refund_fingerprint' => $seen])->getStatusCode());

        $line = WalletTransaction::query()->withoutGlobalScopes()->where('user_id', $customer->id)->latest('id')->firstOrFail();
        self::assertSame([$bot->id, '80000.00'], [(int) $line->bot_id, $line->balance_after], 'the customer\'s wallet in the agent\'s shop');
        self::assertSame('80000.00', Order::query()->withoutGlobalScopes()->findOrFail($purchase->id)->refunded_amount);
        self::assertSame($pool, $bot->refresh()->trafficBalance(), 'an order that drew nothing from the pool gives nothing back to it (RefundWalkTest: one that did)');
    }

    public function testAFullRefundIsRefusedOnceAProratedOneCountedTheOrder(): void
    {
        $order = $this->buy($this->ali, $this->plan, $this->server);
        $service = $order->refresh()->subscription ?? self::fail('No service delivered.');
        $payment = $order->payments()->firstOrFail();

        self::assertSame(204, $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['refund_amount' => '60000', 'refund_fingerprint' => $this->seen($service)])->getStatusCode());
        self::assertFalse($this->service(PaymentActions::class)->allowed($payment->refresh())['refund'], 'not offered');
        $this->assertRefusedUnder('status', PaymentActions::PRORATED, $this->postJson("/api/admin/payments/{$payment->id}/refund", []));
        self::assertSame('60000.00', $this->ali->balance(), 'given back once');

        // A refund judged on the payment as it was read before the delete is refused under the order's lock all the same.
        $another = $this->buy($this->ali, $this->plan, $this->server);
        $read = $another->payments()->firstOrFail();
        $read->order->refresh();
        $anotherService = $another->refresh()->subscription ?? self::fail('No service delivered.');
        self::assertSame(204, $this->postJson("/api/admin/subscriptions/{$anotherService->id}/delete", ['refund_amount' => '10000', 'refund_fingerprint' => $this->seen($anotherService)])->getStatusCode());
        self::assertTrue($this->service(PaymentActions::class)->allowed($read)['refund'], 'read before the delete: it looks refundable');
        self::assertSame(['status' => [PaymentActions::PRORATED]], $this->refusedWith(fn() => $this->service(PaymentActions::class)->refund($read, $this->panelActor(), null)));
        self::assertSame('70000.00', $this->ali->balance(), 'given back once');
        self::assertSame(OrderStatus::Fulfilled, $another->refresh()->status);

        // Deleted without money given back, its payment is refunded in full as before.
        $other = $this->buy($this->ali, $this->plan, $this->server);
        $otherService = $other->refresh()->subscription ?? self::fail('No service delivered.');
        self::assertSame(204, $this->postJson("/api/admin/subscriptions/{$otherService->id}/delete", [])->getStatusCode());
        self::assertSame(200, $this->postJson("/api/admin/payments/{$other->payments()->firstOrFail()->id}/refund", [])->getStatusCode());
        self::assertSame('190000.00', $this->ali->balance());
    }

    /**
     * An active service of `$plan` (the shop's one-month plan unless another is given), connected now: its term and
     * traffic counted from this moment — `$overrides` its columns —, its client on the fake panel as the row has it.
     *
     * @param array<string, mixed> $overrides
     */
    private function running(string $name = 'ali_1', ?Plan $plan = null, array $overrides = []): Subscription
    {
        return $this->mirrored($this->subscription($this->ali, $plan ?? $this->plan, $this->server, $name, $overrides));
    }

    /**
     * The purchase that sold the service, delivered now at `$amount` (the plan's price unless told), with what its delivery
     * keeps of the package it delivered.
     *
     * @param array<string, mixed> $overrides
     */
    private function sold(Subscription $service, ?string $amount = null, array $overrides = []): Order
    {
        $plan = $service->plan ?? $this->plan;

        return $this->purchaseOrder($this->ali, $plan, $this->server, $overrides + [
            'status' => OrderStatus::Fulfilled,
            'subscription_id' => $service->id,
            'amount' => $amount ?? $plan->price,
            'fulfilled_at' => now(),
            'delivered_bytes' => $plan->trafficBytes(),
            'delivered_hours' => $plan->duration_hours,
        ]);
    }

    /** `$days` days after the test began, the service having used `$usedGb` GB of its traffic count by then. */
    private function day(int $days, Subscription $service, int $usedGb): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-01 12:00:00')->addDays($days));
        $this->used($service, $usedGb);
    }

    /** The service having used `$gb` GB of its traffic count — its row and its client on the fake panel. */
    private function used(Subscription $service, int $gb): void
    {
        $service->forceFill(['upload_bytes' => 0, 'download_bytes' => $gb * Traffic::GIGABYTE])->save();
        FakeProvider::mirror($service);
    }

    /** A renewal of the service on the shop's plan by `$method`, paid from the wallet and delivered; the service read again. */
    private function renewBy(Subscription $service, RenewalMethod $method): Order
    {
        $this->service(WalletService::class)->credit($service->user, $this->plan->price, 'test');
        $order = $this->service(OrderService::class)->createRenewal($service->user, $service, $this->plan, $method);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        $service->refresh();

        return $order;
    }

    /**
     * What GET /subscriptions/{id}/refund-quote answers now — asked of the service itself: the days these tests pass
     * would leave the panel's session idle.
     *
     * @return array<string, mixed>
     */
    private function quote(Subscription $service): array
    {
        return $this->service(RefundQuotes::class)->quote($service->refresh())->toArray();
    }

    /** The fingerprint of what deleting the service would give back now: what a delete with money given back sends. */
    private function seen(Subscription $service): string
    {
        return $this->service(RefundQuotes::class)->quote($service->refresh())->fingerprint;
    }

    /**
     * GET /subscriptions/{id}/refund-quote, as the owner's panel reads it.
     *
     * @return array<string, mixed>
     */
    private function quoteOverHttp(Subscription $service): array
    {
        $response = $this->get("/api/admin/subscriptions/{$service->id}/refund-quote");
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $quote = $this->decode($response)['quote'];
        // JSON keeps no 1.0 apart from 1: the shares read as the numbers they are.
        foreach (['traffic_left', 'time_left', 'fraction'] as $share) {
            $quote[$share] = $quote[$share] === null ? null : (float) $quote[$share];
        }

        return $quote;
    }

    /** @return array{mixed, mixed} The quote's amount and fraction. */
    private function amountAndFraction(Subscription $service): array
    {
        $quote = $this->quote($service);

        return [$quote['amount'], $quote['fraction']];
    }
}
