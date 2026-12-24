<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Exceptions\ValidationException;
use App\Core\Security\ReadableCode;
use App\Modules\Agency\Services\AgencyStanding;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Enums\PlanBilling;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\Payment;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\DTO\Reward;
use App\Modules\Rewards\Enums\GiftCodeKind;
use App\Modules\Rewards\Enums\GiftCodeRefusal;
use App\Modules\Rewards\Exceptions\GiftCodeRefusedException;
use App\Modules\Rewards\Exceptions\RewardUnavailableException;
use App\Modules\Rewards\Models\GiftCode;
use App\Modules\Rewards\Services\Eligibility;
use App\Modules\Rewards\Services\GiftCodes;
use App\Modules\Rewards\Services\Rewards;
use App\Modules\Rewards\Tasks\GiveGiftsTask;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Support\LocalTime;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;

/**
 * Gift codes: batches of readable unique codes; redeeming once however typed, Toman credited with the take, a plan's service
 * given (the code given back when no server delivers it, or an agent's shop whose selling is suspended gives none), two
 * takers at once, wrong codes rate-limited per customer and network, and shops kept apart.
 */
final class GiftCodesTest extends DatabaseTestCase
{
    private User $ali;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-07 12:00:00');
        $this->withoutQr();
        $this->telegram();
        $this->giftCodesOn();
        $this->ali = $this->customer(['username' => 'ali']);
    }

    public function testABatchIsReadableUniqueAndPrefixed(): void
    {
        $made = $this->codes()->make(['count' => 40, 'kind' => 'wallet', 'amount' => '۵۰٬۰۰۰', 'batch' => 'نوروز ۱۴۰۵', 'prefix' => 'now-ruz', 'expires_on' => '2026-10-20']);

        self::assertSame('نوروز ۱۴۰۵', $made['batch']);
        self::assertCount(40, $made['codes']);
        self::assertCount(40, array_unique($made['codes']));
        foreach ($made['codes'] as $code) {
            self::assertMatchesRegularExpression('/^NOWRUZ[' . ReadableCode::ALPHABET . ']{' . GiftCodes::RANDOM_LENGTH . '}\z/', $code);
        }

        $kept = GiftCode::query()->where('batch', 'نوروز ۱۴۰۵')->get();
        self::assertCount(40, $kept);
        self::assertSame(['50000.00'], $kept->pluck('amount')->unique()->values()->all());
        self::assertSame(GiftCodeKind::Wallet, $kept->firstOrFail()->kind);
        self::assertSame('2026-10-20T20:30:00+00:00', $kept->firstOrFail()->expires_at?->toIso8601String(), "the end of that day in the shop's zone");
    }

    public function testABatchIsRefusedWholeWithEveryReason(): void
    {
        try {
            $this->codes()->make(['count' => 501, 'kind' => 'plan', 'plan_id' => 999, 'batch' => '', 'prefix' => 'سلام', 'expires_on' => '2026-10-01']);
            self::fail('refused');
        } catch (ValidationException $e) {
            self::assertSame(['count', 'plan_id', 'batch', 'prefix', 'expires_on'], array_keys($e->errors()));
        }

        try {
            $this->codes()->make(['count' => 1, 'kind' => 'wallet', 'amount' => '500', 'batch' => 'x']);
            self::fail('refused');
        } catch (ValidationException $e) {
            self::assertSame(['amount'], array_keys($e->errors()));
        }
        self::assertSame(0, GiftCode::query()->count());
    }

    public function testACodesLastDayIsOneTheDatabaseCanKeep(): void
    {
        $make = fn(string $day): array => $this->codes()->make(['count' => 1, 'kind' => 'wallet', 'amount' => '50000', 'batch' => $day, 'expires_on' => $day]);

        $make(LocalTime::LAST_DAY);
        self::assertSame('2038-01-17T20:30:00+00:00', GiftCode::query()->sole()->expires_at?->toIso8601String(), "before MySQL's TIMESTAMP ends (2038-01-19 03:14:07 UTC)");

        foreach (['2038-01-18', '2126-03-01', '9999-12-31'] as $day) {
            try {
                $make($day);
                self::fail("{$day} was taken");
            } catch (ValidationException $e) {
                self::assertSame(['expires_on' => ['تاریخ پایان نمی‌تواند بعد از ۲۸ دی ۱۴۱۶ باشد؛ برای کدهای بدون پایان، آن را خالی بگذارید.']], $e->errors(), 'refused, not a database error');
            }
        }
        self::assertSame(1, GiftCode::query()->count());
    }

    public function testTomanLandInTheWalletOnceTypedAsAPersonTypesIt(): void
    {
        $this->giftCode('NOWRUZ7K3M9QXAPT');

        $redeemed = $this->codes()->redeem($this->ali, ' nowruz-7k3m ۹qxapt ');

        self::assertSame('50000.00', $this->ali->balance());
        self::assertSame('کد هدیه NOWRUZ7K3M9QXAPT', WalletTransaction::query()->where('user_id', $this->ali->id)->sole()->description);
        $code = GiftCode::query()->sole();
        self::assertSame($this->ali->id, $code->redeemed_by);
        self::assertNotNull($code->redeemed_at);
        self::assertSame($code->id, $redeemed->code->id);

        $this->assertRefused(GiftCodeRefusal::Yours, fn() => $this->codes()->redeem($this->ali, 'NOWRUZ7K3M9QXAPT'));
        $this->assertRefused(GiftCodeRefusal::Taken, fn() => $this->codes()->redeem($this->customer(['telegram_id' => 7002]), 'NOWRUZ7K3M9QXAPT'));
        self::assertSame('50000.00', $this->ali->balance(), 'given once');
    }

    public function testOfTwoAtOnceOneTakesIt(): void
    {
        $this->giftCode('TWINCODE2345');
        $sara = $this->customer(['telegram_id' => 7002]);

        $raced = false;
        $refused = $this->whileListening('eloquent.retrieved: ' . GiftCode::class, function () use (&$raced, $sara): void {
            if (!$raced) {
                $raced = true;
                $this->codes()->redeem($sara, 'TWINCODE2345');
            }
        }, function (): ?GiftCodeRefusal {
            try {
                $this->codes()->redeem($this->ali, 'TWINCODE2345');
            } catch (GiftCodeRefusedException $e) {
                return $e->reason;
            }

            return null;
        });

        self::assertSame(GiftCodeRefusal::Taken, $refused, 'the code read free, taken by the other meanwhile');
        self::assertSame(['0.00', '50000.00'], [$this->ali->balance(), $sara->balance()]);
        self::assertSame(1, WalletTransaction::query()->count());
    }

    public function testAPlansServiceIsGivenFreeItsOrderOnTheCode(): void
    {
        $server = $this->sellingServer();
        $plan = $this->plan(['name' => 'یک‌ماهه', 'is_active' => false], $server);
        $this->giftCode('PLANGIFT2345', ['kind' => GiftCodeKind::Plan, 'amount' => null, 'plan_id' => $plan->id]);

        $redeemed = $this->codes()->redeem($this->ali, 'plangift2345');

        $order = $redeemed->given->order ?? self::fail('no order');
        self::assertSame([OrderStatus::Fulfilled, '0.00', OrderPricing::Gift], [$order->status, $order->amount, $order->pricing]);
        self::assertSame($order->id, GiftCode::query()->sole()->order_id);
        self::assertCount(1, FakeProvider::$created, 'a plan kept for gifts, off sale, still given');
        self::assertNotSame([], $this->telegram()->sentTo(self::TELEGRAM_ID), 'its service sent');
    }

    public function testAPlanWhoseDeliveryBrokeIsRedeemedWithItsOrderWaitingForSupport(): void
    {
        $plan = $this->plan([], $this->sellingServer());
        $this->giftCode('PLANGIFT2345', ['kind' => GiftCodeKind::Plan, 'amount' => null, 'plan_id' => $plan->id]);
        FakeProvider::$onCall = static fn() => throw new \RuntimeException('A fault of the shop\'s own.');

        $redeemed = $this->codes()->redeem($this->ali, 'PLANGIFT2345');

        $order = $redeemed->given->order ?? self::fail('no order');
        self::assertSame(OrderStatus::Failed, $order->refresh()->status, 'paid, waiting for support\'s retry');
        $code = GiftCode::query()->sole();
        self::assertSame([$this->ali->id, $order->id], [$code->redeemed_by, $code->order_id], 'taken, its order on it');
    }

    public function testAPlanNoServerDeliversNowLeavesTheCodeAsItWas(): void
    {
        $plan = $this->plan();
        $this->giftCode('PLANGIFT2345', ['kind' => GiftCodeKind::Plan, 'amount' => null, 'plan_id' => $plan->id]);

        $this->assertRefused(GiftCodeRefusal::Unavailable, fn() => $this->codes()->redeem($this->ali, 'PLANGIFT2345'));

        self::assertNull(GiftCode::query()->sole()->redeemed_at, 'still the customer\'s to try later');
    }

    public function testACodeAnotherHeldAndGaveBackMeanwhileIsTakenNotExpired(): void
    {
        $this->giftCode('TWINCODE2345');
        $sara = $this->customer(['telegram_id' => 7002]);
        $code = GiftCode::query()->sole();

        // The other takes it once it is read here, and is given nothing — the code is free again — as this take has failed.
        $asked = 0;
        $refused = $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$asked, $code, $sara): void {
            if (!str_contains($query->sql, self::sqlTable('gift_codes')) || !in_array(++$asked, [1, 3], true)) {
                return;
            }
            GiftCode::query()->whereKey($code->id)->update($asked === 1 ? ['redeemed_by' => $sara->id, 'redeemed_at' => now()] : ['redeemed_by' => null, 'redeemed_at' => null]);
        }, function (): ?GiftCodeRefusal {
            try {
                $this->codes()->redeem($this->ali, 'TWINCODE2345');
            } catch (GiftCodeRefusedException $e) {
                return $e->reason;
            }

            return null;
        });

        self::assertSame(GiftCodeRefusal::Taken, $refused);
        self::assertSame('0.00', $this->ali->balance());
    }

    public function testAPlanThatStopsDeliveringOnceTakenGivesTheCodeBack(): void
    {
        $server = $this->sellingServer();
        $plan = $this->plan([], $server);
        $this->giftCode('PLANGIFT2345', ['kind' => GiftCodeKind::Plan, 'amount' => null, 'plan_id' => $plan->id]);

        // The server switched off the moment the code is taken: the delivery finds no server.
        $refused = $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use ($server): void {
            if (str_starts_with(strtolower($query->sql), 'update ' . self::sqlTable('gift_codes')) && str_contains($query->sql, 'redeemed_by')) {
                Server::query()->whereKey($server->id)->update(['is_active' => false]);
            }
        }, function (): ?GiftCodeRefusedException {
            try {
                $this->codes()->redeem($this->ali, 'PLANGIFT2345');
            } catch (GiftCodeRefusedException $e) {
                return $e;
            }

            return null;
        });

        self::assertSame(GiftCodeRefusal::Unavailable, $refused?->reason);
        self::assertSame(RewardUnavailableException::NO_SERVER, $refused->getMessage());
        $code = GiftCode::query()->sole();
        self::assertNull($code->redeemed_at, 'given back');
        self::assertNull($code->redeemed_by);
    }

    public function testAPlanCodeInAnAgentsShopWhoseSellingIsSuspendedSaysSoAndStaysTheCustomers(): void
    {
        $server = $this->sellingServer();
        $bot = $this->agentBot();
        CurrentBot::run($bot, function () use ($server): void {
            $this->giftCodesOn();
            $this->giftCode('PLANGIFT2345', ['kind' => GiftCodeKind::Plan, 'amount' => null, 'plan_id' => $this->plan([], $server)->id]);
            $this->giftCode('TOMANGIFT234');
        });
        $this->service(AgencyStanding::class)->suspendByHand($bot, null);

        CurrentBot::run($bot->refresh(), function (): void {
            $reza = $this->customer(['telegram_id' => 7003]);
            try {
                $this->codes()->redeem($reza, 'PLANGIFT2345');
                self::fail('a service was given');
            } catch (GiftCodeRefusedException $e) {
                // What the bot's text and the website's 422 on `code` say alike.
                self::assertSame([GiftCodeRefusal::Unavailable, RewardUnavailableException::SUSPENDED], [$e->reason, $e->getMessage()], 'the suspension — no server that cannot deliver it');
            }
            self::assertNull(GiftCode::query()->where('code', 'PLANGIFT2345')->sole()->redeemed_at, "still the customer's for when it sells again");

            $this->codes()->redeem($reza, 'TOMANGIFT234');
            self::assertSame('50000.00', $reza->balance(), 'Toman are still given');
        });
    }

    public function testASuspensionHoldsAtOnceThoughTheShopWasReadBeforeIt(): void
    {
        $server = $this->sellingServer();
        $bot = $this->agentBot();
        $plan = CurrentBot::run($bot, function () use ($server): Plan {
            $this->giftCodesOn();
            $plan = $this->plan([], $server);
            $this->giftCode('PLANGIFT2345', ['kind' => GiftCodeKind::Plan, 'amount' => null, 'plan_id' => $plan->id]);

            return $plan;
        });
        // The bot's poller holds this copy of the shop a while; the main shop suspends its selling meanwhile.
        $kept = Bot::query()->findOrFail($bot->id);
        $this->service(AgencyStanding::class)->suspendByHand($bot, null);

        CurrentBot::run($kept, function () use ($plan): void {
            self::assertTrue(CurrentBot::get()->sells(), 'the copy still says it sells');
            $reza = $this->customer(['telegram_id' => 7003]);
            self::assertSame(['wallet'], array_keys($this->service(Eligibility::class)->givable($reza, ['plan' => Reward::plan($plan), 'wallet' => Reward::wallet(1000)])), 'a wheel offers its Toman alone');
            try {
                $this->service(Rewards::class)->give($reza, Reward::plan($plan), 'test');
                self::fail('a service was given');
            } catch (RewardUnavailableException $e) {
                self::assertSame(RewardUnavailableException::SUSPENDED, $e->getMessage());
            }
            try {
                $this->codes()->redeem($reza, 'PLANGIFT2345');
                self::fail('a service was given');
            } catch (GiftCodeRefusedException $e) {
                self::assertSame([GiftCodeRefusal::Unavailable, RewardUnavailableException::SUSPENDED], [$e->reason, $e->getMessage()]);
            }
        });
    }

    /**
     * The other way round: a shop let sell again since its copy was read gives the plan — the gift, the server choice and
     * the traffic it covers all read the shop afresh, so no «no server» refusal for a shop that sells.
     */
    public function testASellingShopLetSellAgainGivesAPlanThoughTheShopWasReadBeforeIt(): void
    {
        $server = $this->sellingServer();
        $bot = $this->agentBot();
        CurrentBot::run($bot, function () use ($server): void {
            $this->giftCodesOn();
            $this->giftCode('PLANGIFT2345', ['kind' => GiftCodeKind::Plan, 'amount' => null, 'plan_id' => $this->plan([], $server)->id]);
        });
        $standing = $this->service(AgencyStanding::class);
        $standing->suspendByHand($bot, null);
        // The bot's poller holds this copy of the shop, suspended; the main shop lets it sell again meanwhile.
        $kept = Bot::query()->findOrFail($bot->id);
        $standing->resume($bot->refresh());

        CurrentBot::run($kept, function (): void {
            self::assertFalse(CurrentBot::get()->sells(), 'the copy still says it is suspended');
            $reza = $this->customer(['telegram_id' => 7003]);

            $this->codes()->redeem($reza, 'PLANGIFT2345');

            self::assertSame($reza->id, GiftCode::query()->where('code', 'PLANGIFT2345')->sole()->redeemed_by, 'the service given');
        });
    }

    public function testAServiceWhoseOrderCannotBeMadeGivesTheCodeBack(): void
    {
        $plan = $this->plan([], $this->sellingServer());
        $this->giftCode('PLANGIFT2345', ['kind' => GiftCodeKind::Plan, 'amount' => null, 'plan_id' => $plan->id]);

        // The gift's order is refused as it is written (the database went away): no service, nothing given.
        $failed = $this->whileListening('eloquent.creating: ' . Order::class, static fn() => throw new \RuntimeException('The order broke.'), function (): ?\RuntimeException {
            try {
                $this->codes()->redeem($this->ali, 'PLANGIFT2345');
            } catch (\RuntimeException $e) {
                return $e;
            }

            return null;
        });

        self::assertSame('The order broke.', $failed?->getMessage());
        $code = GiftCode::query()->sole();
        self::assertSame([null, null], [$code->redeemed_at, $code->redeemed_by], "still the customer's to try again");
        self::assertSame([], FakeProvider::$created);
    }

    /** @return iterable<string, array{string}> The write the process dies at, and with it everything after */
    public static function deaths(): iterable
    {
        yield 'the code taken, no order yet' => ['orders'];
        yield 'its order made, not settled' => ['payments'];
    }

    #[DataProvider('deaths')]
    public function testAProcessThatDiesOnceThePlansCodeIsTakenLosesNeitherTheCodeNorTheService(string $table): void
    {
        $plan = $this->plan([], $this->sellingServer());
        $this->giftCode('PLANGIFT2345', ['kind' => GiftCodeKind::Plan, 'amount' => null, 'plan_id' => $plan->id]);

        // Dead from that write on, its clean-up too; `over` once the next process is the one at work.
        $process = new \ArrayObject(['dead' => false, 'over' => false]);
        $this->db()->beforeExecuting(static function (string $query) use ($table, $process): void {
            $process['dead'] = $process['dead'] || str_starts_with($query, 'insert into ' . self::sqlTable($table));
            if ($process['dead'] && !$process['over']) {
                throw new \RuntimeException('the process died');
            }
        });
        try {
            $this->codes()->redeem($this->ali, 'PLANGIFT2345');
        } catch (\Throwable) {
            // Its last breath.
        }
        self::assertTrue($process['dead'], 'nothing was cut short');
        $process['over'] = true;

        if (GiftCode::query()->sole()->redeemed_at === null) {
            self::assertSame(0, Order::query()->count(), 'neither taken nor ordered: the customer sends it again');
            $this->codes()->redeem($this->ali, 'PLANGIFT2345');
        } else {
            $this->service(GiveGiftsTask::class)->run();
            self::assertSame([], FakeProvider::$created, 'maybe at work still');
            Carbon::setTestNow(now()->addMinutes(3));
            $this->service(GiveGiftsTask::class)->run();
            $this->service(GiveGiftsTask::class)->run();
        }

        $code = GiftCode::query()->sole();
        $order = Order::query()->sole();
        self::assertSame([$this->ali->id, $order->id, OrderStatus::Fulfilled], [$code->redeemed_by, $code->order_id, $order->status]);
        self::assertCount(1, FakeProvider::$created, 'one service');
    }

    public function testAnOrderThatCannotBeSettledIsCancelledAndItsCodeGivenBack(): void
    {
        $plan = $this->plan([], $this->sellingServer());
        $this->giftCode('PLANGIFT2345', ['kind' => GiftCodeKind::Plan, 'amount' => null, 'plan_id' => $plan->id]);

        $failed = $this->whileListening('eloquent.creating: ' . Payment::class, static fn() => throw new \RuntimeException('The payment broke.'), function (): ?\RuntimeException {
            try {
                $this->codes()->redeem($this->ali, 'PLANGIFT2345');
            } catch (\RuntimeException $e) {
                return $e;
            }

            return null;
        });

        self::assertSame('The payment broke.', $failed?->getMessage());
        $order = Order::query()->sole();
        self::assertSame([OrderStatus::Cancelled, GiftCodes::NOTE_NOT_MADE], [$order->status, $order->notes]);
        $code = GiftCode::query()->sole();
        self::assertSame([null, null, null], [$code->redeemed_at, $code->redeemed_by, $code->order_id]);

        $this->codes()->redeem($this->ali, 'PLANGIFT2345');
        self::assertCount(1, FakeProvider::$created, 'theirs to use again');
    }

    public function testExpiredUnknownAndOffAreRefused(): void
    {
        $this->giftCode('OLDCODE2345', ['expires_at' => now()->subMinute()]);

        $this->assertRefused(GiftCodeRefusal::Expired, fn() => $this->codes()->redeem($this->ali, 'OLDCODE2345'));
        $this->assertRefused(GiftCodeRefusal::Unknown, fn() => $this->codes()->redeem($this->ali, 'NOSUCHCODE22'));
        $this->assertRefused(GiftCodeRefusal::Unknown, fn() => $this->codes()->redeem($this->ali, 'کد فارسی'));
        $this->assertRefused(GiftCodeRefusal::Empty, fn() => $this->codes()->redeem($this->ali, ' - '));

        $this->giftCodesOn(false);
        $this->assertRefused(GiftCodeRefusal::Off, fn() => $this->codes()->redeem($this->ali, 'OLDCODE2345'));
    }

    public function testTenWrongCodesAnHourAndTheCustomerWaits(): void
    {
        $this->giftCode('RIGHTCODE234');
        for ($i = 0; $i < GiftCodes::WRONG_CODES; $i++) {
            $this->assertRefused(GiftCodeRefusal::Unknown, fn() => $this->codes()->redeem($this->ali, "WRONG{$i}", 'net-1'));
        }

        try {
            $this->codes()->redeem($this->ali, 'RIGHTCODE234', 'net-1');
            self::fail('held');
        } catch (TooManyAttemptsException $e) {
            self::assertGreaterThan(0, $e->retryAfter);
        }

        $sara = $this->customer(['telegram_id' => 7002]);
        $this->codes()->redeem($sara, 'RIGHTCODE234', 'net-1');
        self::assertSame('50000.00', $sara->balance(), 'another customer behind the same network: its count is not spent yet');

        Carbon::setTestNow(now()->addHour()->addMinute());
        $this->assertRefused(GiftCodeRefusal::Taken, fn() => $this->codes()->redeem($this->ali, 'RIGHTCODE234', 'net-1'));
    }

    /** Guessing from one address under many accounts is held to the address's own count, each account's far from spent. */
    public function testThirtyWrongCodesFromOneNetworkAndEveryoneBehindItWaits(): void
    {
        $this->giftCode('RIGHTCODE234');
        for ($i = 0; $i < GiftCodes::NETWORK_WRONG_CODES; $i++) {
            $guest = $i % 5 === 0 ? $this->customer(['telegram_id' => 7100 + $i]) : $guest ?? self::fail('no guest');
            $this->assertRefused(GiftCodeRefusal::Unknown, fn() => $this->codes()->redeem($guest, "WRONG{$i}", 'net-1'));
        }

        try {
            $this->codes()->redeem($this->ali, 'RIGHTCODE234', 'net-1');
            self::fail('held');
        } catch (TooManyAttemptsException) {
            self::assertSame('0.00', $this->ali->balance());
        }

        $this->codes()->redeem($this->ali, 'RIGHTCODE234', 'net-2');
        self::assertSame('50000.00', $this->ali->balance(), 'from another network it is taken');
    }

    public function testACodeIsGoodToItsLastSecondAndNotAtItsEnd(): void
    {
        $this->giftCode('LASTSECOND23', ['expires_at' => now()->addSecond()]);
        $this->giftCode('ATITSEND2345', ['expires_at' => now()]);

        $this->assertRefused(GiftCodeRefusal::Expired, fn() => $this->codes()->redeem($this->ali, 'ATITSEND2345'));
        $this->codes()->redeem($this->ali, 'LASTSECOND23');
        self::assertSame('50000.00', $this->ali->balance());
    }

    /** A plan is judged as the code is redeemed, whatever it was when the code was made. */
    public function testAPlanNoLongerGivenFreeLeavesTheCodeAsItWas(): void
    {
        $plan = $this->plan([], $this->sellingServer());
        $this->giftCode('PLANGIFT2345', ['kind' => GiftCodeKind::Plan, 'amount' => null, 'plan_id' => $plan->id]);

        foreach (['kept from the shop by the owner' => ['hidden_by_owner' => true], 'paid as it is used' => ['billing' => PlanBilling::Usage]] as $why => $columns) {
            $plan->forceFill(['hidden_by_owner' => false, 'billing' => PlanBilling::Term, ...$columns])->save();
            $this->assertRefused(GiftCodeRefusal::Unavailable, fn() => $this->codes()->redeem($this->ali, 'PLANGIFT2345'), $why);
            self::assertNull(GiftCode::query()->sole()->redeemed_at, $why);
        }
        self::assertSame([[], 0], [FakeProvider::$created, Order::query()->count()], 'nothing given');
    }

    public function testCodesOfTheShopFoundTheRightOnesCostNothing(): void
    {
        foreach (range(1, GiftCodes::WRONG_CODES + 2) as $i) {
            $this->giftCode("SHOPCODE{$i}AB");
            $this->codes()->redeem($this->ali, "SHOPCODE{$i}AB");
        }

        self::assertSame('600000.00', $this->ali->balance(), 'twelve right codes in a row, none held');
    }

    public function testAnotherShopsCodeIsNoneOfThisShops(): void
    {
        $bot = $this->agentBot();
        CurrentBot::run($bot, function (): void {
            $this->giftCodesOn();
            $this->giftCode('AGENTCODE234');
        });

        $this->assertRefused(GiftCodeRefusal::Unknown, fn() => $this->codes()->redeem($this->ali, 'AGENTCODE234'));

        CurrentBot::run($bot, function (): void {
            $reza = $this->customer(['telegram_id' => 7003]);
            $this->codes()->redeem($reza, 'AGENTCODE234');
            self::assertSame('50000.00', $reza->balance());
        });
    }

    public function testOnlyCodesNobodyTookAreDeleted(): void
    {
        $taken = $this->giftCode('TAKENCODE234', ['redeemed_by' => $this->ali->id, 'redeemed_at' => now()]);
        $free = $this->giftCode('FREECODE2345');
        $this->giftCode('OLDCODE2345', ['expires_at' => now()->subDay()]);
        $this->giftCode('OTHERBATCH23', ['batch' => 'یلدا']);

        try {
            $this->codes()->delete($taken);
            self::fail('kept');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('status', $e->errors());
        }
        $this->codes()->delete($free);
        self::assertSame(1, $this->codes()->deleteUnused('نوروز'), 'the one that ran out; the taken one stays');

        self::assertSame(['OTHERBATCH23', 'TAKENCODE234'], GiftCode::query()->orderBy('code')->pluck('code')->all());
    }

    /** @param \Closure(): mixed $redeem */
    private function assertRefused(GiftCodeRefusal $reason, \Closure $redeem, string $message = ''): void
    {
        try {
            $redeem();
            self::fail("refused: {$reason->value}");
        } catch (GiftCodeRefusedException $e) {
            self::assertSame($reason, $e->reason, $message);
        }
    }

    private function codes(): GiftCodes
    {
        return $this->service(GiftCodes::class);
    }
}
