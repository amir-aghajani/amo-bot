<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Modules\Auth\StaffGrant;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\DepositStatus;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Deposit;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Providers\Models\Server;
use App\Modules\Store\Models\Website;
use App\Modules\Telegram\Broadcasts\Audience;
use App\Modules\Telegram\Broadcasts\BroadcastMode;
use App\Modules\Telegram\Broadcasts\BroadcastService;
use App\Modules\Telegram\Models\Broadcast;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;
use Tests\Support\Pixel;

/**
 * Every operation of the website's admin API done once, through its own door, by an admin of the shop granted everything:
 * what each one answers there is held to the API's description (HttpTestCase), as the panels' is. What an operation does
 * is the panels' tests' to prove, who may ask it StaffApiTest's and RouteGuardsTest's.
 */
final class StaffOperationsTest extends HttpTestCase
{
    use StoreRoutes;

    /** Needs Rikhtam to call the shop back in the middle of it: RikhtamConnectionTest attaches one, from the panel. */
    private const NOT_ASKED = ['POST /admin/payments/{id}/rikhtam'];

    private Website $website;

    private User $ali;

    private Server $server;

    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-08 12:00:00');
        $this->config(['app.url' => 'https://shop.example']);
        $this->telegram();
        $this->withoutQr();
        $this->website = $this->website(['staff_grants' => array_map(static fn(StaffGrant $grant): string => $grant->value, StaffGrant::cases())]);
        $this->server = $this->sellingServer();
        $this->card = $this->cardMethod();
        $this->ali = $this->customer(['telegram_id' => 7002, 'username' => 'ali']);
        $this->loginAsStaff($this->website, $this->customer(['telegram_id' => 7001, 'username' => 'sara', 'first_name' => 'Sara']));
    }

    public function testEachIsDoneByAnAdminGrantedIt(): void
    {
        $operations = $this->shop() + $this->people() + $this->catalogue() + $this->broadcasts() + $this->orders() + $this->payments() + $this->services();

        foreach ($operations as $operation => $ask) {
            $response = $ask();
            self::assertContains($response->getStatusCode(), [200, 201, 204], "{$operation}: {$response->getStatusCode()} {$response->getBody()}");
        }

        // A route added later is asked here too; the reads that name no row are StaffApiTest's.
        $routes = [];
        foreach ($this->storeRoutes() as [$method, $template]) {
            if (str_starts_with($template, '/admin/') && ($method !== 'GET' || str_contains($template, '{'))) {
                $routes[] = "{$method} {$template}";
            }
        }
        self::assertEqualsCanonicalizing(array_values(array_diff($routes, self::NOT_ASKED)), array_keys($operations), 'an operation of the website\'s admin API nobody does here: do it once in the list of its section, or say in NOT_ASKED why it cannot be');
    }

    /** What only some rows carry: the payment a deposit approved, a broadcast's link buttons, the areas these moved. */
    public function testTheListsSayTheDepositsPaymentAndTheBroadcastsButtons(): void
    {
        $payment = $this->paidByCard($this->topUpOrder($this->ali, '50000.00'), $this->card);
        Deposit::query()->create(['source' => 'forapp', 'external_id' => 'sms-1', 'status' => DepositStatus::Matched, 'amount_rial' => 500_000, 'payment_id' => $payment->id, 'received_at' => now()]);
        $button = ['text' => 'خرید', 'url' => 'https://shop.example'];
        $this->service(BroadcastService::class)->start($this->admin(['telegram_id' => 7003]), ['message_id' => 5, 'mode' => BroadcastMode::Copy, 'audience' => Audience::ALL, 'pin' => false, 'buttons' => [[$button]]], 77);

        $deposit = $this->decode($this->read('/deposits'))['deposits'][0]['payment'];
        self::assertSame([$payment->id, $payment->order_id, $this->ali->id], [$deposit['id'], $deposit['order_id'], $deposit['customer']['id']]);
        self::assertSame([[$button]], $this->decode($this->read('/broadcasts'))['broadcasts'][0]['buttons']);
        self::assertArrayHasKey('broadcasts', $this->decode($this->read('/changes'))['versions']);
    }

    /** @return array<string, \Closure(): ResponseInterface> Tickets, reviews, referrals */
    private function shop(): array
    {
        $ticket = $this->ticket($this->ali);
        $picture = 0;

        return [
            'GET /admin/tickets/{id}' => fn() => $this->read("/tickets/{$ticket->id}"),
            'POST /admin/tickets/{id}/messages' => function () use ($ticket, &$picture): ResponseInterface {
                $answered = $this->upload($this->address("/tickets/{$ticket->id}/messages"), 'file', 'guide.png', Pixel::PNG, ['body' => 'این راهنما را ببینید.']);
                $picture = $this->decode($answered)['ticket']['messages'][1]['id'] ?? 0;

                return $answered;
            },
            'GET /admin/tickets/{id}/messages/{message}/attachment' => function () use ($ticket, &$picture): ResponseInterface {
                return $this->read("/tickets/{$ticket->id}/messages/{$picture}/attachment");
            },
            'POST /admin/tickets/{id}/close' => fn() => $this->change('POST', "/tickets/{$ticket->id}/close"),
            'POST /admin/tickets/{id}/reopen' => fn() => $this->change('POST', "/tickets/{$ticket->id}/reopen"),
            'POST /admin/reviews/{id}/approve' => fn() => $this->change('POST', "/reviews/{$this->review($this->ali)->id}/approve"),
            'POST /admin/reviews/{id}/reject' => fn() => $this->change('POST', "/reviews/{$this->review($this->ali)->id}/reject"),
            'DELETE /admin/reviews/{id}' => fn() => $this->change('DELETE', "/reviews/{$this->review($this->ali)->id}"),
            'POST /admin/referrals/alerts/{id}/clear' => fn() => $this->change('POST', "/referrals/alerts/{$this->referralAlert($this->ali)->id}/clear"),
        ];
    }

    /** @return array<string, \Closure(): ResponseInterface> Customers and their groups */
    private function people(): array
    {
        $plan = $this->plan([], $this->server);
        $sara = $this->webCustomer();
        $vip = $this->customerGroup('VIP');
        $plain = $this->customerGroup('عادی');

        return [
            'GET /admin/users/{id}' => fn() => $this->read("/users/{$this->ali->id}"),
            'PATCH /admin/users/{id}' => fn() => $this->change('PATCH', "/users/{$sara->id}", ['status' => 'banned']),
            'GET /admin/users/{id}/wallet' => fn() => $this->read("/users/{$this->ali->id}/wallet"),
            'POST /admin/users/{id}/wallet' => fn() => $this->change('POST', "/users/{$this->ali->id}/wallet", ['type' => 'credit', 'amount' => 500_000]),
            'POST /admin/users/{id}/orders' => fn() => $this->change('POST', "/users/{$this->ali->id}/orders", ['plan_id' => $plan->id, 'server_id' => $this->server->id, 'payment' => 'free'], ['Idempotency-Key' => 'by-hand']),
            'GET /admin/users/{id}/orders/gifts' => fn() => $this->read("/users/{$this->ali->id}/orders/gifts?plan_id={$plan->id}&server_id={$this->server->id}"),
            'PUT /admin/users/{id}/groups' => fn() => $this->change('PUT', "/users/{$this->ali->id}/groups", ['group_ids' => [$vip->id]]),
            'PUT /admin/users/{id}/phone-exempt' => fn() => $this->change('PUT', "/users/{$this->ali->id}/phone-exempt", ['phone_exempt' => true]),
            'POST /admin/users/{id}/message' => fn() => $this->change('POST', "/users/{$this->ali->id}/message", ['text' => 'سلام']),
            'POST /admin/users/{id}/two-factor/disable' => function () use ($sara): ResponseInterface {
                $this->twoFactorOn($this->website, $sara);

                return $this->change('POST', "/users/{$sara->id}/two-factor/disable");
            },
            'POST /admin/users/{id}/sessions/end' => fn() => $this->change('POST', "/users/{$sara->id}/sessions/end"),
            'GET /admin/users/{id}/payment-methods' => fn() => $this->read("/users/{$this->ali->id}/payment-methods"),
            'PUT /admin/users/{id}/payment-methods/{method}' => fn() => $this->change('PUT', "/users/{$this->ali->id}/payment-methods/{$this->card->id}", ['rule' => 'allow']),
            'POST /admin/customer-groups' => fn() => $this->change('POST', '/customer-groups', ['name' => 'تازه']),
            'POST /admin/customer-groups/reorder' => fn() => $this->change('POST', '/customer-groups/reorder', ['ids' => [$plain->id, $vip->id]]),
            'PUT /admin/customer-groups/{id}' => fn() => $this->change('PUT', "/customer-groups/{$vip->id}", ['name' => 'ویژه']),
            'DELETE /admin/customer-groups/{id}' => fn() => $this->change('DELETE', "/customer-groups/{$plain->id}"),
        ];
    }

    /** @return array<string, \Closure(): ResponseInterface> Plans and their categories */
    private function catalogue(): array
    {
        $monthly = $this->category(['name' => 'ماهانه']);
        $weekly = $this->category(['name' => 'هفتگی']);
        $plan = $this->plan(['name' => 'یک‌ماهه ۱'], $this->server);
        $other = $this->plan(['name' => 'یک‌ماهه ۲'], $this->server);
        $form = ['name' => 'یک‌ماهه ۳', 'description' => '', 'price' => '120000', 'duration_days' => 30, 'traffic_gb' => 30, 'ip_limit' => 2, 'is_active' => true, 'servers' => [['server_id' => $this->server->id, 'all_inbounds' => true]]];
        $prices = ['plan_ids' => [$plan->id], 'direction' => 'increase', 'mode' => 'percent', 'value' => '10', 'round_to' => 1000, 'prices' => ['price']];

        return [
            'POST /admin/plans/categories' => fn() => $this->change('POST', '/plans/categories', ['name' => 'سالانه', 'is_active' => true]),
            'POST /admin/plans/categories/reorder' => fn() => $this->change('POST', '/plans/categories/reorder', ['ids' => [$weekly->id, $monthly->id]]),
            'PUT /admin/plans/categories/{id}' => fn() => $this->change('PUT', "/plans/categories/{$monthly->id}", ['name' => 'یک‌ماهه‌ها', 'is_active' => true]),
            'PATCH /admin/plans/categories/{id}' => fn() => $this->change('PATCH', "/plans/categories/{$monthly->id}", ['is_active' => false]),
            'DELETE /admin/plans/categories/{id}' => fn() => $this->change('DELETE', "/plans/categories/{$weekly->id}"),
            'POST /admin/plans' => fn() => $this->change('POST', '/plans', $form),
            'POST /admin/plans/reorder' => fn() => $this->change('POST', '/plans/reorder', ['ids' => [$other->id, $plan->id]]),
            'POST /admin/plans/prices/preview' => fn() => $this->change('POST', '/plans/prices/preview', $prices),
            'POST /admin/plans/prices' => fn() => $this->change('POST', '/plans/prices', $prices),
            'PUT /admin/plans/{id}' => fn() => $this->change('PUT', "/plans/{$plan->id}", ['name' => 'یک‌ماهه ویژه'] + $form),
            'PATCH /admin/plans/{id}' => fn() => $this->change('PATCH', "/plans/{$plan->id}", ['is_active' => false]),
            'POST /admin/plans/{id}/duplicate' => fn() => $this->change('POST', "/plans/{$plan->id}/duplicate"),
            'DELETE /admin/plans/{id}' => fn() => $this->change('DELETE', "/plans/{$other->id}"),
        ];
    }

    /** @return array<string, \Closure(): ResponseInterface> The bot's broadcasts */
    private function broadcasts(): array
    {
        $boss = $this->admin(['telegram_id' => 7003]);
        $start = fn(bool $pin): Broadcast => $this->service(BroadcastService::class)->start($boss, ['message_id' => 5, 'mode' => BroadcastMode::Copy, 'audience' => Audience::ALL, 'pin' => $pin], 77);
        $pinned = $start(true);
        $this->service(BroadcastService::class)->process($pinned, 50);
        $running = $start(false);

        return [
            'POST /admin/broadcasts/{id}/pause' => fn() => $this->change('POST', "/broadcasts/{$running->id}/pause"),
            'POST /admin/broadcasts/{id}/resume' => fn() => $this->change('POST', "/broadcasts/{$running->id}/resume"),
            'POST /admin/broadcasts/{id}/cancel' => fn() => $this->change('POST', "/broadcasts/{$running->id}/cancel"),
            'POST /admin/broadcasts/{id}/unpin' => fn() => $this->change('POST', "/broadcasts/{$pinned->id}/unpin"),
        ];
    }

    /** @return array<string, \Closure(): ResponseInterface> Orders */
    private function orders(): array
    {
        $plan = $this->plan([], $this->server);
        $open = $this->purchaseOrder($this->ali, $plan, $this->server);
        $failed = $this->topUpOrder($this->ali, '50000.00', ['status' => OrderStatus::Failed]);
        $this->cardPayment($failed, $this->card, ['status' => PaymentStatus::Paid, 'paid_at' => now()]);

        return [
            'GET /admin/orders/{id}' => fn() => $this->read("/orders/{$open->id}"),
            'POST /admin/orders/{id}/retry' => fn() => $this->change('POST', "/orders/{$failed->id}/retry"),
            'POST /admin/orders/{id}/cancel' => fn() => $this->change('POST', "/orders/{$open->id}/cancel", []),
        ];
    }

    /** @return array<string, \Closure(): ResponseInterface> Payments */
    private function payments(): array
    {
        // Several of his receipts wait at once.
        $this->botSettings('payments', ['receipt_single' => false]);
        $topUp = fn(string $amount) => $this->cardPayment($this->topUpOrder($this->ali, $amount), $this->card);
        $waiting = $topUp('10000.00');
        $uploaded = $topUp('11000.00');
        $approved = $this->receipt($topUp('12000.00'));
        $rejected = $this->receipt($topUp('13000.00'));
        $dismissed = $this->receipt($topUp('14000.00'));
        $refunded = $this->paidByCard($this->topUpOrder($this->ali, '15000.00'), $this->card);
        $undelivered = $this->cardPayment($this->topUpOrder($this->ali, '16000.00', ['status' => OrderStatus::Failed]), $this->card, ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        $bitpay = $this->bitPayIr();
        $orders = $this->service(OrderService::class);
        $online = $this->service(Checkout::class)->pay($this->ali, $this->bitPayIrMethod(), OrderType::WalletTopUp, '50000', fn(?OrderKey $key): Order => $orders->openTopUp($this->ali, 50_000, $key))->payment()->refresh();

        return [
            'GET /admin/payments/{id}' => fn() => $this->read("/payments/{$waiting->id}"),
            'GET /admin/payments/{id}/receipt' => function () use ($uploaded): ResponseInterface {
                // The customer sends it from the website; the admin reads it there.
                $admin = $this->bearerOf($this->ali);
                self::assertSame(200, $this->upload($this->storeApi($this->website, "/payments/{$uploaded->id}/receipt"), 'file', 'receipt.png', Pixel::PNG)->getStatusCode());
                $admin();

                return $this->read("/payments/{$uploaded->id}/receipt");
            },
            'GET /admin/payments/{id}/rikhtam' => fn() => $this->read("/payments/{$approved->id}/rikhtam"),
            'POST /admin/payments/{id}/remind' => fn() => $this->change('POST', "/payments/{$waiting->id}/remind"),
            'POST /admin/payments/{id}/cancel' => fn() => $this->change('POST', "/payments/{$waiting->id}/cancel", []),
            'POST /admin/payments/{id}/approve' => fn() => $this->change('POST', "/payments/{$approved->id}/approve"),
            'POST /admin/payments/{id}/reject' => fn() => $this->change('POST', "/payments/{$rejected->id}/reject", ['note' => 'ناخوانا']),
            'POST /admin/payments/dismiss' => fn() => $this->change('POST', '/payments/dismiss', ['ids' => [$dismissed->id]]),
            'POST /admin/payments/{id}/retry' => fn() => $this->change('POST', "/payments/{$undelivered->id}/retry"),
            'POST /admin/payments/{id}/refund' => fn() => $this->change('POST', "/payments/{$refunded->id}/refund", []),
            'POST /admin/payments/{id}/check' => fn() => $this->change('POST', "/payments/{$online->id}/check"),
            'POST /admin/payments/{id}/transaction' => fn() => $this->change('POST', "/payments/{$online->id}/transaction", ['transaction' => $bitpay->pay((string) $online->reference)]),
        ];
    }

    /** @return array<string, \Closure(): ResponseInterface> Services */
    private function services(): array
    {
        $plan = $this->plan([], $this->server);
        $service = $this->mirrored($this->subscription($this->ali, $plan, $this->server, 'ali_1'));
        $given = $this->mirrored($this->subscription($this->ali, $plan, $this->server, 'ali_2'));
        $deleted = $this->mirrored($this->subscription($this->ali, $plan, $this->server, 'ali_3'));
        $other = $this->sellingServer('هلند');
        $this->customer(['telegram_id' => 7070, 'username' => 'reza']);

        return [
            'GET /admin/subscriptions/{id}' => fn() => $this->read("/subscriptions/{$service->id}"),
            'POST /admin/subscriptions/{id}/sync' => fn() => $this->change('POST', "/subscriptions/{$service->id}/sync"),
            'POST /admin/subscriptions/{id}/extend' => fn() => $this->change('POST', "/subscriptions/{$service->id}/extend", ['days' => 3, 'traffic_gb' => 0]),
            'POST /admin/subscriptions/{id}/disable' => fn() => $this->change('POST', "/subscriptions/{$service->id}/disable", []),
            'POST /admin/subscriptions/{id}/enable' => fn() => $this->change('POST', "/subscriptions/{$service->id}/enable"),
            'POST /admin/subscriptions/{id}/move' => fn() => $this->change('POST', "/subscriptions/{$service->id}/move", ['server_id' => $other->id]),
            'GET /admin/subscriptions/{id}/usage-charges' => fn() => $this->read("/subscriptions/{$service->id}/usage-charges"),
            'GET /admin/subscriptions/{id}/refund-quote' => fn() => $this->read("/subscriptions/{$deleted->id}/refund-quote"),
            'POST /admin/subscriptions/{id}/delete' => fn() => $this->change('POST', "/subscriptions/{$deleted->id}/delete", []),
            'GET /admin/subscriptions/{id}/transfer' => fn() => $this->read("/subscriptions/{$given->id}/transfer?telegram_id=7070"),
            'POST /admin/subscriptions/{id}/transfer' => fn() => $this->change('POST', "/subscriptions/{$given->id}/transfer", ['telegram_id' => 7070]),
        ];
    }

    /** Sign `$user` in as the customer whose requests follow; what puts the admin back. */
    private function bearerOf(User $user): \Closure
    {
        $sara = User::query()->where('telegram_id', 7001)->sole();
        $this->bearer($this->customerSession($user));

        return fn() => $this->loginAsStaff($this->website, $sara);
    }

    private function read(string $path): ResponseInterface
    {
        return $this->get($this->address($path));
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string> $headers
     */
    private function change(string $method, string $path, ?array $body = null, array $headers = []): ResponseInterface
    {
        return $this->send($method, $this->address($path), $body, $headers);
    }

    private function address(string $path): string
    {
        return $this->storeApi($this->website, '/admin' . $path);
    }
}
