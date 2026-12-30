<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Scheduling\Budget;
use App\Core\Security\RateLimiter;
use App\Modules\Admin\Api\PaymentsController;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Payments\Contracts\FindsLateMoney;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\DTO\SeenTransfer;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Enums\UnverifiedHold;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Exceptions\PaymentHeldException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\CoinTransfers;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentDirectory;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Settings\Services\Settings;
use App\Modules\Store\Exceptions\CheckoutRefusedException;
use App\Modules\Store\Presenters\OrderPresenter;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Support\Persian;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\HttpTestCase;
use Tests\Support\ChainDriver;
use Tests\Support\PaysOnChain;

/**
 * Money and hashes that come after the shop's asks for a payment ended, made straight on a blockchain, as the task deals
 * with them by itself: a transfer its gateway finds late settles its payment, or is reported when that was settled; a hash
 * is asked about for a day, whatever became of the payment, and support has it when the network never answered; and what
 * the customer and support are told of each.
 */
final class LateCoinPaymentTest extends HttpTestCase
{
    use PaysOnChain;

    private const OTHER_HASH = 'aa2d4206c03a883dd9066d920c5a6d2a0b2b9f1e3f1d5e0c4b7a69788f1a2b3c';

    private ChainDriver $chain;
    private User $customer;
    private PaymentMethod $method;

    protected function setUp(): void
    {
        parent::setUp();

        $this->chain = $this->onChain();
        $this->telegram();
        $this->config(['app.url' => 'https://shop.example']);
        $this->reportGroup();
        $this->customer = $this->customer();
        $this->method = $this->chainMethod();
    }

    // Money found late

    public function testMoneyThatCameAfterTheAsksEndedSettlesItsPayment(): void
    {
        $payment = $this->givenUpOn();
        $asked = count($this->chain->asked);
        $this->travel(10);
        self::assertCount($asked, $this->chain->asked, 'given up on: not asked about any more');

        $this->chain->arrived = static fn(): array => [$payment->id];
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::paid(self::HASH);
        $this->travel(1);

        self::assertSame([PaymentStatus::Paid, self::HASH, '50000.00'], [$payment->refresh()->status, $payment->reference, $this->customer->refresh()->balance()]);
        self::assertSame([1, []], [$this->notices(NoticeType::PaymentSettled), $this->reported()], 'named again once settled by it: nothing new');
    }

    /** As of a second word after settlement: reported, never settled again, and asked about with nothing named. */
    public function testMoneyFoundForASettledPaymentIsReportedOnceAndSettlesNothing(): void
    {
        $payment = $this->opened();
        $this->give($payment, static fn(): OnlineVerdict => OnlineVerdict::paid(self::HASH));
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        // Its gateway takes the second transfer for the payment as it answers of it, and names it no more.
        $owed = [$payment->id];
        $this->chain->arrived = static function () use (&$owed): array {
            return $owed;
        };
        $this->chain->verdict = static function () use (&$owed): OnlineVerdict {
            $owed = [];

            return OnlineVerdict::paid(self::OTHER_HASH);
        };

        $this->travel(2);

        self::assertSame([], end($this->chain->asked), 'the hash that paid it is no word of the other');
        self::assertSame([self::HASH, '50000.00'], [$payment->refresh()->reference, $this->customer->refresh()->balance()]);
        self::assertCount(1, $this->reported());
        self::assertStringContainsString('پول بیشتری روی پرداخت آنلاین تسویه‌شده', $this->reported()[0]);
        self::assertStringContainsString(self::OTHER_HASH, $this->reported()[0]);
    }

    /** Anybody who sees a paid payment's memo on the chain may send dust with it: each told once, a few in all, the last saying so. */
    public function testTransfersThatKeepComingForAPaidPaymentAreReportedAFewTimes(): void
    {
        $payment = $this->opened();
        $this->give($payment, static fn(): OnlineVerdict => OnlineVerdict::paid(self::HASH));
        $this->chain->arrived = static fn(): array => [$payment->id];
        $sent = 0;
        $this->chain->verdict = static function () use (&$sent): OnlineVerdict {
            // A new one every few hours, answered twice each: its note that support was told may be lost.
            $dust = intdiv($sent++, 2) % 10;

            throw new GatewayUnavailableException("dust {$dust}", held: true, seen: new SeenTransfer(Currency::USDT, '0.0001', new \DateTimeImmutable('2026-05-01 08:30:00'), str_repeat((string) $dust, 64)));
        };

        $this->travel(48);

        self::assertGreaterThan(20, $sent);
        self::assertCount(4, $this->reported());
        foreach ($this->reported() as $told => $report) {
            self::assertStringContainsString(str_repeat((string) $told, 64), $report, 'each transfer once');
            self::assertSame($told === 3, str_contains($report, 'دیگر گزارش نمی‌کند'));
        }
        self::assertSame([PaymentStatus::Paid, self::HASH, '50000.00', 0], [$payment->refresh()->status, $payment->reference, $this->customer->refresh()->balance(), $this->notices(NoticeType::PaymentHeld)]);
    }

    /** With no late hours the first ask after its end may come before its network was read that far: asked again, not given up on. */
    public function testAnUnansweredAskRightAfterItsEndIsNotTheLast(): void
    {
        $this->service(Settings::class)->set('schedule.online_payments_late_hours', 0, Bot::MAIN);
        $payment = $this->opened();
        Carbon::setTestNow(now()->addMinutes(61));
        $this->chain->verdict = $this->silent();
        $this->service(OnlinePaymentsTask::class)->run();
        self::assertSame(PaymentStatus::Pending, $payment->refresh()->status);

        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::closed();
        $this->travel(1);

        self::assertSame([PaymentStatus::Failed, PaymentService::NOTE_LINK_CLOSED, []], [$payment->refresh()->status, $payment->note, $this->reported()]);
    }

    /** Small ones use up their few reports; one of the whole sum, sent again by mistake, is its customer's money whatever came before it. */
    public function testAWholeSecondPaymentIsReportedAfterAnyNumberOfSmallOnes(): void
    {
        $payment = $this->opened();
        $this->give($payment, static fn(): OnlineVerdict => OnlineVerdict::paid(self::HASH));
        $this->chain->arrived = static fn(): array => [$payment->id];
        $sent = 0;
        $this->chain->verdict = static function () use (&$sent): OnlineVerdict {
            $transaction = str_repeat(dechex(++$sent), 64);

            return $sent > 5 ? OnlineVerdict::paid($transaction) : throw new GatewayUnavailableException('dust', held: true, seen: self::seen('0.000001', $transaction));
        };

        // Each a look apart: five specks, then two whole sums.
        $this->looks(7);

        self::assertCount(6, $this->reported());
        foreach (['6', '7'] as $nth => $whole) {
            self::assertStringContainsString(str_repeat($whole, 64), $this->reported()[4 + $nth]);
            self::assertStringNotContainsString('دیگر گزارش نمی‌کند', $this->reported()[4 + $nth]);
        }
        self::assertStringContainsString('واریزهای کوچک بعدی', $this->reported()[3]);
        self::assertSame('50000.00', $this->customer->refresh()->balance());
    }

    /** Held for a stranger's transfer, say, then its own arrives: support is told, once, and the rest is theirs. */
    public function testMoneyOfItsOwnForAPaymentHeldForSupportIsToldToThemOnce(): void
    {
        $payment = $this->opened();
        $this->hold($payment);
        $asked = count($this->chain->asked);
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::paid(self::HASH);
        $this->cameOnce($payment, self::seen(self::units($payment)));

        $this->travel(3);

        self::assertCount(2, $this->reported());
        $report = $this->reported()[1];
        foreach (['واریز پرداخت نگه‌داشته‌شده رسید', 'علت نگه داشتن', 'به اندازه کل مبلغ', '<code>' . self::units($payment) . '</code>', self::OTHER_HASH, 'پیش از دادن یا رد کردن'] as $said) {
            self::assertStringContainsString($said, $report);
        }
        self::assertStringNotContainsString('لغو کرده بود', $report);
        self::assertCount($asked, $this->chain->asked, 'never asked about: its gateway would take the transfer for it');
        self::assertTrue(OnlinePayments::awaitsSupport($payment->refresh()), 'its hold stands');
        self::assertSame(['0.00', 0], [$this->customer->refresh()->balance(), $this->notices(NoticeType::PaymentHeld)]);
    }

    /** Decided on what they saw then: what came after is news, so it is back among those they have to look at. */
    public function testMoneyOfItsOwnBringsAHeldPaymentSupportCancelledBackToThem(): void
    {
        $payment = $this->opened();
        $this->hold($payment);
        $this->service(PaymentService::class)->cancelWithOrder($payment->refresh(), 'admin', null);
        self::assertSame(0, Payment::whereHeld(Payment::query())->count());
        $told = $this->notices(NoticeType::PaymentHeld);
        $this->cameOnce($payment, self::seen(self::units($payment)));

        $this->travel(3);

        self::assertSame([PaymentStatus::Cancelled, true], [$payment->refresh()->status, OnlinePayments::awaitsDecision($payment)]);
        self::assertSame([$payment->id], Payment::whereHeld(Payment::query())->pluck('id')->all());
        self::assertCount(2, $this->reported());
        self::assertStringContainsString('پیش‌تر لغو کرده بود', $this->reported()[1]);
        self::assertStringNotContainsString('علت نگه داشتن', $this->reported()[1], 'the cancel wrote over the hold\'s note: no reason is made up of what stands there now');
        self::assertSame(['0.00', $told], [$this->customer->refresh()->balance(), $this->notices(NoticeType::PaymentHeld)]);

        $this->service(PaymentService::class)->cancel($payment, 'root', null);
        self::assertSame(0, Payment::whereHeld(Payment::query())->count(), 'decided again');
    }

    /**
     * A shop with no report group has the payment's own screen alone: what it is held for, the hashes given on it, and what
     * came of its own after support's cancel took the hold's words off it. What came first is said first.
     */
    public function testWhatAHeldPaymentIsAboutIsOnItsOwnRow(): void
    {
        $this->loginAsAdmin();
        $payment = $this->opened();
        $row = fn(): array => $this->decode($this->get("/api/admin/payments/{$payment->id}"))['payment'];
        self::assertSame([[], []], array_values(array_intersect_key($row(), ['held_transfers' => 1, 'named_transactions' => 1])));

        $strays = new SeenTransfer(Currency::USDT, '9.25', new \DateTimeImmutable('2026-05-01 09:00:00', new \DateTimeZone('UTC')), self::HASH, 41);
        $this->give($payment, static fn(): OnlineVerdict => throw new GatewayUnavailableException('a stray', held: true, unverified: UnverifiedHold::Unclaimed, seen: $strays));
        $held = ['transaction' => self::HASH, 'amount' => '9.25', 'currency' => 'USDT', 'at' => '2026-05-01T09:00:00+00:00', 'held_first' => 41];
        self::assertSame([[$held], [self::HASH]], array_values(array_intersect_key($row(), ['held_transfers' => 1, 'named_transactions' => 1])));

        $this->service(PaymentService::class)->cancelWithOrder($payment->refresh(), 'admin', null);
        $this->cameOnce($payment, self::seen(self::units($payment)));
        $this->travel(3);

        $own = ['transaction' => self::OTHER_HASH, 'amount' => self::units($payment), 'currency' => 'USDT', 'at' => '2026-05-01T08:30:00+00:00', 'held_first' => null];
        $shown = $this->service(PaymentDirectory::class)->present($payment->refresh());
        self::assertSame([true, PaymentDirectory::HELD_AGAIN, [$own, $held], [self::HASH]], [$shown['held'], $shown['description'], $shown['held_transfers'], $shown['named_transactions']]);

        // Settled by support: nothing waits for them any more.
        $this->service(PaymentService::class)->cancel($payment, 'root', null);
        self::assertNull($this->service(PaymentDirectory::class)->present($payment->refresh())['description']);
    }

    /** What support wrote as they cancelled says whether the due was given; a hold's own words, what the first transfer was. */
    public function testMoneyThatCameAfterSupportsCancelKeepsWhatWasSaidBefore(): void
    {
        $said = function (?string $first, ?string $settled): ?string {
            $payment = $this->opened();
            $payment->forceFill(['status' => PaymentStatus::Cancelled])->save();
            $this->give($payment, static fn(): OnlineVerdict => throw new GatewayUnavailableException('a stray', held: true, unverified: UnverifiedHold::Unclaimed, seen: self::seen('9.25', self::HASH)));
            $this->service(PaymentService::class)->cancel($payment->refresh(), 'admin', $settled);
            $this->chain->came = static fn(): array => $first === null ? [] : [self::seen(self::units($payment), $first)];
            $this->service(OnlinePayments::class)->moneyCame($payment);

            return $this->service(PaymentDirectory::class)->present($payment->refresh())['description'];
        };

        self::assertSame(PaymentService::NOTE_HELD_UNCLAIMED, $said(null, null), 'nothing came after their word');
        self::assertSame(PaymentDirectory::HELD_AGAIN . ' علت نگه داشتن: ' . PaymentService::NOTE_HELD_UNCLAIMED, $said(str_repeat('4', 64), null));
        self::assertSame(PaymentDirectory::HELD_AGAIN . ' توضیح پشتیبانی هنگام لغو: به کیف پول برگشت', $said(str_repeat('5', 64), 'به کیف پول برگشت'));
    }

    /** A hash of anybody's transfer, given after support's cancel, holds the payment too: no word that its money came. */
    public function testAStrayNamedAfterSupportsCancelIsNotSaidToBeThePaymentsMoney(): void
    {
        $payment = $this->opened();
        $this->service(PaymentService::class)->cancelWithOrder($payment, 'admin', null);
        $this->give($payment, static fn(): OnlineVerdict => throw new GatewayUnavailableException('a stray', held: true, unverified: UnverifiedHold::Unclaimed, seen: self::seen('9.25', self::HASH)));

        self::assertTrue(OnlinePayments::awaitsDecision($payment->refresh()));
        self::assertSame(PaymentService::NOTE_HELD_UNCLAIMED, $this->service(PaymentDirectory::class)->present($payment)['description']);
    }

    public function testSmallTransfersForAHeldPaymentAreReportedAFewTimes(): void
    {
        $payment = $this->opened();
        $this->hold($payment);
        $this->chain->arrived = static fn(): array => [$payment->id];
        $sent = 0;
        $this->chain->came = static function () use (&$sent, $payment): array {
            $transaction = str_repeat(dechex(++$sent), 64);

            return [self::seen($sent === 6 ? self::units($payment) : '0.000001', $transaction)];
        };

        $this->looks(6);

        // The hold's own, four small ones, the whole one after them.
        self::assertCount(6, $this->reported());
        self::assertStringContainsString('از مبلغ آن کمتر است', $this->reported()[1]);
        self::assertSame([false, true, false], array_map(fn(int $nth): bool => str_contains($this->reported()[$nth], 'دیگر گزارش نمی‌کند'), [3, 4, 5]));
        self::assertStringContainsString(str_repeat('6', 64), $this->reported()[5]);
    }

    /** A round that uses up every run's time never leaves any for what came late: it is looked for before the round. */
    public function testLateMoneyIsFoundThoughTheRoundHasNoTimeLeft(): void
    {
        $payment = $this->givenUpOn();
        $this->chain->arrived = static fn(): array => [$payment->id];
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::paid(self::HASH);
        $this->service(Budget::class)->turn(0.0);

        $this->travel(1);

        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
    }

    /** A look that took most of a run is followed by a run without one, however often a method's turn comes. */
    public function testALookThatTakesTheRunsTimeLeavesTheNextRunToTheRound(): void
    {
        $this->service(Settings::class)->set('schedule.online_payments_late_check_minutes', 1, Bot::MAIN);
        $this->opened();
        $this->chain->arrived = static function (): array {
            usleep(300_000);

            return [];
        };
        $looked = [];
        for ($run = 0; $run < 6; $run++) {
            Carbon::setTestNow(now()->addMinutes(2));
            $before = [$this->chain->looked, count($this->chain->asked)];
            $this->service(Budget::class)->turn(0.3);
            $this->service(OnlinePaymentsTask::class)->run();
            $looked[] = [$this->chain->looked - $before[0], count($this->chain->asked) - $before[1]];
        }

        self::assertSame([[1, 0], [0, 1], [1, 0], [0, 1], [1, 0], [0, 1]], $looked);
    }

    /** A wallet may serve several shops, so its gateway names payments of any: each shop's run asks about its own alone. */
    public function testAnotherShopsPaymentIsNotThisOnesToAskAbout(): void
    {
        $logs = $this->logs();
        $mine = $this->givenUpOn();
        $bot = $this->agentBot();
        [$theirs, $reza] = CurrentBot::run($bot, function (): array {
            $reza = $this->customer(['telegram_id' => 7003]);
            $payment = $this->opened($reza, $this->chainMethod());
            $payment->forceFill(['status' => PaymentStatus::Failed, 'link_expires_at' => now()->subHours(9), 'checked_at' => now()->subHours(6)])->save();

            return [$payment, $reza];
        });
        $this->chain->arrived = static fn(): array => [$theirs->id, $mine->id, 999_999];
        $asked = [];
        $this->chain->verdict = static function (Payment $payment) use (&$asked): OnlineVerdict {
            $asked[$payment->id] = true;

            return OnlineVerdict::paid(self::HASH);
        };

        $this->travel(1);
        self::assertSame([PaymentStatus::Paid, PaymentStatus::Failed], [$mine->refresh()->status, $theirs->refresh()->status]);
        self::assertSame([[$mine->id], false], [array_keys($asked), $logs->hasErrorRecords()], 'theirs not even looked at');

        CurrentBot::run($bot, fn() => $this->service(OnlinePaymentsTask::class)->run());
        self::assertSame([PaymentStatus::Paid, '50000.00'], [$theirs->refresh()->status, $reza->refresh()->balance()]);
    }

    /**
     * Three methods, the first failing at every look, and taking the run's time or not: its look counts as taken, so the
     * others' come after it — in the same run, or in the runs after next — and its own no sooner than its pace.
     */
    #[TestWith([false, false], 'its network out of reach')]
    #[TestWith([true, false], 'a fault')]
    #[TestWith([false, true], 'its network out of reach, at the end of the run\'s time')]
    public function testAMethodWhoseLateMoneyCannotBeLookedForKeepsNoTurnFromTheOthers(bool $fault, bool $slow): void
    {
        $logs = $this->logs();
        $payments = [$this->givenUpOn(), $this->givenUpOn()];
        foreach (['تتر دوم', 'تتر سوم'] as $label) {
            $this->chainMethod($label);
        }
        // All three looked at together, the failing one first; from here each look is a method's in that order.
        $this->service(RateLimiter::class)->clear('online-late-looked|' . $this->method->id);
        $budget = $this->service(Budget::class);
        $turns = [];
        $this->chain->arrived = static function () use (&$turns, $payments, $fault): array {
            $turns[] = now()->format('H:i');

            return match (count($turns) % 3) {
                1 => throw ($fault ? new \RuntimeException('a fault of the driver\'s own') : new GatewayUnavailableException('no node answered')),
                2 => [$payments[0]->id],
                default => [$payments[1]->id],
            };
        };
        $this->chain->verdict = static fn(Payment $payment): OnlineVerdict => OnlineVerdict::paid(str_repeat((string) ($payment->id % 10), 64));

        $from = Carbon::parse('2026-06-01 12:00:00', 'UTC');
        for ($minute = 0; $minute < 30; $minute++) {
            Carbon::setTestNow($from->copy()->addMinutes($minute));
            $budget->turn($slow ? 0.0 : 25.0);
            $this->service(OnlinePaymentsTask::class)->run();
        }

        self::assertSame($slow ? ['12:00', '12:02', '12:04', '12:15', '12:17', '12:19'] : ['12:00', '12:00', '12:00', '12:15', '12:15', '12:15'], $turns);
        foreach ($payments as $payment) {
            self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        }
        self::assertCount(2, array_filter($logs->getRecords(), static fn($record): bool => str_contains($record->message, 'could not be looked for')), 'said each time');
    }

    public function testTheMethodLongestUnlookedComesFirst(): void
    {
        $logs = $this->logs();
        $methods = [$this->method->id, $this->chainMethod('تتر دوم')->id, $this->chainMethod('تتر سوم')->id];
        $this->chain->arrived = static fn(): array => throw new GatewayUnavailableException('no node answered');
        $budget = $this->service(Budget::class);
        // A run with no time to spare looks on one method, and the run after it on none: the third method first, then the others.
        foreach ([$methods[0], $methods[1]] as $minute => $looked) {
            Carbon::setTestNow(Carbon::parse('2026-06-01 11:00:00', 'UTC')->addMinutes(9 - 5 * $minute));
            $this->service(RateLimiter::class)->renew("online-late-looked|{$looked}", 86400);
        }
        for ($minute = 30; $minute < 36; $minute++) {
            Carbon::setTestNow(Carbon::parse('2026-06-01 11:00:00', 'UTC')->addMinutes($minute));
            $budget->turn(0.0);
            $this->service(OnlinePaymentsTask::class)->run();
        }

        self::assertSame([$methods[2], $methods[1], $methods[0]], array_values(array_map(
            static fn($record): mixed => $record->context['id'],
            array_filter($logs->getRecords(), static fn($record): bool => str_contains($record->message, 'could not be looked for')),
        )));
    }

    public function testLateMoneyIsLookedForAtTheLatePace(): void
    {
        $this->opened();
        $looked = [];
        foreach ([0, 1, 13, 15, 16] as $minute) {
            Carbon::setTestNow(Carbon::parse('2026-05-01 12:00:00', 'UTC')->addMinutes($minute));
            $this->service(OnlinePaymentsTask::class)->run();
            $looked[$minute] = $this->chain->looked;
        }

        self::assertSame([0 => 1, 1 => 1, 13 => 1, 15 => 2, 16 => 2], $looked);
    }

    /** The owner's late pace is theirs up to a day; a network lists an hour or so back, so late money is looked for sooner. */
    public function testTheLongestLatePaceDoesNotKeepLateMoneyFromBeingFound(): void
    {
        $payment = $this->givenUpOn();
        $this->service(Settings::class)->set('schedule.online_payments_late_check_minutes', 24 * 60, Bot::MAIN);
        $this->travel(1);

        $this->chain->arrived = static fn(): array => [$payment->id];
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::paid(self::HASH);
        for ($minute = 0; $minute < FindsLateMoney::PACE_MOST_MINUTES; $minute++) {
            Carbon::setTestNow(now()->addMinute());
            $this->service(OnlinePaymentsTask::class)->run();
        }

        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
    }

    // A hash named late

    #[TestWith([2], 'the usual hours')]
    #[TestWith([0], 'no late hours at all')]
    public function testAHashGivenAfterTheAsksEndedIsAskedWithUntilItsTransferIsFound(int $lateHours): void
    {
        $this->service(Settings::class)->set('schedule.online_payments_late_hours', $lateHours, Bot::MAIN);
        $payment = $this->givenUpOn();
        $this->give($payment, $this->silent());
        self::assertSame(PaymentStatus::Failed, $payment->refresh()->status);
        $asked = count($this->chain->asked);
        $this->travel(3);
        self::assertGreaterThan($asked, count($this->chain->asked));

        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::paid(self::HASH);
        $this->travel(1);

        self::assertSame([PaymentStatus::Paid, '50000.00', 1], [$payment->refresh()->status, $this->customer->refresh()->balance(), $this->notices(NoticeType::PaymentSettled)]);
        self::assertSame([self::HASH], end($this->chain->asked));
    }

    public function testAHashTheNetworkNeverAnsweredAboutIsSupportsAfterADay(): void
    {
        $payment = $this->givenUpOn();
        $this->give($payment, $this->silent());

        $this->travel(OnlinePayments::NAMED_HOURS - 1);
        self::assertFalse(OnlinePayments::isHeld($payment->refresh()));
        self::assertSame([], $this->reported());

        $this->travel(2);
        self::assertSame([true, PaymentStatus::Failed, PaymentService::NOTE_UNFOLLOWED_RETURNS], [OnlinePayments::awaitsSupport($payment->refresh()), $payment->status, $payment->note]);
        self::assertCount(1, $this->reported());
        self::assertStringContainsString('هش ثبت‌شده: <code>' . self::HASH . '</code>', $this->reported()[0]);
        self::assertStringNotContainsString('درگاه', $this->reported()[0]);
        // Told once, and not that any money came.
        self::assertSame([self::text(BotText::PaymentUnconfirmedCoin, ['order' => $payment->order_id])], $this->toldOfHolds($payment));

        $asked = count($this->chain->asked);
        $this->travel(3);
        self::assertCount($asked, $this->chain->asked, 'held: asked no more');
        self::assertSame(1, $this->notices(NoticeType::PaymentHeld));
    }

    /** Still pending as its day ends — the network silent since it was named —, it is support's then too, not a day later. */
    public function testAHashOnAnOpenPaymentTheNetworkNeverAnsweredAboutIsSupportsAfterADay(): void
    {
        $payment = $this->opened();
        $this->give($payment, $this->silent());
        $this->travel(OnlinePayments::NAMED_HOURS - 1);
        self::assertSame([PaymentStatus::Pending, false], [$payment->refresh()->status, OnlinePayments::isHeld($payment)]);

        $this->travel(2);

        self::assertSame([PaymentStatus::Pending, true, PaymentService::NOTE_UNFOLLOWED_RETURNS], [$payment->refresh()->status, OnlinePayments::awaitsSupport($payment), $payment->note]);
        self::assertSame([self::text(BotText::PaymentUnconfirmedCoin, ['order' => $payment->order_id])], $this->toldOfHolds($payment), 'and not that any money came');
        self::assertCount(1, $this->reported());
    }

    /** "No such transaction" is an answer: a mistyped hash holds nothing, or it would keep the order from being paid. */
    public function testAHashTheNetworkDoesNotKnowEndsQuietlyAfterADay(): void
    {
        $payment = $this->givenUpOn();
        $this->give($payment, static fn(): OnlineVerdict => OnlineVerdict::waiting());
        // Silent ever since: what it said of the hash stands.
        $this->chain->verdict = $this->silent();

        $this->travel(OnlinePayments::NAMED_HOURS + 1);

        self::assertSame([false, PaymentStatus::Failed], [OnlinePayments::isHeld($payment->refresh()), $payment->status]);
        self::assertSame([[], 0], [$this->reported(), $this->notices(NoticeType::PaymentHeld)]);
        $asked = count($this->chain->asked);
        $this->travel(5);
        self::assertCount($asked, $this->chain->asked, 'its hours are over');
    }

    public function testTheSameHashGivenAgainStartsTheDayAnew(): void
    {
        $payment = $this->givenUpOn();
        $this->give($payment, static fn(): OnlineVerdict => OnlineVerdict::waiting());
        $this->travel(20);

        $this->give($payment, $this->silent());
        self::assertSame([['tx' => self::HASH]], $payment->refresh()->invoice['heard'], 'kept once');
        $this->travel(20);
        self::assertFalse(OnlinePayments::isHeld($payment->refresh()), 'its first day is over, not the second');

        $this->travel(5);
        self::assertTrue(OnlinePayments::isHeld($payment->refresh()), 'an answer before it was given again is none to it');
    }

    /** Marked as money in, or with the oldest dropped for a sixth: the hours go on; and a hash kept unasked starts them too. */
    public function testTheHoursSurviveEveryOtherMark(): void
    {
        $online = $this->service(OnlinePayments::class);
        $payment = $this->givenUpOn();
        $this->give($payment, static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true));
        $until = now()->getTimestamp() + OnlinePayments::NAMED_HOURS * 3600;
        self::assertSame([true, $until], [OnlinePayments::hasMoneyIn($payment->refresh()), $payment->invoice[OnlinePayments::NAMED_UNTIL] ?? null]);

        $kept = $this->givenUpOn();
        for ($word = 0; $word <= OnlinePayments::RETURNS_MOST; $word++) {
            Carbon::setTestNow(now()->addMinute());
            self::assertTrue($online->keepReturn($kept, ['tx' => substr(self::HASH, 1) . $word]));
            self::assertSame(now()->getTimestamp() + OnlinePayments::NAMED_HOURS * 3600, $kept->refresh()->invoice[OnlinePayments::NAMED_UNTIL] ?? null, "word {$word}");
        }
        self::assertCount(OnlinePayments::RETURNS_MOST, $kept->invoice['heard']);
    }

    /** Found late and not final: not held as unsettled at once, though its page closed long ago. */
    public function testATransferFoundByALateHashHasItsDayToBecomeFinal(): void
    {
        $payment = $this->givenUpOn();
        $this->travel(60);
        $this->give($payment, static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true));

        $this->travel(OnlinePayments::NAMED_HOURS - 1);
        self::assertFalse(OnlinePayments::isHeld($payment->refresh()));

        $this->travel(2);
        self::assertSame([true, PaymentService::NOTE_UNSETTLED], [OnlinePayments::isHeld($payment->refresh()), $payment->note]);
        self::assertSame([self::text(BotText::PaymentHeld, ['order' => $payment->order_id])], $this->toldOfHolds($payment), 'its money is there: said so');
    }

    /**
     * Two payments of one order, the first's page about to close as the second was opened: while the first's money is on its
     * way, or it is with support, nobody is to send the coin for the second too. One that came short is waited for by nobody.
     */
    public function testAnotherPaymentOfTheOrderWithMoneyInIsWaitedForFirst(): void
    {
        $online = $this->service(OnlinePayments::class);
        $first = $this->opened();
        Carbon::setTestNow(now()->addMinutes(58));
        $second = $this->service(Checkout::class)->pay($this->customer, $this->method, OrderType::WalletTopUp, '50000', static fn() => $first->order)->payment()->refresh();
        self::assertNotSame($first->id, $second->id);
        $awaited = static fn(Payment $payment): ?int => $online->awaitedBeside($payment)?->id;
        self::assertNull($awaited($second));

        $says = fn(\Closure $verdict) => $this->chain->verdict = static fn(Payment $asked): OnlineVerdict => $asked->id === $first->id ? $verdict() : OnlineVerdict::waiting();
        $says(static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true, short: true));
        $online->check($first);
        self::assertNull($awaited($second), 'less than the sum: it settles nothing');

        $says(static fn(): OnlineVerdict => OnlineVerdict::waiting(moneyIn: true));
        $online->check($first);
        self::assertSame([$first->id, null], [$awaited($second), $awaited($first)], 'and the first waits for no other');

        $this->hold($first);
        self::assertSame($first->id, $awaited($second));
    }

    // Support cancelled it before

    /** It still takes a hash, and what comes of it is news support has not seen: theirs again, until they decide that. */
    public function testAHashOnAPaymentSupportCancelledComesBackToThem(): void
    {
        $payment = $this->opened();
        $this->service(PaymentService::class)->cancelWithOrder($payment, 'admin', null);
        self::assertTrue($this->service(CoinTransfers::class)->takesHash($payment->refresh()));
        $this->give($payment, $this->silent());

        $this->travel(OnlinePayments::NAMED_HOURS + 1);

        $payment->refresh();
        self::assertSame([PaymentStatus::Cancelled, 'admin', true, false], [$payment->status, $payment->reviewer, OnlinePayments::awaitsDecision($payment), OnlinePayments::awaitsSupport($payment)]);
        self::assertSame([$payment->id], Payment::whereHeld(Payment::query())->pluck('id')->all(), 'in the held queue');
        self::assertTrue($this->service(PaymentActions::class)->allowed($payment)['cancel'], 'and theirs to settle');
        self::assertSame([true, sprintf(PaymentHeldException::MESSAGE, $payment->order_id)], $this->shown($payment), 'the customer reads their own words');
        self::assertSame([self::text(BotText::PaymentUnconfirmedCoin, ['order' => $payment->order_id])], $this->toldOfHolds($payment));
        self::assertStringContainsString('پیش‌تر بسته شده بود', $this->reported()[0]);
        self::assertStringContainsString('«لغو پرداخت» را بزنید', $this->reported()[0]);

        $this->service(PaymentService::class)->cancel($payment, 'root', null);
        $payment->refresh();
        self::assertSame(['root', false, 0], [$payment->reviewer, OnlinePayments::awaitsDecision($payment), Payment::whereHeld(Payment::query())->count()]);
        self::assertSame([false, null], $this->shown($payment), 'decided: support\'s note is not the customer\'s to read');
    }

    public function testATransferFoundForAPaymentSupportCancelledGoesToTheWallet(): void
    {
        $payment = $this->opened();
        $this->service(PaymentService::class)->cancelWithOrder($payment, 'admin', null);
        $this->give($payment, $this->silent());
        $this->travel(3);
        $this->chain->verdict = static fn(): OnlineVerdict => OnlineVerdict::paid(self::HASH);

        $this->travel(1);

        self::assertTrue($payment->refresh()->wentToWallet());
        self::assertSame(['50000.00', 1], [$this->customer->refresh()->balance(), $this->notices(NoticeType::PaymentCredited)]);
    }

    /** One held first, then cancelled by support, is decided: their word came later. */
    public function testAHoldSupportCancelledStaysDecided(): void
    {
        $payment = $this->opened();
        $this->give($payment, static fn(): OnlineVerdict => throw new GatewayUnavailableException('short', held: true));
        $this->service(PaymentService::class)->cancelWithOrder($payment->refresh(), 'admin', null);

        self::assertSame([true, false, 0], [OnlinePayments::isHeld($payment->refresh()), OnlinePayments::awaitsDecision($payment), Payment::whereHeld(Payment::query())->count()]);
    }

    // What is said of a hold

    /** Held in the customer's own ask, its answer tells them; held by the shop's, a notice does — once. */
    public function testAHoldIsToldToItsCustomerUnlessTheyAskedForIt(): void
    {
        $asked = $this->opened();
        $this->give($asked, static fn(): OnlineVerdict => throw new GatewayUnavailableException('short', held: true));
        self::assertTrue(OnlinePayments::isHeld($asked->refresh()));
        self::assertSame(0, $this->notices(NoticeType::PaymentHeld));

        $found = $this->opened();
        $this->travel(1);
        self::assertTrue(OnlinePayments::awaitsSupport($found->refresh()));
        self::assertSame([self::text(BotText::PaymentHeld, ['order' => $found->order_id])], $this->toldOfHolds($found));

        // Support's ask is no answer to the customer either.
        $this->chain->verdict = null;
        $theirs = $this->opened();
        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('short', held: true);
        try {
            $this->service(OnlinePayments::class)->checkAsked($theirs, 'admin');
            self::fail('not held');
        } catch (GatewayUnavailableException) {
            self::assertCount(1, $this->toldOfHolds($theirs));
        }
    }

    /** A transfer in the shop's wallet that is nobody's by its amount: what came, and that it may be anyone's. */
    #[TestWith([null], 'named once')]
    #[TestWith([41], 'it held another payment first')]
    public function testAStrayTransfersReportSaysWhatCameAndThatNobodyKnowsWhoseItIs(?int $first): void
    {
        $at = new \DateTimeImmutable('2026-05-01 08:30:00', new \DateTimeZone('UTC'));
        $payment = $this->opened();
        $payment->forceFill(['status' => PaymentStatus::Cancelled])->save();
        $this->give($payment, $this->silent());
        $this->chain->verdict = static fn(): OnlineVerdict => throw new GatewayUnavailableException('brought 9.25 USDT', held: true, unverified: UnverifiedHold::Unclaimed, seen: new SeenTransfer(Currency::USDT, '9.25', $at, self::HASH, $first));

        $this->travel(1);

        self::assertSame(PaymentService::NOTE_HELD_UNCLAIMED, $payment->refresh()->note);
        $report = $this->reported()[0];
        foreach ([self::units($payment), '<code>9.25</code>', Persian::date($at, withTime: true), 'هش این واریز: <code>' . self::HASH . '</code>', 'معلوم نیست مال چه کسی است', 'اگر مطمئن شدید واریز از همین مشتری است', PaymentService::NOTE_HELD_UNCLAIMED] as $said) {
            self::assertStringContainsString($said, $report);
        }
        self::assertStringNotContainsString('درگاه', $report);
        self::assertSame($first !== null, str_contains($report, "پرداخت \u{200E}#41 را هم نگه داشته است") && str_contains($report, 'فقط یک بار بدهید'));
        self::assertSame([self::text(BotText::PaymentUnconfirmedCoin, ['order' => $payment->order_id])], $this->toldOfHolds($payment), 'never that their money reached the shop');
        self::assertSame([true, sprintf(PaymentHeldException::MESSAGE, $payment->order_id)], $this->shown($payment));
    }

    /** Every text that names the hours the shop goes on looking names the hours it does. */
    public function testTheTextsNameTheHoursAHashIsFollowed(): void
    {
        $hours = Persian::number(OnlinePayments::NAMED_HOURS) . ' ساعت';
        foreach ([
            BotText::PayCoinHashKept->spec()->default,
            BotText::PayCoinHashNotFound->spec()->default,
            CheckoutRefusedException::HASH_KEPT,
            PaymentsController::NETWORK_DOWN_KEPT,
        ] as $text) {
            self::assertStringContainsString($hours, $text);
        }
    }

    /** The payment, opened and given up on: its page, the hours after it and the shop's asks all over. */
    private function givenUpOn(): Payment
    {
        $this->chain->verdict = null;
        $payment = $this->opened();
        $this->travel(5);
        self::assertSame(PaymentStatus::Failed, $payment->refresh()->status);

        return $payment;
    }

    /** The task run every ten minutes for `$hours`, as the scheduler does by itself. */
    private function travel(int $hours): void
    {
        for ($run = 0; $run < $hours * 6; $run++) {
            Carbon::setTestNow(now()->addMinutes(10));
            $this->service(OnlinePaymentsTask::class)->run();
        }
    }

    /** The task run as often as a method's late money is looked for, `$times`. */
    private function looks(int $times): void
    {
        for ($run = 0; $run < $times; $run++) {
            Carbon::setTestNow(now()->addMinutes(FindsLateMoney::PACE_MOST_MINUTES));
            $this->service(OnlinePaymentsTask::class)->run();
        }
    }

    /** Held for a transfer that is not its own. */
    private function hold(Payment $payment): void
    {
        $this->give($payment, static fn(): OnlineVerdict => throw new GatewayUnavailableException('a stray', held: true, unverified: UnverifiedHold::Unclaimed));
        self::assertTrue(OnlinePayments::isHeld($payment->refresh()));
    }

    /** Its gateway says `$seen` came for the payment, named until it answered it, and answered once. */
    private function cameOnce(Payment $payment, SeenTransfer $seen): void
    {
        $owed = [$seen];
        $this->chain->arrived = static function () use (&$owed, $payment): array {
            return array_map(static fn(): int => $payment->id, $owed);
        };
        $this->chain->came = static function () use (&$owed): array {
            [$came, $owed] = [$owed, []];

            return $came;
        };
    }

    /** @param numeric-string $amount */
    private static function seen(string $amount, string $transaction = self::OTHER_HASH): SeenTransfer
    {
        return new SeenTransfer(Currency::USDT, $amount, new \DateTimeImmutable('2026-05-01 08:30:00', new \DateTimeZone('UTC')), $transaction);
    }

    /** @return \Closure(): OnlineVerdict The network out of reach */
    private function silent(): \Closure
    {
        return static fn(): OnlineVerdict => throw new GatewayUnavailableException('no node answered');
    }

    /**
     * The customer gives HASH while the network says `$verdict`, which it goes on saying.
     *
     * @param \Closure(): OnlineVerdict $verdict
     */
    private function give(Payment $payment, \Closure $verdict): void
    {
        $this->chain->verdict = $verdict;
        $this->service(RateLimiter::class)->clear('payments|hash|' . $payment->id);
        try {
            $this->service(CoinTransfers::class)->name($payment, self::HASH);
        } catch (GatewayUnavailableException $e) {
            self::assertFalse($e->lost, 'kept');
        }
    }

    private function opened(?User $user = null, ?PaymentMethod $method = null): Payment
    {
        $user ??= $this->customer;
        $order = $this->topUpOrder($user, '50000.00');

        return $this->service(Checkout::class)->pay($user, $method ?? $this->method, OrderType::WalletTopUp, '50000', static fn() => $order)->payment()->refresh();
    }

    /** @return array{bool, string|null} The payment's `held` and `note` as its customer's website shows them */
    private function shown(Payment $payment): array
    {
        $shown = $this->service(OrderPresenter::class)->payment($payment);

        return [$shown['held'], $shown['note']];
    }

    private function notices(NoticeType $type): int
    {
        return Notification::query()->where('type', $type->value)->count();
    }

    /** @return list<string> What the bot told the customer of holds of the payment's order */
    private function toldOfHolds(Payment $payment): array
    {
        $holds = array_map(static fn(BotText $text): string => self::text($text, ['order' => $payment->order_id]), [BotText::PaymentHeld, BotText::PaymentUnconfirmed, BotText::PaymentUnconfirmedCoin]);

        return array_values(array_intersect($this->telegram()->sentTo((int) $this->customer->telegram_id), $holds));
    }

    /** @return list<string> The «خطاها» reports, the oldest first */
    private function reported(): array
    {
        return array_values(ReportMessage::query()->where('topic', Topic::Errors->value)->oldest('id')->pluck('text')->all());
    }
}
