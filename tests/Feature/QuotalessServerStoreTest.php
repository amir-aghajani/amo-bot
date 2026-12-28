<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Orders\Models\Order;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Store\Services\CustomerCheckout;
use Tests\Fakes\FakeProvider;
use Tests\Fakes\FakeQuotalessDriver;
use Tests\HttpTestCase;

/**
 * The website's customer at a server whose panel holds no traffic limit (QuotalessServerGatesTest has the rest): a plan
 * with a limit is neither listed there, nor sold, nor a renewal of the service they have there — refused before an order
 * is made or a Toman taken —, and one of unlimited traffic is.
 */
final class QuotalessServerStoreTest extends HttpTestCase
{
    protected function tearDown(): void
    {
        $this->service(ProviderRegistry::class)->unregister(FakeQuotalessDriver::KEY);

        parent::tearDown();
    }

    public function testACustomerBuysAndRenewsThereOnlyByAPlanOfUnlimitedTraffic(): void
    {
        $this->telegram();
        $this->withoutQr();
        $this->fakePanel();
        $this->service(ProviderRegistry::class)->register(new FakeQuotalessDriver());
        $server = $this->fakeServer('وایرگارد', ['driver' => FakeQuotalessDriver::KEY]);
        $limited = $this->plan(['name' => 'حجمی'], $server);
        $unlimited = $this->plan(['name' => 'نامحدود', 'traffic_gb' => 0], $server);
        $website = $this->website();
        $wallet = $this->walletMethod();
        $ali = $this->wallet($this->customer(['username' => 'ali']), '500000');
        $this->bearer($this->customerSession($ali));

        self::assertStringNotContainsString('حجمی', (string) $this->get($this->storeApi($website, '/plans'))->getBody(), 'not listed');
        $this->assertRefusedUnder('plan_id', CustomerCheckout::NOT_ON_SALE, $this->placeOrder($website, $limited, $server, $wallet), message: 'the customer reads what they do of any plan no server can sell');
        self::assertSame([0, '500000.00', []], [Order::query()->count(), $ali->balance(), FakeProvider::$created]);

        $bought = $this->decode($this->placeOrder($website, $unlimited, $server, $wallet, key: 'key-2'))['checkout']['subscription'];
        self::assertSame(0, $bought['traffic']['limit_bytes'] ?? 0);

        $renewal = $this->storeApi($website, "/subscriptions/{$bought['id']}/renewal");
        self::assertSame([$unlimited->id], array_column($this->decode($this->get("{$renewal}-plans"))['plans'], 'id'));
        $this->assertRefusedUnder('plan_id', CustomerCheckout::PLAN_NOT_OFFERED, $this->send('POST', $renewal, ['method_id' => $wallet->id, 'plan_id' => $limited->id], ['Idempotency-Key' => 'renew-1']));
        self::assertSame([1, '380000.00'], [Order::query()->count(), $ali->balance()], 'only the purchase');
        $renewed = $this->decode($this->send('POST', $renewal, ['method_id' => $wallet->id, 'plan_id' => $unlimited->id], ['Idempotency-Key' => 'renew-2']));
        self::assertSame('fulfilled', $renewed['checkout']['order']['status']);
    }
}
