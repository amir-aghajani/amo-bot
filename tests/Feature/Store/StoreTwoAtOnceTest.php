<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Models\WheelSpin;
use App\Modules\Store\Models\Website;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Models\TestAccount;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransfer;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;
use Tests\Support\EveryMoment;

/**
 * Two requests of the Store API at once for what there is enough of only once: the wallet's money, a code's one use, a
 * spin, a free test, a service, a first purchase. Each pair is played at every moment there is (Support\EveryMoment): the
 * second runs whole between two reads of the first, so whatever the first judged before it, one of them alone gets it.
 */
final class StoreTwoAtOnceTest extends HttpTestCase
{
    use EveryMoment;

    private Website $website;

    private Server $server;

    /** 120,000 Toman. */
    private Plan $plan;

    /** 100,000 Toman. */
    private Plan $other;

    /** The Telegram id of the last customer made: a new one for each moment, so no limit on tries comes between. */
    private int $telegram = 9000;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-07 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->website = $this->website();
        $this->server = $this->sellingServer('Berlin');
        $this->plan = $this->plan([], $this->server);
        $this->other = $this->plan(['name' => 'دیگر', 'price' => '100000.00'], $this->server);
    }

    public function testTwoPurchasesThatEachFitTheWalletAndTogetherDoNotAreOne(): void
    {
        $this->twoRequests(function (): array {
            $ali = $this->wallet($this->someone(), '130000');
            $buy = fn(Plan $plan, string $key): \Closure => $this->as($ali, fn(): ResponseInterface => $this->placeOrder($this->website, $plan, $this->server, $this->walletMethod(), key: $key));

            return [$buy($this->plan, 'one'), $buy($this->other, 'two'), function (array $answers, string $moment) use ($ali): void {
                self::assertSame([200, 422], $answers, $moment);
                $paid = Order::query()->where('user_id', $ali->id)->where('status', OrderStatus::Fulfilled->value)->sole();
                self::assertSame(Money::subtract('130000', $paid->amount), $ali->balance(), $moment);
                self::assertSame(1, Subscription::query()->where('user_id', $ali->id)->count(), $moment);
            }];
        });
    }

    public function testMoneySentAndSpentAtOnceIsMovedOnce(): void
    {
        $this->walletTransfersOn();
        $this->twoRequests(function (): array {
            $ali = $this->wallet($this->someone(), '130000');
            $sara = $this->someone();
            $buy = $this->as($ali, fn(): ResponseInterface => $this->placeOrder($this->website, $this->plan, $this->server, $this->walletMethod()));
            $send = $this->as($ali, fn(): ResponseInterface => $this->send('POST', $this->storeApi($this->website, '/wallet/transfer'), ['telegram_id' => $sara->telegram_id, 'amount' => 100000], ['Idempotency-Key' => 'send']));

            return [$buy, $send, static function (array $answers, string $moment) use ($ali, $sara): void {
                self::assertSame([200, 422], $answers, $moment);
                self::assertContains([$ali->balance(), $sara->balance()], [['10000.00', '0.00'], ['30000.00', '100000.00']], $moment);
            }];
        });
    }

    public function testTwoTransfersThatTogetherPassTheBalanceAreOneAndOneKeyIsOneTransfer(): void
    {
        $this->walletTransfersOn();
        foreach (['two keys' => ['a', 'b', [200, 422]], 'one key' => ['a', 'a', [200, 200]]] as $case => [$first, $second, $expected]) {
            $this->twoRequests(function () use ($case, $first, $second, $expected): array {
                $ali = $this->wallet($this->someone(), '50000');
                $sara = $this->someone();
                $send = fn(string $key): \Closure => $this->as($ali, fn(): ResponseInterface => $this->send('POST', $this->storeApi($this->website, '/wallet/transfer'), ['telegram_id' => $sara->telegram_id, 'amount' => 30000], ['Idempotency-Key' => $key]));

                return [$send($first), $send($second), static function (array $answers, string $moment) use ($ali, $sara, $case, $expected): void {
                    self::assertSame($expected, $answers, "{$case}, {$moment}");
                    self::assertSame(['20000.00', '30000.00', 1], [$ali->balance(), $sara->balance(), WalletTransfer::query()->where('sender_id', $ali->id)->count()], "{$case}, {$moment}");
                }];
            });
        }
    }

    public function testAServiceHandedToTwoAtOnceIsOnesAlone(): void
    {
        $this->transfersOn();
        $this->twoRequests(function (int $n): array {
            [$ali, $sara, $reza] = [$this->someone(), $this->someone(), $this->someone()];
            $service = $this->mirrored($this->subscription($ali, $this->plan, $this->server, "ali_{$n}"));
            $give = fn(User $to): \Closure => $this->as($ali, fn(): ResponseInterface => $this->send('POST', $this->storeApi($this->website, "/subscriptions/{$service->id}/transfer"), ['telegram_id' => $to->telegram_id]));

            return [$give($sara), $give($reza), static function (array $answers, string $moment) use ($service, $sara, $reza): void {
                self::assertSame(200, $answers[0], $moment);
                self::assertContains($answers[1], [404, 422], $moment);
                self::assertContains($service->refresh()->user_id, [$sara->id, $reza->id], $moment);
            }];
        });
    }

    public function testAGiftCodeSentByTwoCustomersAtOnceIsOnesAlone(): void
    {
        $this->giftCodesOn();
        $this->twoRequests(function (int $n): array {
            [$ali, $sara] = [$this->someone(), $this->someone()];
            $code = $this->giftCode('RACE' . str_pad((string) $n, 8, '2', STR_PAD_LEFT))->code;
            $redeem = fn(User $user): \Closure => $this->as($user, fn(): ResponseInterface => $this->postJson($this->storeApi($this->website, '/gift-codes/redeem'), ['code' => $code]));

            return [$redeem($ali), $redeem($sara), static function (array $answers, string $moment) use ($ali, $sara): void {
                self::assertSame([200, 422], $answers, $moment);
                self::assertSame('50000.00', Money::add($ali->balance(), $sara->balance()), $moment);
            }];
        });
    }

    public function testADiscountCodesLastUseTakenByTwoSessionsOfOneCustomerIsTakenOnce(): void
    {
        $this->twoRequests(function (int $n): array {
            $ali = $this->wallet($this->someone(), '1000000');
            $this->discountCode("ONCE{$n}", 50, ['per_user' => 1]);
            $buy = fn(Plan $plan, string $key): \Closure => $this->as($ali, fn(): ResponseInterface => $this->placeOrder($this->website, $plan, $this->server, $this->walletMethod(), ['discount_code' => "once{$n}"], $key));

            return [$buy($this->plan, 'one'), $buy($this->other, 'two'), static function (array $answers, string $moment) use ($ali): void {
                self::assertSame([200, 422], $answers, $moment);
                self::assertSame(1, Order::query()->where('user_id', $ali->id)->whereNotNull('discount_code_id')->count(), $moment);
            }];
        });
    }

    public function testTwoSpinsAtOnceAreOneSpinPaidOnce(): void
    {
        $this->wheelOn(['wheel_cost' => 5000]);
        $this->wheelPrize();
        $this->twoRequests(function (): array {
            $ali = $this->wallet($this->someone(), '20000');
            $spin = $this->as($ali, fn(): ResponseInterface => $this->postJson($this->storeApi($this->website, '/wheel/spin')));

            return [$spin, $spin, static function (array $answers, string $moment) use ($ali): void {
                self::assertSame([200, 422], $answers, $moment);
                self::assertSame([1, '25000.00'], [WheelSpin::query()->where('user_id', $ali->id)->count(), $ali->balance()], "{$moment}: 5,000 paid, 10,000 won, once");
            }];
        });
    }

    public function testTwoFreeTestsAskedAtOnceAreOne(): void
    {
        $this->server->forceFill(['test_enabled' => true])->save();
        $this->botSettings('test_accounts', ['test_enabled' => true, 'test_per_user' => 1, 'test_period_days' => 0, 'test_daily_limit' => 0, 'test_newcomers_only' => false]);
        $this->twoRequests(function (): array {
            $ali = $this->someone();
            $take = $this->as($ali, fn(): ResponseInterface => $this->postJson($this->storeApi($this->website, '/test-account'), ['server_id' => $this->server->id]));

            return [$take, $take, static function (array $answers, string $moment) use ($ali): void {
                self::assertSame([201, 422], $answers, $moment);
                self::assertSame([1, 1], [TestAccount::query()->where('user_id', $ali->id)->count(), Subscription::query()->where('user_id', $ali->id)->count()], $moment);
            }];
        });
    }

    public function testTwoFirstPurchasesAtOnceAreDeliveredAtTheFirstPurchasePriceOnce(): void
    {
        $this->plan->forceFill(['first_purchase_price' => '20000.00'])->save();
        $this->other->forceFill(['first_purchase_price' => '10000.00'])->save();
        $this->twoRequests(function (): array {
            $ali = $this->wallet($this->someone(), '500000');
            $buy = fn(Plan $plan, string $key): \Closure => $this->as($ali, fn(): ResponseInterface => $this->placeOrder($this->website, $plan, $this->server, $this->walletMethod(), key: $key));

            return [$buy($this->plan, 'one'), $buy($this->other, 'two'), static function (array $answers, string $moment) use ($ali): void {
                // Both priced as the first before either was paid: the second is refused, its money back.
                $refused = Order::query()->where('user_id', $ali->id)->where('status', OrderStatus::Cancelled->value)->count();
                self::assertSame([200, $refused === 0 ? 200 : 409], $answers, $moment);
                self::assertSame(1, Order::query()->where('user_id', $ali->id)->where('pricing', OrderPricing::FirstPurchase->value)->where('status', OrderStatus::Fulfilled->value)->count(), $moment);
                $delivered = (string) Order::query()->where('user_id', $ali->id)->where('status', OrderStatus::Fulfilled->value)->sum('amount');
                self::assertSame(0, Money::compare(Money::subtract('500000', $delivered), $ali->balance()), "charged for what was delivered alone: {$moment}");
            }];
        });
    }

    /**
     * Two requests at every moment there is (atEveryMoment()), until the first was done and had written all it writes. What
     * `$scene` says must hold is given both statuses, the lower first, and the moment with both answers.
     *
     * @param \Closure(int): array{\Closure(): ResponseInterface, \Closure(): ResponseInterface, \Closure(array<int, int>, string): void} $scene
     */
    private function twoRequests(\Closure $scene): void
    {
        $this->atEveryMoment(static function (int $n) use ($scene): array {
            [$first, $second, $holds] = $scene($n);

            return [$first, $second, static function (ResponseInterface $answer, ResponseInterface $meanwhile, string $moment) use ($holds): void {
                $statuses = [$answer->getStatusCode(), $meanwhile->getStatusCode()];
                sort($statuses);
                $holds($statuses, "{$moment}: {$answer->getBody()} / {$meanwhile->getBody()}");
            }];
        }, done: static fn(ResponseInterface $answer): bool => $answer->getStatusCode() < 300);
    }

    /** A customer of their own for a moment. */
    private function someone(): User
    {
        return $this->customer(['telegram_id' => ++$this->telegram]);
    }

    /**
     * The request sent as this customer, signed in on the website.
     *
     * @param \Closure(): ResponseInterface $request
     * @return \Closure(): ResponseInterface
     */
    private function as(User $customer, \Closure $request): \Closure
    {
        $token = $this->customerSession($customer);

        return function () use ($token, $request): ResponseInterface {
            $this->bearer($token);

            return $request();
        };
    }
}
