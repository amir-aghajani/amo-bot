<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Exceptions\ValidationException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Users\Enums\WalletTransactionType;
use App\Modules\Users\Exceptions\InsufficientBalanceException;
use App\Modules\Users\Exceptions\WalletFullException;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Modules\Users\Services\WalletService;
use Illuminate\Database\Events\QueryExecuted;
use Tests\DatabaseTestCase;

/**
 * The wallet ledger: every line carries the balance after it (the last is the balance, also read with a list's rows), a
 * debit goes below zero only as far as the caller's credit, a credit always lands, and the lines' wording.
 */
final class WalletServiceTest extends DatabaseTestCase
{
    public function testCreditAndDebitKeepBalanceAndLedgerInSync(): void
    {
        $wallet = $this->service(WalletService::class);
        $user = $this->customer();

        $wallet->credit($user, 25, 'Top-up');
        $wallet->debit($user, '۱۰٫۵', 'Order #1');

        self::assertSame('14.50', $user->balance());
        $lines = WalletTransaction::query()->where('user_id', $user->id)->oldest('id')->get();
        self::assertSame(['25.00', '10.50'], $lines->pluck('amount')->all(), 'amounts are stored normalised, whatever they came as');
        self::assertSame(['25.00', '14.50'], $lines->pluck('balance_after')->all());
    }

    public function testTheBalanceIsTheLedgersLastLineReadWithTheRowsOfAList(): void
    {
        $ali = $this->wallet($this->customer(), '12000.00');
        $sara = $this->customer(['telegram_id' => 2002]);
        $this->service(WalletService::class)->debit($ali, '2000', 'Order #1');

        self::assertSame(['10000.00', '0.00'], [$ali->balance(), $sara->balance()], 'none before the first line');
        $rows = User::query()->addSelect(User::balanceColumn())->oldest('id')->get();
        self::assertSame(['10000.00', '0.00'], $rows->map(static fn(User $user): string => $user->balance())->all());

        $agent = $this->wallet($this->agent(overrides: ['telegram_id' => 3003]), '5000.00');
        self::assertSame('5000.00', CurrentBot::run($agent->ownBot ?? self::fail('no shop'), static fn(): string => $agent->balance()), "an agent's wallet, read in their own bot's panel");
    }

    public function testLedgerLinesAreWordedInOnePlace(): void
    {
        $user = $this->customer();
        $order = $this->purchaseOrder($user, $this->plan(['price' => '5.00']), $this->fakeServer());
        $payment = $this->cardPayment($order, $this->cardMethod());
        $topUp = $this->topUpOrder($user, '5.00');

        self::assertSame("شارژ کیف پول (سفارش #{$topUp->id})", WalletService::describeTopUp($topUp));
        self::assertSame("پرداخت سفارش #{$order->id} (خرید)", WalletService::describePayment($payment));
        self::assertSame("بازگشت وجه پرداخت #{$payment->id}", WalletService::describeRefund($payment, null));
        self::assertSame("بازگشت وجه پرداخت #{$payment->id} — اشتباه", WalletService::describeRefund($payment, 'اشتباه'));
        self::assertSame("برگشت شارژ کیف پول (پرداخت #{$payment->id}) — به کارت", WalletService::describeTopUpRefund($payment, 'به کارت'));
        self::assertSame("پورسانت زیرمجموعه (پرداخت #{$payment->id})", WalletService::describeReferral($payment));
    }

    public function testDebitBeyondBalanceIsRejected(): void
    {
        $wallet = $this->service(WalletService::class);
        $user = $this->customer();

        $this->expectException(InsufficientBalanceException::class);
        $wallet->debit($user, 1, 'Nope');
    }

    public function testADebitGoesBelowZeroAsFarAsTheCreditAllowsAndACreditAlwaysLands(): void
    {
        $wallet = $this->service(WalletService::class);
        $user = $this->wallet($this->customer(), '10000.00');

        $wallet->debit($user, '50000', 'Order #1', credit: '40000');
        self::assertSame('-40000.00', $user->balance(), "down to the agent's credit");

        try {
            $wallet->debit($user, '1', 'Order #2', credit: '40000');
            self::fail('not a Toman past the credit');
        } catch (InsufficientBalanceException) {
        }

        $wallet->credit($user, '15000', 'Top-up');
        self::assertSame('-25000.00', $user->balance(), 'a credit pays a debt off even while it stays below zero');
        self::assertSame(['10000.00', '-40000.00', '-25000.00'], WalletTransaction::query()->where('user_id', $user->id)->oldest('id')->pluck('balance_after')->all());
    }

    /**
     * Another process's debit of 70,000 commits as this one takes the owner's lock: this one is judged on what that left —
     * refused when only the old balance would have paid it, and else its line follows the other's.
     */
    public function testADebitIsJudgedOnTheBalanceAnotherLeftAsItTookItsTurn(): void
    {
        $wallet = $this->service(WalletService::class);
        foreach (['60000' => null, '20000' => ['100000.00', '30000.00', '10000.00']] as $amount => $balances) {
            $user = $this->wallet($this->customer(['telegram_id' => 3000 + (int) $amount]), '100000');
            $others = false;
            $meanwhile = function (QueryExecuted $query) use ($wallet, $user, &$others): void {
                if (!$others && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'from ' . self::sqlTable('users'))) {
                    $others = true;
                    $wallet->debit($user, '70000', 'Order #1');
                }
            };

            try {
                $this->whileListening(QueryExecuted::class, $meanwhile, static fn() => $wallet->debit($user, $amount, 'Order #2'));
                self::assertNotNull($balances, 'both were paid from one balance');
                self::assertSame($balances, WalletTransaction::query()->where('user_id', $user->id)->oldest('id')->pluck('balance_after')->all());
            } catch (InsufficientBalanceException) {
                self::assertNull($balances, '20,000 fits what the other left');
            }
            self::assertTrue($others, 'the other debit had its moment');
        }
    }

    /** Every line's balance is the one before it and its amount, to the Rial (a tenth of a Toman), whatever came between. */
    public function testTheLinesSumToTheBalanceAfterEverySequence(): void
    {
        $wallet = $this->service(WalletService::class);
        $user = $this->customer();
        $sara = $this->customer(['telegram_id' => 2002]);

        foreach (['250000', '-0.1', '-120000', '0.2', '-129999.9', '99999999999.9', '-0.1', '-50000.05', '7'] as $change) {
            str_starts_with($change, '-') ? $wallet->debit($user, substr($change, 1), 'out') : $wallet->credit($user, $change, 'in');
            $wallet->credit($sara, '1', 'between');
        }

        $sum = '0.00';
        foreach (WalletTransaction::query()->where('user_id', $user->id)->oldest('id')->get() as $line) {
            $sum = $line->type === WalletTransactionType::Credit ? bcadd($sum, $line->amount, 2) : bcsub($sum, $line->amount, 2);
            self::assertSame($sum, $line->balance_after, "line {$line->id}");
        }
        self::assertSame(['99999950006.95', $sum, '9.00'], [$user->balance(), $user->balance(), $sara->balance()]);
    }

    public function testAWalletHoldsNoMoreThanItsColumnAndATopUpPastItIsRefusedBeforeItIsPaid(): void
    {
        $user = $this->customer();
        $wallet = $this->service(WalletService::class);
        $wallet->credit($user, '999999990000', 'in');
        $sent = $this->receipt($this->cardPayment($order = $this->topUpOrder($user, '20000.00'), $this->cardMethod()));

        $credit = fn() => $wallet->credit($user, '10000', 'in');
        $approve = fn() => $this->service(PaymentService::class)->approve($sent, 'admin');
        foreach (['support credits it' => $credit, 'its receipt approved' => $approve] as $which => $door) {
            try {
                $door();
                self::fail($which);
            } catch (WalletFullException $e) {
                self::assertSame([WalletFullException::MESSAGE, 422], [$e->getMessage(), $e->status()], $which);
            }
        }
        self::assertSame([PaymentStatus::AwaitingReview, OrderStatus::Pending], [$sent->refresh()->status, $order->refresh()->status], 'nothing of the top-up was settled');
        try {
            $this->service(OrderService::class)->openTopUp($user, 20_000);
            self::fail('a top-up it has no room for');
        } catch (ValidationException $e) {
            self::assertSame(['amount' => [OrderService::WALLET_FULL]], $e->errors());
        }

        $wallet->credit($user, '9999.99', 'in');
        self::assertSame(WalletService::BALANCE_MAX, $user->balance(), 'to the last of it');
    }

    public function testNonPositiveAmountsAreRejected(): void
    {
        $wallet = $this->service(WalletService::class);
        $user = $this->wallet($this->customer(), '100');

        foreach ([0, '0.00', -5, '-0.01'] as $amount) {
            foreach (['credit' => $wallet->credit(...), 'debit' => $wallet->debit(...)] as $which => $move) {
                try {
                    $move($user, $amount, 'None');
                    self::fail("a {$which} of {$amount}");
                } catch (\InvalidArgumentException) {
                }
            }
        }
        self::assertSame(['100.00', 1], [$user->balance(), WalletTransaction::query()->where('user_id', $user->id)->count()]);
    }
}
