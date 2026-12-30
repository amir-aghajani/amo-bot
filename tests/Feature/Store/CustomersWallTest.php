<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Core\Http\ErrorHandler;
use App\Modules\Accounts\Models\CustomerSession;
use App\Modules\Bots\CurrentBot;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Store\Contracts\Door;
use App\Modules\Support\Models\TicketMessage;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\HttpTestCase;
use Tests\Support\ApiDescription;
use Tests\Support\GiftRows;
use Tests\Support\NamedRows;
use Tests\Support\Pixel;
use Tests\Support\WholeDatabase;

/**
 * The wall between customers, and between shops: every route of the Store API that names a row of a customer's own — a
 * service, an order, a payment, a ticket and its picture, a device — answers another customer of the shop, and a
 * customer of another shop, word for word as it answers a number no row has; and nothing of the row's changes. So does
 * every request that names a row in its body or its query: a plan, a way to pay, a gift, a service, whom to send to.
 */
final class CustomersWallTest extends HttpTestCase
{
    use GiftRows;
    use NamedRows;
    use StoreRoutes;
    use WholeDatabase;

    /** What each route that names a customer's own row names, by the address before its `{id}`. */
    private const OWN = ['/subscriptions' => 'subscription', '/orders' => 'order', '/payments' => 'payment', '/tickets' => 'ticket', '/me/sessions' => 'session'];

    /** Rows of the shop's, not of a customer's: anyone reads those on show (StoreCatalogTest, StoreTutorialsTest). */
    private const THE_SHOPS = ['/plans/{id}', '/tutorial/media/{id}'];

    /** A body each write would take, so that only the row it names stands in its way. */
    private const BODIES = [
        'PATCH /subscriptions/{id}' => ['label' => 'گوشی'],
        'POST /subscriptions/{id}/transfer' => ['telegram_id' => 7272],
        'POST /subscriptions/{id}/renewal' => ['method_id' => self::METHOD],
        'POST /subscriptions/{id}/extra-traffic' => ['gb' => 10, 'method_id' => self::METHOD],
        'POST /subscriptions/{id}/extra-time' => ['days' => 7, 'method_id' => self::METHOD],
        'POST /subscriptions/{id}/extra-devices' => ['devices' => 1, 'method_id' => self::METHOD],
        'POST /payments/{id}/transaction' => ['transaction' => '7c2d4206c03a883dd9066d920c5a6d2a0b2b9f1e3f1d5e0c4b7a69788f1a2b3c'],
        'POST /tickets/{id}/messages' => ['body' => 'هنوز وصل نمی‌شود.'],
        'POST /tickets/{id}/rating' => ['rating' => 5],
    ];

    /** Stands in a body for the shop's own wallet method. */
    private const METHOD = 'the wallet';

    /** A number no row of any kind has. */
    private const NOBODY = 987654;

    /** Of what a body or a query names (nameable()), what is a customer's own. */
    private const A_CUSTOMERS = ['subscription', 'notice'];

    private User $ali;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-07 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->ali = $this->wallet($this->customer(['username' => 'ali']), '500000');
    }

    public function testARowOfAnotherCustomersIsAnsweredAsOneThatIsNotThere(): void
    {
        $rows = $this->alisRows();
        $before = $this->kept();
        $routes = $this->ownRoutes();
        $website = $this->website();
        $sara = $this->webCustomer();
        [$agentsWebsite, $agentsApp, $reza] = CurrentBot::run($this->agentBot(), fn(): array => [$this->website(), $this->miniApp(), $this->customer(['first_name' => 'Reza'])]);

        foreach ([
            'another customer, on the website' => [$website, $sara],
            'another customer, in the mini app' => [$this->miniApp(), $sara],
            "another shop's customer of the same Telegram account, on its website" => [$agentsWebsite, $reza],
            "another shop's customer of the same Telegram account, in its mini app" => [$agentsApp, $reza],
        ] as $who => [$door, $user]) {
            $this->bearer($this->customerSession($user));
            foreach ($routes as [$method, $template]) {
                $theirs = $this->ask($door, $method, $template, $rows);
                $none = $this->ask($door, $method, $template, array_map(static fn(): string => '999999', $rows));

                self::assertSame([404, ['message' => ErrorHandler::NOT_FOUND]], $theirs, "{$who}: {$method} {$template}");
                self::assertSame($none, $theirs, "{$who}: {$method} {$template}, as a number no row has");
            }
        }
        self::assertSame($before, $this->kept(), 'nothing of his changed');

        // The rows are what their routes name: he himself finds every one.
        $this->bearer($this->customerSession($this->ali));
        foreach ($routes as [$method, $template]) {
            self::assertNotSame([404, ['message' => ErrorHandler::NOT_FOUND]], $this->ask($website, $method, $template, $rows), "his own: {$method} {$template}");
        }
    }

    /** The second row an address names — a ticket's message — is looked for in the first: one's own ticket opens no other's. */
    public function testARowOfAnotherCustomersNamedAfterOnesOwnIsNotThere(): void
    {
        $rows = $this->alisRows();
        $sara = $this->webCustomer();
        $own = ['ticket' => (string) $this->ticket($sara)->id] + $rows;
        $this->bearer($this->customerSession($sara));

        $asked = 0;
        foreach ($this->ownRoutes() as [$method, $template]) {
            if (substr_count($template, '{') > 1) {
                self::assertStringStartsWith('/tickets/{id}/messages/{message}', $template, "{$template} names a second row of a kind this walk does not make: make one of the asker's own for its first");
                self::assertSame([404, ['message' => ErrorHandler::NOT_FOUND]], $this->ask($this->website(), $method, $template, $own), "{$method} {$template}");
                $asked++;
            }
        }
        self::assertSame(1, $asked);
    }

    /**
     * A row named in a request's body or its query: another shop's — and, of what is a customer's own, another customer's of
     * the same shop — is answered word for word as a number no row has, and nothing is written.
     */
    #[TestWith([true], "another shop's")]
    #[TestWith([false], "another customer's of the shop")]
    public function testARowNamedInABodyOrAQueryIsLookedForAmongOnesOwn(bool $shops): void
    {
        $this->server = $this->sellingServer();
        // Asked in the main shop: the one that sells «سرویس دلخواه» too.
        $this->customServicesOn([$this->server]);
        $website = $this->website();
        $sara = $this->wallet($this->customer(['telegram_id' => 7100, 'first_name' => 'Sara']), '9000000');
        $own = $this->nameable($sara, 7101);
        $theirs = CurrentBot::run($shops ? $this->agentBot(traffic: 1000) : CurrentBot::main(), fn(): array => $this->nameable($shops ? $this->customer(['telegram_id' => 7200]) : $this->ali, 7201));

        $asked = 0;
        foreach ($this->namings($own) as $what => [$kind, $path, $body]) {
            if (!$shops && !in_array($kind, self::A_CUSTOMERS, true)) {
                continue;
            }
            // No limit on tries comes between, and money is sent soon after a sign-in; the first request says when she was last seen.
            Carbon::setTestNow(now()->addMinutes(11));
            $this->bearer($this->customerSession($sara));
            $this->get($this->storeApi($website, '/me'));

            [$method] = explode(' ', $what);
            $ask = function (int $id) use ($website, $method, $path, $body): array {
                $answer = $this->send($method, $this->storeApi($website, $method === 'GET' ? $path . $id : $path), $body === null ? null : $body($id), $method === 'GET' ? [] : ['Idempotency-Key' => bin2hex(random_bytes(8))]);

                return [$answer->getStatusCode(), array_diff_key($this->decode($answer), ['request_id' => 0])];
            };
            $before = $this->everyRow('change_versions');
            $answer = $ask($theirs[$kind]);
            $this->assertNothingWritten($before, $what);
            self::assertSame($ask(self::NOBODY), $answer, "{$what}: as a number no row has");

            // …and their own is taken: what was refused is whose the row is. What it wrote is taken back.
            $this->db()->beginTransaction();
            $taken = $ask($own[$kind]);
            $this->db()->rollBack();
            self::assertContains($taken[0], [200, 201], "{$what}, their own: " . json_encode($taken[1], JSON_UNESCAPED_UNICODE));
            self::assertNotSame($answer, $taken, "{$what}: their own is found");
            $asked++;
        }
        self::assertGreaterThan($shops ? 15 : 2, $asked);
    }

    public function testEveryFieldAndQueryOfTheStoreApiThatNamesARowIsAsked(): void
    {
        $this->server = $this->sellingServer();
        ['fields' => $fields, 'queries' => $queries] = self::namedRows('/api/store/v1/{store}', but: ApiDescription::STAFF);

        self::assertEqualsCanonicalizing([...$fields, ...$queries], array_keys($this->namings($this->nameable($this->ali, 7101))), 'a field or a query parameter that names a row: ask it in namings(), or say in NamedRows::NO_SHOPS_ROW why it names none of a shop');
    }

    /**
     * Every request of the Store API that names a row in its body, or — `null` for the body — at the end of its query:
     * «METHOD path field» as the API description has it, then the row's kind (nameable()), the address with the asker's own
     * rows in it, and the body that names a row by its number.
     *
     * @param array<string, int> $own
     * @return array<string, array{string, string, (\Closure(int): array<string, mixed>)|null}>
     */
    private function namings(array $own): array
    {
        $service = "/subscriptions/{$own['subscription']}";
        $order = ['plan_id' => $own['plan'], 'server_id' => $this->server->id, 'method_id' => $own['method']];
        $built = ['gb' => 10, 'days' => 30, 'server_id' => $this->server->id];
        $check = ['code' => "YALDA{$own['recipient']}"];

        return [
            'POST /orders plan_id' => ['plan', '/orders', static fn(int $row): array => ['plan_id' => $row] + $order],
            'POST /orders method_id' => ['method', '/orders', static fn(int $row): array => ['method_id' => $row] + $order],
            'POST /orders gift_picks' => ['gift', '/orders', static fn(int $row): array => ['gift_picks' => [$row]] + $order],
            'POST /custom-services/orders method_id' => ['method', '/custom-services/orders', static fn(int $row): array => ['method_id' => $row] + $built],
            'POST /subscriptions/{id}/renewal method_id' => ['method', "{$service}/renewal", static fn(int $row): array => ['method_id' => $row]],
            'POST /subscriptions/{id}/renewal plan_id' => ['plan', "{$service}/renewal", static fn(int $row): array => ['plan_id' => $row, 'method_id' => $own['method']]],
            'POST /subscriptions/{id}/renewal gift_picks' => ['gift', "{$service}/renewal", static fn(int $row): array => ['gift_picks' => [$row], 'method_id' => $own['method']]],
            'GET /subscriptions/{id}/renewal plan_id' => ['plan', "{$service}/renewal?plan_id=", null],
            'GET /subscriptions/{id}/renewal gift_picks' => ['gift', "{$service}/renewal?gift_picks=", null],
            'POST /subscriptions/{id}/extra-traffic method_id' => ['method', "{$service}/extra-traffic", static fn(int $row): array => ['gb' => 10, 'method_id' => $row]],
            'POST /subscriptions/{id}/extra-time method_id' => ['method', "{$service}/extra-time", static fn(int $row): array => ['days' => 7, 'method_id' => $row]],
            'POST /subscriptions/{id}/extra-devices method_id' => ['method', "{$service}/extra-devices", static fn(int $row): array => ['devices' => 1, 'method_id' => $row]],
            'POST /subscriptions/{id}/transfer telegram_id' => ['recipient', "{$service}/transfer", static fn(int $row): array => ['telegram_id' => $row]],
            'GET /subscriptions/{id}/transfer telegram_id' => ['recipient', "{$service}/transfer?telegram_id=", null],
            'POST /wallet/top-up method_id' => ['card', '/wallet/top-up', static fn(int $row): array => ['amount' => 50000, 'method_id' => $row]],
            'POST /wallet/transfer telegram_id' => ['recipient', '/wallet/transfer', static fn(int $row): array => ['amount' => 50000, 'telegram_id' => $row]],
            'GET /wallet/transfer telegram_id' => ['recipient', '/wallet/transfer?telegram_id=', null],
            'POST /discount-codes/check plan_id' => ['plan', '/discount-codes/check', static fn(int $row): array => ['for' => 'purchase', 'plan_id' => $row] + $check],
            'POST /discount-codes/check subscription_id' => ['subscription', '/discount-codes/check', static fn(int $row): array => ['for' => 'renewal', 'subscription_id' => $row] + $check],
            'POST /tickets subscription_id' => ['subscription', '/tickets', static fn(int $row): array => ['subject' => 'اتصال', 'body' => 'وصل نمی‌شود.', 'subscription_id' => $row]],
            'POST /notifications/read ids' => ['notice', '/notifications/read', static fn(int $row): array => ['ids' => [$row]]],
        ];
    }

    /**
     * What a request may name of the current shop's and of `$user`'s, everything it is asked for on sale: each row's number
     * by its kind — someone a service or money may be sent to by the Telegram id `$recipient`.
     *
     * @return array<string, int>
     */
    private function nameable(User $user, int $recipient): array
    {
        $this->extraDevicesOnSale();
        $this->walletTransfersOn();
        $this->transfersOn();
        $this->discountCode("YALDA{$recipient}");
        $this->customer(['telegram_id' => $recipient, 'first_name' => 'Reza']);
        $plan = $this->plan([], $this->server);
        $offer = $this->giftOfferRow(items: [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Wallet, 'amount' => '5000']], overrides: ['mode' => GiftMode::Choice, 'on_purchase' => true, 'on_renewal' => true]);

        return [
            'plan' => $plan->id,
            'method' => $this->walletMethod()->id,
            'card' => $this->cardMethod()->id,
            'gift' => $offer->items->last()->id ?? self::fail('no gift'),
            'recipient' => $recipient,
            'subscription' => $this->mirrored($this->subscription($user, $plan, $this->server, "service_{$recipient}"))->id,
            'notice' => Notification::query()->create(['user_id' => $user->id, 'type' => NoticeType::PaymentSettled, 'text' => 'پرداخت شما تایید شد.'])->id,
        ];
    }

    /** @return array<string, string> Ali's row of each kind, and his ticket's message with a picture */
    private function alisRows(): array
    {
        $server = $this->sellingServer();
        $plan = $this->plan([], $server);
        $order = $this->purchaseOrder($this->ali, $plan, $server);
        $ticket = $this->ticket($this->ali);
        $this->customerSession($this->ali);

        return [
            'subscription' => (string) $this->mirrored($this->subscription($this->ali, $plan, $server, 'ali_1'))->id,
            'order' => (string) $order->id,
            'payment' => (string) $this->cardPayment($order, $this->cardMethod())->id,
            'ticket' => (string) $ticket->id,
            'message' => (string) TicketMessage::query()->where('ticket_id', $ticket->id)->sole()->id,
            'session' => (string) CustomerSession::query()->where('user_id', $this->ali->id)->sole()->id,
        ];
    }

    /** @return list<array{string, string}> The routes that name a customer's own row: [method, path as the description has it] */
    private function ownRoutes(): array
    {
        $own = [];
        foreach ($this->storeRoutes() as [$method, $template]) {
            if (!str_contains($template, '{id}') || str_starts_with($template, '/admin/') || in_array($template, self::THE_SHOPS, true)) {
                continue;
            }
            self::assertArrayHasKey((string) strstr($template, '/{id}', true), self::OWN, "{$template} names a row of a kind this walk does not make: add it to OWN");
            $own[] = [$method, $template];
        }
        self::assertGreaterThan(20, count($own));

        return $own;
    }

    /**
     * A route asked with `$rows`: its status, and its answer but for the request's own number.
     *
     * @param array<string, string> $rows
     * @return array{int, array<string, mixed>}
     */
    private function ask(Door $door, string $method, string $template, array $rows): array
    {
        $path = strtr($template, ['{id}' => $rows[self::OWN[(string) strstr($template, '/{id}', true)]], '{message}' => $rows['message']]);
        $body = self::BODIES["{$method} {$template}"] ?? null;
        if (($body['method_id'] ?? null) === self::METHOD) {
            $body['method_id'] = CurrentBot::run($door->shop(), fn(): int => $this->walletMethod()->id);
        }
        $query = $method === 'GET' && str_ends_with($template, '/transfer') ? '?telegram_id=7272' : '';
        $address = $this->storeApi($door, $path . $query);
        $answer = $template === '/payments/{id}/receipt'
            ? $this->upload($address, 'file', 'receipt.png', Pixel::PNG)
            : $this->send($method, $address, $body, $method === 'GET' ? [] : ['Idempotency-Key' => bin2hex(random_bytes(8))]);

        return [$answer->getStatusCode(), array_diff_key($this->decode($answer), ['request_id' => 0])];
    }

    /** @return array<string, list<array<string, mixed>>> What is Ali's, as the database has it */
    private function kept(): array
    {
        $kept = [];
        foreach (['subscriptions' => 'user_id', 'orders' => 'user_id', 'payments' => null, 'tickets' => 'user_id', 'ticket_messages' => null, 'customer_sessions' => 'user_id'] as $table => $owner) {
            // Nobody else has a payment or a ticket in these tests: every row of theirs is his.
            $rows = $this->db()->table($table)->orderBy('id');
            $kept[$table] = ($owner === null ? $rows : $rows->where($owner, $this->ali->id))->get()->map(static fn(object $row): array => (array) $row)->all();
        }

        return $kept;
    }
}
