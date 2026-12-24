<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Exceptions\RequestKeyReusedException;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Providers\Models\Server;
use App\Modules\Store\Contracts\Door;
use App\Modules\Store\Models\Website;
use App\Modules\Store\Services\CheckoutTurns;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * An answer that was lost, and the customer pressing pay again: the order the key came to is the answer whatever they ask
 * of it now — the first emptied their wallet, used their code, the page forgot the name they typed —, and one sent while
 * the first is still under way is judged by nothing until it is done. Never two payments for one wish.
 */
final class StoreLostAnswerTest extends HttpTestCase
{
    private Website $website;

    private User $ali;

    private Server $berlin;

    private Server $paris;

    private Plan $plan;

    private PaymentMethod $wallet;

    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-07 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->website = $this->website();
        $this->ali = $this->wallet($this->customer(['username' => 'ali']), '500000');
        $this->berlin = $this->sellingServer('Berlin');
        $this->paris = $this->sellingServer('Paris');
        $this->plan = $this->plan([], [$this->berlin, $this->paris]);
        $this->wallet = $this->walletMethod();
        $this->card = $this->cardMethod();
        $this->bearer($this->customerSession($this->ali));
    }

    /** @param class-string $event */
    #[DataProvider('momentsUnderWay')]
    public function testOneSentWhileTheFirstIsUnderWayIsJudgedByNothingUntilItIsDone(string $event, bool $made): void
    {
        $asked = fn(string $amount): ResponseInterface => $this->placeOrder($this->website, $this->plan, $this->berlin, $this->wallet, ['expected_amount' => $amount], 'one-wish');
        $second = null;
        $first = $this->whileListening($event, function () use (&$second, $asked, $made): void {
            if ($second === null && self::opening($made)) {
                $second = false; // what the second raises is not this moment
                // The answer was lost, the price fell meanwhile, the page was read again: pressed at the new one.
                $this->plan->forceFill(['price' => '100000.00'])->save();
                $second = $asked('100000.00');
            }
        }, static fn(): ResponseInterface => $asked('120000.00'));

        self::assertInstanceOf(ResponseInterface::class, $second, 'the second ran while the first was under way');
        self::assertSame([429, CheckoutTurns::UNDER_WAY, '5'], [$second->getStatusCode(), $this->decode($second)['message'], $second->getHeaderLine('Retry-After')], 'not refused for its price: its caller would try anew, beside the first');
        self::assertSame(200, $first->getStatusCode(), (string) $first->getBody());

        $again = $this->decode($asked('100000.00'))['checkout'];
        self::assertSame(['settled', $this->decode($first)['checkout']['order']['id']], [$again['outcome'], $again['order']['id']], 'once done, it is the answer');
        self::assertSame([1, '380000.00'], [Order::query()->count(), $this->ali->balance()], 'one order, one payment');
    }

    /** @return array<string, array{class-string, bool}> */
    public static function momentsUnderWay(): array
    {
        return ['before its order is made' => [TransactionBeginning::class, false], 'before its order is paid' => [TransactionCommitted::class, true]];
    }

    public function testTheTurnIsOverWithItsRequestHoweverItEnds(): void
    {
        $refused = $this->placeOrder($this->website, $this->plan, $this->berlin, $this->wallet, ['expected_amount' => '1000.00'], 'one-wish');
        $again = $this->placeOrder($this->website, $this->plan, $this->berlin, $this->wallet, ['expected_amount' => '120000.00'], 'one-wish');

        self::assertSame([409, 200], [$refused->getStatusCode(), $again->getStatusCode()], 'refused, then free at once');
    }

    public function testAPaidPurchaseAnswersItsKeyWhateverIsAskedOfItNow(): void
    {
        $this->botSettings('client_names', ['name_custom' => true]);
        $this->discountCode('ONCE', 20, ['per_user' => 1]);
        $first = $this->decode($this->placeOrder($this->website, $this->plan, $this->berlin, $this->wallet, ['discount_code' => 'ONCE', 'name_mode' => 'custom', 'client_name' => 'my-vpn'], 'one-wish'))['checkout'];
        self::assertSame(['settled', '404000.00', 'my-vpn'], [$first['outcome'], $this->ali->balance(), $first['subscription']['name']]);

        foreach ([
            'its code is used, and left out' => $this->placeOrder($this->website, $this->plan, $this->berlin, $this->wallet, ['name_mode' => 'custom', 'client_name' => 'my-vpn'], 'one-wish'),
            'the wallet it emptied is no way to pay' => $this->placeOrder($this->website, $this->plan, $this->berlin, $this->card, [], 'one-wish'),
            'the page forgot its name' => $this->placeOrder($this->website, $this->plan, $this->berlin, $this->wallet, [], 'one-wish'),
            'another name is typed' => $this->placeOrder($this->website, $this->plan, $this->berlin, $this->wallet, ['name_mode' => 'custom', 'client_name' => 'other'], 'one-wish'),
            'another location is tried' => $this->placeOrder($this->website, $this->plan, $this->paris, $this->card, ['expected_amount' => '120000.00'], 'one-wish'),
        ] as $case => $again) {
            self::assertSame(200, $again->getStatusCode(), "{$case}: {$again->getBody()}");
            $answer = $this->decode($again)['checkout'];
            self::assertSame(['settled', $first['order']['id'], 'Berlin', 'my-vpn'], [$answer['outcome'], $answer['order']['id'], $answer['order']['server']['name'], $answer['subscription']['name']], $case);
        }
        self::assertSame([1, '404000.00'], [Order::query()->count(), $this->ali->balance()], 'one order, one payment');

        $other = $this->placeOrder($this->website, $this->plan(['name' => 'دیگر'], $this->berlin), $this->berlin, $this->wallet, [], 'one-wish');
        $this->assertRefusedUnder('idempotency_key', RequestKeyReusedException::MESSAGE, $other, message: 'another plan is another wish');
    }

    public function testAReceiptWithSupportIsAPaymentTooSoTheWalletTakesNoSecond(): void
    {
        $this->placeOrder($this->website, $this->plan, $this->berlin, $this->card, [], 'one-wish');
        $this->receipt(Payment::query()->sole());

        $again = $this->decode($this->placeOrder($this->website, $this->plan, $this->berlin, $this->wallet, [], 'one-wish'))['checkout'];

        self::assertSame(['transfer', 'awaiting_review'], [$again['outcome'], $again['order']['payments'][0]['status']]);
        self::assertSame([1, '500000.00'], [Order::query()->count(), $this->ali->balance()]);
    }

    public function testABuiltServicePaidAnswersItsKeyWhateverIsAskedOfItNow(): void
    {
        $this->customServicesOn([$this->berlin, $this->paris]);
        $this->botSettings('client_names', ['name_custom' => true]);
        $order = fn(Server $server, PaymentMethod $method, array $more = [], int $gb = 10): ResponseInterface => $this->send('POST', $this->storeApi($this->website, '/custom-services/orders'), ['gb' => $gb, 'days' => 30, 'server_id' => $server->id, 'method_id' => $method->id] + $more, ['Idempotency-Key' => 'one-wish']);
        $first = $this->decode($order($this->berlin, $this->wallet, ['name_mode' => 'custom', 'client_name' => 'my-vpn']))['checkout'];
        self::assertSame('settled', $first['outcome']);
        $left = $this->ali->balance();

        foreach (['another way to pay, no name' => $order($this->berlin, $this->card), 'another location' => $order($this->paris, $this->wallet)] as $case => $again) {
            self::assertSame(200, $again->getStatusCode(), "{$case}: {$again->getBody()}");
            self::assertSame($first['order']['id'], $this->decode($again)['checkout']['order']['id'], $case);
        }
        $this->assertRefusedUnder('idempotency_key', RequestKeyReusedException::MESSAGE, $order($this->berlin, $this->wallet, gb: 20), message: 'another package');
        self::assertSame([1, $left], [Order::query()->count(), $this->ali->balance()]);
    }

    public function testAPaidRenewalAndAnExtraAnswerTheirKeysWhateverIsAskedOfThemNow(): void
    {
        $this->botSettings('renewal', ['renew_extend' => true, 'renew_reset_time' => true]);
        $this->extrasOnSale();
        $service = $this->subscription($this->ali, $this->plan, $this->berlin, 'ali_1', ['download_bytes' => Traffic::bytesOfGb(18)]);
        FakeProvider::mirror($service);
        $send = fn(string $path, array $body, string $key): ResponseInterface => $this->send('POST', $this->storeApi($this->website, "/subscriptions/{$service->id}/{$path}"), $body, ['Idempotency-Key' => $key]);

        $renewed = $this->decode($send('renewal', ['method_id' => $this->wallet->id, 'method' => 'reset_time'], 'renewal'))['checkout'];
        $extra = $this->decode($send('extra-traffic', ['method_id' => $this->wallet->id, 'gb' => 10], 'extra'))['checkout'];
        self::assertSame(['settled', 'settled'], [$renewed['outcome'], $extra['outcome']]);
        $left = $this->ali->balance();

        self::assertSame($renewed['order']['id'], $this->decode($send('renewal', ['method_id' => $this->card->id], 'renewal'))['checkout']['order']['id'], 'by the first method the page offers, by card');
        self::assertSame($extra['order']['id'], $this->decode($send('extra-traffic', ['method_id' => $this->card->id, 'gb' => 10, 'expected_amount' => '1.00'], 'extra'))['checkout']['order']['id'], 'by card, at another price');
        self::assertSame([2, $left, RenewalMethod::ResetTime], [Order::query()->count(), $this->ali->balance(), Order::query()->findOrFail($renewed['order']['id'])->renewal_method]);
    }

    public function testAGateClosedSinceDoesNotHoldBackAPaidOrdersAnswer(): void
    {
        $app = $this->miniApp();
        $order = fn(Door $door): ResponseInterface => $this->send('POST', $this->storeApi($door, '/orders'), ['plan_id' => $this->plan->id, 'server_id' => $this->berlin->id, 'method_id' => $this->wallet->id], ['Idempotency-Key' => 'one-wish']);
        $first = $this->decode($order($app))['checkout'];
        $this->botSettings('general', ['enabled' => true, 'phone_required' => true]);

        $again = $order($app);

        self::assertSame(200, $again->getStatusCode(), (string) $again->getBody());
        self::assertSame($first['order']['id'], $this->decode($again)['checkout']['order']['id'], 'refused, the customer would verify their number and pay again');
        self::assertSame(1, Order::query()->count());
    }

    /** Whether the running request is in OrderService::open() with no order made (`$made` false), or its order is made. */
    private static function opening(bool $made): bool
    {
        if ($made) {
            return Order::query()->exists();
        }
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? null) === OrderService::class && $frame['function'] === 'open') {
                return Order::query()->doesntExist();
            }
        }

        return false;
    }
}
