<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Models\Server;
use App\Modules\Store\Exceptions\CheckoutRefusedException;
use App\Modules\Store\Models\Website;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransfer;
use App\Support\Money;
use cebe\openapi\spec\Schema;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\HttpTestCase;
use Tests\Support\ApiDescription;

/**
 * The amounts a client of the Store API writes itself, as someone who wants something for nothing writes them: none of
 * nothing, of less than nothing, of a part or of more than is sold is ordered, sent or charged; a wallet one Toman short
 * pays nothing; and a discount code is the code whatever was pasted with it, for as long as it runs and not a second more.
 */
final class StoreAmountsSentTest extends HttpTestCase
{
    private const SARA = 7070;

    private Website $website;

    private User $ali;

    private User $sara;

    private Server $server;

    private Plan $plan;

    private Subscription $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-07 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->website = $this->website();
        $this->server = $this->sellingServer('Berlin');
        $this->plan = $this->plan([], $this->server);
        $this->ali = $this->wallet($this->customer(['username' => 'ali']), '1000000');
        $this->sara = $this->customer(['telegram_id' => self::SARA, 'first_name' => 'Sara']);
        $this->service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_1'));
        $this->extraDevicesOnSale();
        $this->customServicesOn([$this->server]);
        $this->walletTransfersOn();
        $this->bearer($this->customerSession($this->ali));
    }

    /** @return iterable<string, array{string, string, array<string, int|string>}> The address, its field, and the fields beside it. */
    public static function amounts(): iterable
    {
        yield 'extra traffic' => ['/subscriptions/{service}/extra-traffic', 'gb', []];
        yield 'extra time' => ['/subscriptions/{service}/extra-time', 'days', []];
        yield 'extra devices' => ['/subscriptions/{service}/extra-devices', 'devices', []];
        yield "a built service's traffic" => ['/custom-services/orders', 'gb', ['days' => 30]];
        yield "a built service's days" => ['/custom-services/orders', 'days', ['gb' => 10]];
        yield "a built service's traffic, asked the price of" => ['/custom-services/quote', 'gb', ['days' => 30]];
        yield "a built service's days, asked the price of" => ['/custom-services/quote', 'days', ['gb' => 10]];
        yield "a built service's traffic, renewed" => ['/subscriptions/{built}/renewal', 'gb', ['days' => 30]];
        yield "a built service's days, renewed" => ['/subscriptions/{built}/renewal', 'days', ['gb' => 10]];
        yield 'extra traffic a code is tried on' => ['/discount-codes/check', 'gb', ['for' => 'extra_traffic']];
        yield 'extra time a code is tried on' => ['/discount-codes/check', 'days', ['for' => 'extra_time']];
        yield 'extra devices a code is tried on' => ['/discount-codes/check', 'devices', ['for' => 'extra_devices']];
        yield 'a top-up' => ['/wallet/top-up', 'amount', []];
        yield 'money sent' => ['/wallet/transfer', 'amount', ['telegram_id' => self::SARA]];
    }

    /** @param array<string, int|string> $beside */
    #[DataProvider('amounts')]
    public function testAnAmountThatIsNoneOrTooMuchIsRefusedUnderItsField(string $address, string $field, array $beside): void
    {
        // Built by its customer: no plan to renew on.
        $built = $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, 'ali_2'));
        $built->forceFill(['plan_id' => null])->save();
        $quoted = str_ends_with($address, '/quote');
        $checked = str_ends_with($address, '/check');
        $address = $this->storeApi($this->website, strtr($address, ['{service}' => (string) $this->service->id, '{built}' => (string) $built->id]));
        if ($quoted) {
            $beside['server_id'] = $this->server->id;
        } elseif ($checked) {
            $beside += ['code' => $this->discountCode()->code, 'subscription_id' => $this->service->id];
        } elseif ($field !== 'amount') {
            $beside['method_id'] = $this->walletMethod()->id;
        } elseif (!isset($beside['telegram_id'])) {
            $beside['method_id'] = $this->cardMethod()->id;
        }

        $written = [0, -1, -10, 1_000_000_000_000, PHP_INT_MAX, '0', '-10', "\u{2212}10", '۰', '1.5', '10.01', '1e3', '0x10', '10 20', 'ده', '', ' ', '99999999999999999999'];
        $noWholeNumberNorText = [null, 1.5, -0.5, true, [10], ['10' => 10]];
        foreach ([...$written, ...$noWholeNumberNorText] as $i => $amount) {
            // No limit on tries comes between, and money is sent soon after a sign-in.
            Carbon::setTestNow(now()->addMinutes(11));
            $this->bearer($this->customerSession($this->ali));
            if ($i >= count($written)) {
                $this->unchecked();
            }
            $response = $this->send('POST', $address, [$field => $amount] + $beside, ['Idempotency-Key' => "amount-{$i}"]);

            self::assertSame([422, [$field]], [$response->getStatusCode(), array_keys($this->decode($response)['errors'] ?? [])], json_encode($amount) . ': ' . $response->getBody());
        }
        self::assertSame([0, 0, '1000000.00', '0.00'], [Order::query()->count(), WalletTransfer::query()->count(), $this->ali->balance(), $this->sara->balance()]);
    }

    /** Read off the API's description: an amount a client may write in a request added later is tried too. */
    public function testEveryAmountAClientWritesIsTriedAbove(): void
    {
        $written = [];
        foreach (self::apiDescription()->paths as $path => $item) {
            $path = (string) $path;
            if (!str_starts_with($path, '/api/store/v1/{store}/') || str_starts_with($path, ApiDescription::STAFF)) {
                continue;
            }
            foreach ($item->getOperations() as $operation) {
                foreach ($operation->requestBody->content ?? [] as $content) {
                    self::assertInstanceOf(Schema::class, $content->schema);
                    foreach (array_intersect(array_keys($content->schema->properties), ['gb', 'days', 'devices', 'amount', 'quantity', 'count']) as $field) {
                        $written[] = substr($path, strlen('/api/store/v1/{store}')) . " {$field}";
                    }
                }
            }
        }
        $tried = array_map(static fn(array $case): string => strtr($case[0], ['{service}' => '{id}', '{built}' => '{id}']) . " {$case[1]}", array_values(iterator_to_array(self::amounts())));

        self::assertEqualsCanonicalizing(array_values(array_unique($written)), array_values(array_unique($tried)), 'an amount a client writes: give it a line in amounts()');
    }

    public function testAWalletOneTomanShortPaysNothingAndOneThatHoldsThePriceIsEmptied(): void
    {
        $this->wallet($this->ali, '119999');

        $this->assertRefusedUnder('method_id', sprintf(CheckoutRefusedException::SHORT, Money::format(1)), $this->placeOrder($this->website, $this->plan, $this->server, $this->walletMethod()));
        self::assertSame([0, '119999.00'], [Order::query()->count(), $this->ali->balance()]);

        $this->wallet($this->ali, '120000');
        $paid = $this->placeOrder($this->website, $this->plan, $this->server, $this->walletMethod());
        self::assertSame([200, '0.00'], [$paid->getStatusCode(), $this->ali->balance()], (string) $paid->getBody());
    }

    public function testACodeIsReadAsItWasPastedUntilItsLastSecond(): void
    {
        $this->discountCode('NOWRUZ1405', 50, ['ends_at' => '2026-10-07 13:00:00']);
        Carbon::setTestNow('2026-10-07 12:59:59');
        foreach (["\u{200F}nowruz1405\u{200E}", " NowRuz۱۴۰۵\u{200C} ", "\u{2068}NOWRUZ1405\u{2069}"] as $i => $typed) {
            $order = $this->decode($this->placeOrder($this->website, $this->plan, $this->server, $this->walletMethod(), ['discount_code' => $typed], "typed-{$i}"))['checkout']['order'] ?? null;
            self::assertSame(['60000.00', 'NOWRUZ1405'], [$order['amount'] ?? null, $order['discount_code']['code'] ?? null], (string) json_encode($typed));
        }

        Carbon::setTestNow('2026-10-07 13:00:00');
        $this->assertRefusedUnder('discount_code', DiscountCodes::ENDED, $this->placeOrder($this->website, $this->plan, $this->server, $this->walletMethod(), ['discount_code' => 'NOWRUZ1405'], 'late'));
        self::assertSame([3, '820000.00'], [Order::query()->count(), $this->ali->balance()], 'never at the full price in its place');
    }
}
