<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Drivers\Chain\Bsc\WithoutNode;
use App\Modules\Payments\Drivers\Chain\Models\ChainWallet;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;
use Tests\Support\FakeBscNodes;

/**
 * A node of one's own on BNB Smart Chain is the main shop's: the server calls the address, and its word moves the reading
 * of a wallet the shops share. An agent's shop is offered no field for it, whoever opens its form; a save that sends one is
 * refused, and one kept on its method all the same is never asked.
 */
final class BscOwnNodeTest extends HttpTestCase
{
    private Bot $shop;
    private FakeBscNodes $bsc;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->bsc = $this->outgoingFake(FakeBscNodes::class);
        $this->shop = $this->agentBot();
    }

    public function testAnAgentsShopIsOfferedNoNodeAndRefusedOne(): void
    {
        $this->loginAsAgent($this->shop);
        $this->assertNoNodeIn('/api/agent');
    }

    public function testTheOwnerIsRefusedOneInAnAgentsShopToo(): void
    {
        $this->loginAsAdmin();
        self::assertSame(['address', 'node_url'], $this->fields('/api/admin'), 'the main shop\'s own form has it');
        $this->openShop($this->shop);
        $this->assertNoNodeIn('/api/admin');
    }

    /** One that lies about the newest block would carry the shared wallet's cursor past what the main shop's customers pay. */
    public function testANodeKeptOnAnAgentsMethodIsNeverAsked(): void
    {
        $honest = $this->topUp($this->customer(), $this->bscChainMethod(node: ''));
        $this->bsc->late[FakeBscNodes::OWN] = -1_000_000;
        CurrentBot::run($this->shop, function (): void {
            $payment = $this->topUp($this->customer(), $this->bscChainMethod());
            self::assertSame(OnlineState::Waiting, $this->service(OnlinePayments::class)->check($payment));
        });
        self::assertNotContains(FakeBscNodes::OWN, $this->bsc->hosts());
        self::assertSame(1, ChainWallet::query()->count(), 'one wallet, whatever shop asks');

        Carbon::setTestNow(now()->addSeconds(30));
        $this->bsc->pay($honest);
        self::assertSame(OnlineState::Paid, $this->service(OnlinePayments::class)->check($honest));
    }

    private function assertNoNodeIn(string $panel): void
    {
        self::assertSame(['address'], $this->fields($panel));

        $form = ['driver' => 'bscchain', 'label' => 'تتر', 'enabled' => true, 'address' => FakeBscNodes::TYPED];
        foreach ([FakeBscNodes::NODE, 'https://192.168.1.1:8443/x'] as $node) {
            $refused = $this->postJson("{$panel}/payment-methods", $form + ['node_url' => $node, 'clear_node_url' => false]);
            self::assertSame([422, ['address' => [WithoutNode::REFUSED]]], [$refused->getStatusCode(), $this->decode($refused)['errors'] ?? null]);
        }
        self::assertSame(0, CurrentBot::run($this->shop, static fn(): int => PaymentMethod::query()->where('driver', 'bscchain')->count()));

        $added = $this->postJson("{$panel}/payment-methods", $form);
        self::assertSame(201, $added->getStatusCode(), (string) $added->getBody());
        $row = $this->decode($added)['method'];
        self::assertSame(['address' => FakeBscNodes::WALLET], $row['config']);

        unset($form['driver']);
        $saved = $this->putJson("{$panel}/payment-methods/{$row['id']}", ['label' => 'تتر روی BSC'] + $form);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        self::assertSame(422, $this->putJson("{$panel}/payment-methods/{$row['id']}", $form + ['node_url' => FakeBscNodes::NODE])->getStatusCode());
    }

    /** @return list<string> The fields of the driver's form there */
    private function fields(string $panel): array
    {
        $drivers = array_column($this->decode($this->get("{$panel}/payment-methods/drivers"))['drivers'], null, 'key');

        return array_column($drivers['bscchain']['fields'], 'name');
    }

    private function topUp(User $customer, PaymentMethod $method): Payment
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($customer, $method, OrderType::WalletTopUp, '1000000', static fn(?OrderKey $key): Order => $orders->openTopUp($customer, 1_000_000, $key))->payment()->refresh();
    }
}
