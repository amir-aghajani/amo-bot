<?php

declare(strict_types=1);

namespace Tests\Support;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Psr\Http\Message\RequestInterface;

/**
 * Connectix's Seller External API 1.2.0 as its spec says it (seller-external-api-v1.2.0.json), under `BASE` — the
 * reseller panel tests/Fixtures/custom-panel-connectix.json describes to «پنل سفارشی»: a Bearer token on every call (401
 * without); users made on an enabled plan by a multipart form (a password of 5 to 8 characters; the panel makes the
 * username, `PREFIX` and random letters, and answers the client's UUID), listed newest first a page at a time
 * (`recordPerPage` at most 100, `name` and `username` matched in part), shown by id, edited (only the fields sent),
 * switched, deleted (queued plans refunded, `refund_message`); plans bought again (queued behind the active one, which
 * stays as it is until it ends; at once when none is active) and given days (1 to 100, on the active or an expired
 * plan); the seller's balance. Every create and plan bought costs the plan's price against the credit: past it, or with
 * the account blocked (`$blocked`), a 403. A user whose plan ended has `active_plan: null` and `is_expired: true`, its
 * last end kept. Validation failures are Laravel's 422 shapes.
 *
 * Time is the app's clock (Carbon's test now): a test moves it, or ends a plan now (endPlan()). A test may lose the
 * answer to a call the panel did (`$loses`: it times out as cURL does) or have it fail with a 500 after it was done
 * (`$fails`), and counts what was bought (purchases()): a purchase never made twice. It is a Guzzle handler:
 * TestCase::outgoingFake() makes it the transport of the container's outgoing client.
 */
final class FakeConnectix
{
    public const TOKEN = 'cx-seller-token-5f2a9e17';

    /** The API's path under the panel's address. */
    public const BASE = '/externel/v1';

    /** The seller's prefix on every username the panel makes. */
    public const PREFIX = 'amo';

    /** 15 GB, 30 + 3 days, one device. */
    public const PLAN_15 = 'f6064afb-9547-438c-8ced-6359356cf230';

    /** 45 GB, 30 + 3 days, one device. */
    public const PLAN_45 = 'f59629bd-c2e2-47a8-9487-fdf794ef47c4';

    /** Unlimited traffic, 360 + 30 days, four devices. */
    public const PLAN_UNLIMITED = '240e3b24-8c5f-44d9-95c3-3ba6a6185c3b';

    /** A plan of the seller's that is not sold from the panel or the API. */
    public const PLAN_HIDDEN = '0b8d3c1e-6f2a-4e7b-9c5d-1a2b3c4d5e6f';

    /** @var array<string, array<string, mixed>> The seller's plans, by id */
    public array $plans = [];

    /** @var array<string, array<string, mixed>> Users, by id, as kept (moments as unix seconds, plans included) */
    public array $clients = [];

    /** @var array<string, array<string, mixed>> Users deleted, by id, as they were kept: what a test reads of one gone */
    public array $deleted = [];

    /** @var list<array{client: string, plan: string, via: string}> Every plan bought: by a create (`store`) or again (`add-plan`) */
    public array $purchases = [];

    /** @var list<string> Requests made, as "METHOD /path" (under BASE) */
    public array $calls = [];

    /** The seller's wallet, in IRT. */
    public float $wallet = 0;

    /** Credit allowed above the wallet; null: no limit. */
    public ?float $creditLimit = 1_000_000;

    /** This month's invoice so far. */
    public float $invoice = 0;

    /** An invoice older than 7 days unpaid: sales refused. */
    public bool $blocked = false;

    /** A call the panel does and then never answers (cURL times out): "METHOD /path"; one call, then null again. */
    public ?string $loses = null;

    /** A call the panel does and then answers with a 500: "METHOD /path"; one call, then null again. */
    public ?string $fails = null;

    /** Ordering of users, newest last. */
    private int $made = 0;

    public function __construct()
    {
        $this->plans = [
            self::PLAN_15 => self::plan(self::PLAN_15, '(1x) 15GB-1M + 3D', 45000, 60000, 1, 'Months', 33, 1, 15),
            self::PLAN_45 => self::plan(self::PLAN_45, '(1x) 45GB-1M + 3D', 90000, 120000, 1, 'Months', 33, 1, 45),
            self::PLAN_UNLIMITED => self::plan(self::PLAN_UNLIMITED, '(4x) Unlimited-12M + 30D', 900000, 1200000, 12, 'Months', 390, 4, null),
            self::PLAN_HIDDEN => ['is_displayed_in_panel' => false] + self::plan(self::PLAN_HIDDEN, '(1x) 5GB-7D', 10000, 15000, 7, 'Days', 7, 1, 5),
        ];
    }

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();
        $route = str_starts_with($path, self::BASE) ? substr($path, strlen(self::BASE)) : $path;
        $this->calls[] = "{$method} {$route}";
        $this->settle();
        $answer = $this->answer($request, $method, $route);
        if ($this->loses === "{$method} {$route}") {
            $this->loses = null;

            return new RejectedPromise(new ConnectException('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received', $request));
        }
        if ($this->fails === "{$method} {$route}") {
            $this->fails = null;

            return new FulfilledPromise(self::json(500, ['message' => 'Server Error']));
        }

        return new FulfilledPromise($answer);
    }

    /** How many plans were bought — by `$via` alone (`store`, `add-plan`) when given. */
    public function purchases(?string $via = null): int
    {
        return count(array_filter($this->purchases, static fn(array $purchase): bool => $via === null || $purchase['via'] === $via));
    }

    /** The id of the one user named `$name` (the `name` the shop sent); null for none. */
    public function idOf(string $name): ?string
    {
        foreach ($this->clients as $id => $client) {
            if ($client['name'] === $name) {
                return $id;
            }
        }

        return null;
    }

    /**
     * The user `$id` as the API shows it (Show User's `client`).
     *
     * @return array<string, mixed>
     */
    public function shown(string $id): array
    {
        $this->settle();

        return $this->client($this->clients[$id], withPlans: true);
    }

    /** End user `$id`'s active plan now, as its days running out would: the next queued one starts. */
    public function endPlan(string $id): void
    {
        foreach ($this->clients[$id]['plans'] as $i => $plan) {
            if ($plan['is_active']) {
                $this->clients[$id]['plans'][$i]['expire_date'] = Carbon::now()->getTimestamp();
            }
        }
        $this->settle();
    }

    /** `$gb` of user `$id`'s active plan used. */
    public function use(string $id, float $gb): void
    {
        foreach ($this->clients[$id]['plans'] as $i => $plan) {
            if ($plan['is_active']) {
                $this->clients[$id]['plans'][$i]['used_traffic'] = $gb;
            }
        }
    }

    /** What the seller may still spend; null: no limit. */
    public function available(): ?float
    {
        return $this->creditLimit === null ? null : $this->creditLimit + $this->wallet - $this->invoice;
    }

    private function answer(RequestInterface $request, string $method, string $route): Response
    {
        if ($request->getHeaderLine('Authorization') !== 'Bearer ' . self::TOKEN) {
            return self::json(401, ['message' => 'Unauthenticated.']);
        }
        parse_str($request->getUri()->getQuery(), $query);

        return match ("{$method} {$route}") {
            'GET /clients' => $this->list($query),
            'GET /clients/show' => $this->show($query),
            'POST /clients/store' => $this->store(self::multipart($request)),
            'POST /clients/update' => $this->update(self::body($request)),
            'POST /clients/update-is-active' => $this->switch(self::body($request)),
            'POST /clients/delete' => $this->delete(self::body($request)),
            'GET /clients/get-enabled-plans' => self::json(200, ['plans' => array_values(array_map(self::enabledPlan(...), array_filter($this->plans, self::enabled(...))))]),
            'POST /clients/add-plan' => $this->addPlan(self::body($request)),
            'POST /clients/extend-plan' => $this->extendPlan(self::body($request)),
            'GET /seller/balance' => self::json(200, $this->balance()),
            default => self::json(404, ['message' => "The route {$route} could not be found."]),
        };
    }

    /** @param array<mixed> $query */
    private function list(array $query): Response
    {
        $errors = [];
        $page = $query['page'] ?? 1;
        if (!self::whole($page) || (int) $page < 1) {
            $errors['page'] = ['The page field must be at least 1.'];
        }
        $perPage = $query['recordPerPage'] ?? 20;
        if (!self::whole($perPage) || (int) $perPage < 1 || (int) $perPage > 100) {
            $errors['recordPerPage'] = ['The record per page field must be between 1 and 100.'];
        }
        foreach (['username' => 100, 'name' => 255] as $field => $most) {
            if (isset($query[$field]) && (!is_string($query[$field]) || mb_strlen($query[$field]) > $most)) {
                $errors[$field] = ["The {$field} field must not be greater than {$most} characters."];
            }
        }
        if ($errors !== []) {
            return self::invalid($errors);
        }
        $page = (int) $page;
        $perPage = (int) $perPage;
        $found = array_filter($this->clients, static function (array $client) use ($query): bool {
            foreach (['username', 'name'] as $field) {
                if (($query[$field] ?? '') !== '' && mb_stripos((string) $client[$field], (string) $query[$field]) === false) {
                    return false;
                }
            }

            return true;
        });
        usort($found, static fn(array $a, array $b): int => $b['made'] <=> $a['made']);
        $total = count($found);
        $last = max(1, (int) ceil($total / $perPage));
        $url = static fn(int $to): string => 'https://seller-api.connectix.vip' . self::BASE . "/clients?page={$to}";

        return self::json(200, [
            'total_clients' => count($this->clients),
            'clients' => [
                'data' => array_map(fn(array $client): array => $this->client($client), array_slice($found, ($page - 1) * $perPage, $perPage)),
                'current_page' => $page,
                'last_page' => $last,
                'per_page' => $perPage,
                'total' => $total,
                'next_page_url' => $page < $last ? $url($page + 1) : null,
                'prev_page_url' => $page > 1 ? $url($page - 1) : null,
            ],
        ]);
    }

    /** @param array<mixed> $query */
    private function show(array $query): Response
    {
        $id = $query['id'] ?? null;
        if (!is_string($id) || $id === '') {
            return self::invalid(['id' => ['The id field is required.']]);
        }
        if (!self::uuid($id)) {
            return self::invalid(['id' => ['The id field must be a valid UUID.']]);
        }
        if (!isset($this->clients[$id])) {
            return self::json(404, ['message' => 'Client not found.']);
        }

        return self::json(200, ['client' => $this->client($this->clients[$id], withPlans: true)]);
    }

    /** @param array<string, string> $form */
    private function store(array $form): Response
    {
        $errors = [];
        $password = $form['password'] ?? '';
        if ($password === '') {
            $errors['password'] = ['The password field is required.'];
        } elseif (mb_strlen($password) < 5 || mb_strlen($password) > 8) {
            $errors['password'] = mb_strlen($password) < 5 ? ['The password must be at least 5 characters.'] : ['The password must not be greater than 8 characters.'];
        }
        $planId = $form['plan_id'] ?? '';
        if ($planId === '') {
            $errors['plan_id'] = ['The plan id field is required.'];
        } elseif (!isset($this->plans[$planId]) || !self::enabled($this->plans[$planId])) {
            $errors['plan_id'] = ['The selected plan id is invalid.'];
        }
        if ($errors !== []) {
            return self::invalid($errors);
        }
        $refused = $this->charge($this->plans[$planId]);
        if ($refused !== null) {
            return $refused;
        }

        $id = self::newUuid();
        do {
            $username = self::PREFIX . substr(str_shuffle(str_repeat('abcdefghijklmnopqrstuvwxyz', 5)), 0, 5);
        } while (array_filter($this->clients, static fn(array $client): bool => $client['username'] === $username) !== []);
        $this->clients[$id] = [
            'id' => $id,
            'username' => $username,
            'password' => $password,
            'name' => ($form['name'] ?? '') !== '' ? $form['name'] : null,
            'email' => ($form['email'] ?? '') !== '' ? $form['email'] : null,
            'phone' => ($form['phone'] ?? '') !== '' ? $form['phone'] : null,
            'telegram_id' => ($form['telegram_id'] ?? '') !== '' ? $form['telegram_id'] : null,
            'chat_id' => ($form['chat_id'] ?? '') !== '' ? $form['chat_id'] : null,
            'is_active' => true,
            'is_child_protection_enabled' => in_array($form['is_child_protection_enabled'] ?? '', ['1', 'true'], true),
            'created_at' => Carbon::now()->getTimestamp(),
            'subscription_link' => 'https://sub.connectix.example/s/' . bin2hex(random_bytes(8)),
            'notes' => null,
            'plans' => [],
            'made' => ++$this->made,
        ];
        $this->give($id, $planId, 'store');

        return self::json(200, [
            'message' => 'client has been created',
            'client_id' => $id,
            'text_to_copy' => sprintf("plan: %s\n\nusername: `%s`\npassword: `%s`", $this->plans[$planId]['title'], $username, $password),
        ]);
    }

    /** @param array<mixed> $body */
    private function update(array $body): Response
    {
        $id = $this->known($body);
        if ($id instanceof Response) {
            return $id;
        }
        $errors = [];
        if (array_key_exists('password', $body) && (!is_string($body['password']) || mb_strlen($body['password']) < 5)) {
            $errors['password'] = ['The password field must be at least 5 characters.'];
        }
        foreach (['name', 'email', 'phone', 'telegram_id', 'notes'] as $field) {
            if (array_key_exists($field, $body) && $body[$field] !== null && !is_string($body[$field])) {
                $errors[$field] = ["The {$field} field must be a string."];
            }
        }
        if (array_key_exists('chat_id', $body) && $body['chat_id'] !== null && !is_int($body['chat_id'])) {
            $errors['chat_id'] = ['The chat id field must be an integer.'];
        }
        if (array_key_exists('is_child_protection_enabled', $body) && !is_bool($body['is_child_protection_enabled'])) {
            $errors['is_child_protection_enabled'] = ['The is child protection enabled field must be true or false.'];
        }
        if ($errors !== []) {
            return self::invalid($errors);
        }
        foreach (['name', 'password', 'email', 'phone', 'chat_id', 'telegram_id', 'is_child_protection_enabled', 'notes'] as $field) {
            if (array_key_exists($field, $body)) {
                $this->clients[$id][$field] = $body[$field];
            }
        }

        return self::json(200, ['message' => 'client has been updated', 'client' => $this->client($this->clients[$id])]);
    }

    /** @param array<mixed> $body */
    private function switch(array $body): Response
    {
        $id = $this->known($body);
        if ($id instanceof Response) {
            return $id;
        }
        if (!array_key_exists('is_active', $body)) {
            return self::invalid(['is_active' => ['The is active field is required.']]);
        }
        if (!is_bool($body['is_active'])) {
            return self::invalid(['is_active' => ['The is active field must be true or false.']]);
        }
        $this->clients[$id]['is_active'] = $body['is_active'];

        return self::json(200, ['message' => 'client has been updated', 'client' => $this->client($this->clients[$id])]);
    }

    /** @param array<mixed> $body */
    private function delete(array $body): Response
    {
        $id = $body['id'] ?? null;
        if (!is_string($id) || !self::uuid($id)) {
            return self::invalid(['id' => [is_string($id) && $id !== '' ? 'The id field must be a valid UUID.' : 'The id field is required.']]);
        }
        if (!isset($this->clients[$id])) {
            return self::json(404, ['message' => 'Record not found.']);
        }
        $refund = 0.0;
        foreach ($this->clients[$id]['plans'] as $plan) {
            if ($plan['is_in_queue']) {
                $refund += (float) $this->plans[$plan['plan_id']]['price'];
            }
        }
        $this->invoice -= $refund;
        $this->deleted[$id] = $this->clients[$id];
        unset($this->clients[$id]);

        return self::json(200, ['message' => 'client has been deleted', 'refund_message' => $refund > 0 ? sprintf('مبلغ %s تومان به حساب شما برگشت.', number_format($refund)) : '']);
    }

    /** @param array<mixed> $body */
    private function addPlan(array $body): Response
    {
        $errors = [];
        $id = $body['id'] ?? null;
        if (!is_string($id) || $id === '') {
            $errors['id'] = ['The id field is required.'];
        } elseif (!isset($this->clients[$id])) {
            $errors['id'] = ['The selected id is invalid.'];
        }
        $planId = $body['plan_id'] ?? null;
        if (!is_string($planId) || $planId === '') {
            $errors['plan_id'] = ['The plan id field is required.'];
        } elseif (!isset($this->plans[$planId]) || !self::enabled($this->plans[$planId])) {
            $errors['plan_id'] = ['The selected plan id is invalid.'];
        }
        if ($errors !== [] || !is_string($id) || !is_string($planId)) {
            return self::invalid($errors);
        }
        $refused = $this->charge($this->plans[$planId]);
        if ($refused !== null) {
            return $refused;
        }
        $this->give($id, $planId, 'add-plan');

        return self::json(200, ['message' => 'plan has been added']);
    }

    /** @param array<mixed> $body */
    private function extendPlan(array $body): Response
    {
        $errors = [];
        foreach (['id', 'client_plan_id'] as $field) {
            if (!is_string($body[$field] ?? null) || $body[$field] === '') {
                $errors[$field] = ['The ' . str_replace('_', ' ', $field) . ' field is required.'];
            }
        }
        $days = $body['extend_days'] ?? null;
        if ($days === null) {
            $errors['extend_days'] = ['The extend days field is required.'];
        } elseif (!is_int($days)) {
            $errors['extend_days'] = ['The extend days field must be an integer.'];
        } elseif ($days < 1 || $days > 100) {
            $errors['extend_days'] = ['The extend days field must be between 1 and 100.'];
        }
        if ($errors !== [] || !is_string($body['id']) || !is_string($body['client_plan_id']) || !is_int($days)) {
            return self::invalid($errors);
        }
        $id = $body['id'];
        if (!isset($this->clients[$id])) {
            return self::json(404, ['message' => 'Record not found.']);
        }
        $index = null;
        foreach ($this->clients[$id]['plans'] as $i => $plan) {
            if ($plan['id'] === $body['client_plan_id']) {
                $index = $i;
            }
        }
        if ($index === null) {
            return self::json(404, ['message' => 'Record not found.']);
        }
        $plan = $this->clients[$id]['plans'][$index];
        $refusal = match (true) {
            $plan['is_in_queue'] => 'Queued plans cannot be extended.',
            $plan['traffic_amount'] === null => 'Unlimited plans cannot be extended.',
            $plan['used_traffic'] >= $plan['traffic_amount'] => 'The plan has no traffic left.',
            default => null,
        };
        if ($refusal !== null) {
            return self::json(403, ['message' => $refusal]);
        }
        $old = (int) $plan['expire_date'];
        $new = $old + $days * 86400;
        $plan['expire_date'] = $new;
        // An expired plan given days that reach past now, on a user with none active, runs again.
        if (!$plan['is_active'] && $new > Carbon::now()->getTimestamp() && $this->activeOf($id) === null) {
            $plan['is_active'] = true;
            $plan['expired_at'] = null;
        }
        $this->clients[$id]['plans'][$index] = $plan;

        return self::json(200, ['message' => 'plan has been extended', 'old_expire_date' => gmdate('Y-m-d', $old), 'new_expire_date' => gmdate('Y-m-d', $new)]);
    }

    /** @return array<string, mixed> The Balance schema */
    private function balance(): array
    {
        return [
            'wallet_balance' => $this->wallet,
            'currency' => 'IRT',
            'debt_amount' => 0,
            'current_invoice_amount' => $this->invoice,
            'unpaid_invoices_amount' => $this->blocked ? 60000 : 0,
            'credit_limit' => $this->creditLimit,
            'available_credit' => $this->available(),
            'is_blocked_by_unpaid_invoice' => $this->blocked,
        ];
    }

    /**
     * The plan's price charged to the invoice — or the 403 a sale gets past the credit or with the account blocked.
     *
     * @param array<string, mixed> $plan
     */
    private function charge(array $plan): ?Response
    {
        if ($this->blocked) {
            return self::json(403, ['message' => 'Sales are blocked until your unpaid invoice is paid.']);
        }
        $available = $this->available();
        if ($available !== null && (float) $plan['price'] > $available) {
            return self::json(403, ['message' => 'Your credit is not enough for this plan.']);
        }
        $this->invoice += (float) $plan['price'];

        return null;
    }

    /** Plan `$planId` given to user `$id`: queued behind its active plan, else active at once. */
    private function give(string $id, string $planId, string $via): void
    {
        $seller = $this->plans[$planId];
        $now = Carbon::now()->getTimestamp();
        $queued = $this->activeOf($id) !== null;
        $this->clients[$id]['plans'][] = [
            'id' => self::newUuid(),
            'plan_id' => $planId,
            'title' => $seller['title'],
            'is_active' => !$queued,
            'is_in_queue' => $queued,
            'created_at' => $now,
            'activated_at' => $queued ? null : $now,
            'queued_at' => $queued ? $now : null,
            'expire_date' => $queued ? null : $now + $seller['full_period_days'] * 86400,
            'expired_at' => null,
            'used_traffic' => 0,
            'traffic_amount' => $seller['traffic_amount'],
            'days' => $seller['full_period_days'],
            'devices' => $seller['count_of_devices'],
        ];
        $this->purchases[] = ['client' => $id, 'plan' => $planId, 'via' => $via];
    }

    /** Every plan whose end or traffic ran out ended, and the next queued one started where it ended. */
    private function settle(): void
    {
        $now = Carbon::now()->getTimestamp();
        foreach (array_keys($this->clients) as $id) {
            $plans = &$this->clients[$id]['plans'];
            while (true) {
                $active = $this->activeOf($id);
                if ($active === null) {
                    break;
                }
                $plan = $plans[$active];
                $outOfTraffic = $plan['traffic_amount'] !== null && $plan['used_traffic'] >= $plan['traffic_amount'];
                if ($plan['expire_date'] > $now && !$outOfTraffic) {
                    break;
                }
                $ended = $outOfTraffic ? min($now, (int) $plan['expire_date']) : (int) $plan['expire_date'];
                $plans[$active] = ['is_active' => false, 'expired_at' => $ended] + $plan;
                foreach ($plans as $i => $next) {
                    if ($next['is_in_queue']) {
                        $plans[$i] = ['is_active' => true, 'is_in_queue' => false, 'activated_at' => $ended, 'expire_date' => $ended + $next['days'] * 86400] + $next;

                        break;
                    }
                }
            }
            unset($plans);
        }
    }

    /** The index of user `$id`'s active plan; null for none. */
    private function activeOf(string $id): ?int
    {
        foreach ($this->clients[$id]['plans'] as $i => $plan) {
            if ($plan['is_active']) {
                return $i;
            }
        }

        return null;
    }

    /**
     * A user as the API shows it (the Client schema) — its plan history with Show User alone.
     *
     * @param array<string, mixed> $client
     * @return array<string, mixed>
     */
    private function client(array $client, bool $withPlans = false): array
    {
        $active = $this->activeOf($client['id']);
        $plans = $client['plans'];
        $begun = array_filter($plans, static fn(array $plan): bool => !$plan['is_in_queue']);
        $shown = $active !== null ? $plans[$active] : ($begun === [] ? null : end($begun));

        return [
            'id' => $client['id'],
            'username' => $client['username'],
            'password' => $client['password'],
            'name' => $client['name'],
            'email' => $client['email'],
            'phone' => $client['phone'],
            'telegram_id' => $client['telegram_id'],
            'chat_id' => $client['chat_id'],
            'is_active' => $client['is_active'],
            'is_activated' => $plans !== [],
            'is_expired' => $plans !== [] && $active === null,
            'is_child_protection_enabled' => $client['is_child_protection_enabled'],
            'count_of_devices' => $shown['devices'] ?? 0,
            'created_at' => self::moment($client['created_at']),
            'expire_date' => self::moment($shown['expire_date'] ?? null),
            'subscription_link' => $client['subscription_link'],
            'active_plan' => $active !== null ? self::clientPlan($plans[$active]) : null,
            'notes' => $client['notes'],
        ] + ($withPlans ? ['plans' => array_map(self::clientPlan(...), $plans)] : []);
    }

    /**
     * @param array<string, mixed> $plan
     * @return array<string, mixed> The ClientPlan schema
     */
    private static function clientPlan(array $plan): array
    {
        return [
            'id' => $plan['id'],
            'plan_id' => $plan['plan_id'],
            'title' => $plan['title'],
            'is_active' => $plan['is_active'],
            'is_in_queue' => $plan['is_in_queue'],
            'created_at' => self::moment($plan['created_at']),
            'activated_at' => self::moment($plan['activated_at']),
            'queued_at' => self::moment($plan['queued_at']),
            'expire_date' => self::moment($plan['expire_date']),
            'expired_at' => self::moment($plan['expired_at']),
            'used_traffic' => $plan['used_traffic'],
            'traffic_amount' => $plan['traffic_amount'],
        ];
    }

    /**
     * A seller plan (the SellerPlan schema), sold from the panel and this API.
     *
     * @return array<string, mixed>
     */
    private static function plan(string $id, string $title, int $price, int $sellPrice, int $period, string $unit, int $days, int $devices, ?int $gb): array
    {
        return [
            'id' => $id,
            'title' => $title,
            'price' => $price,
            'sell_price' => $sellPrice,
            'period' => $period,
            'period_unit' => $unit,
            'full_period_days' => $days,
            'count_of_devices' => $devices,
            'traffic_amount' => $gb,
            'is_unlimited' => $gb === null,
            'type' => 'Premium',
            'is_displayed_in_panel' => true,
            'is_archived' => false,
        ];
    }

    /**
     * A plan as Get Enabled Plans lists it: its traffic in GB, or "Unlimited".
     *
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    private static function enabledPlan(array $plan): array
    {
        return [
            'id' => $plan['id'],
            'sell_price' => $plan['sell_price'],
            'title' => $plan['title'],
            'full_period_text' => "{$plan['period']} {$plan['period_unit']}",
            'full_period_days' => $plan['full_period_days'],
            'period' => $plan['period'],
            'period_unit' => $plan['period_unit'],
            'count_of_devices' => $plan['count_of_devices'],
            'traffic_amount' => $plan['traffic_amount'] ?? 'Unlimited',
            'type' => $plan['type'],
        ];
    }

    /** @param array<string, mixed> $plan */
    private static function enabled(array $plan): bool
    {
        return $plan['is_displayed_in_panel'] && !$plan['is_archived'];
    }

    /**
     * The id of a user the body names — or the 422 an id missing or not the seller's gets.
     *
     * @param array<mixed> $body
     */
    private function known(array $body): string|Response
    {
        $id = $body['id'] ?? null;
        if (!is_string($id) || $id === '') {
            return self::invalid(['id' => ['The id field is required.']]);
        }

        return isset($this->clients[$id]) ? $id : self::invalid(['id' => ['The selected id is invalid.']]);
    }

    /**
     * A multipart form's fields, by name; nothing for a body of another type.
     *
     * @return array<string, string>
     */
    private static function multipart(RequestInterface $request): array
    {
        if (preg_match('/^multipart\/form-data;\s*boundary="?([^";]+)"?/i', $request->getHeaderLine('Content-Type'), $type) !== 1) {
            return [];
        }
        $fields = [];
        foreach (explode('--' . $type[1], (string) $request->getBody()) as $part) {
            [$head, $value] = explode("\r\n\r\n", $part, 2) + ['', null];
            if ($value !== null && preg_match('/name="([^"]*)"/i', $head, $name) === 1) {
                $fields[$name[1]] = substr($value, 0, -2);
            }
        }

        return $fields;
    }

    /** @return array<mixed> A JSON body; nothing for one that is no JSON object */
    private static function body(RequestInterface $request): array
    {
        $body = json_decode((string) $request->getBody(), true);

        return is_array($body) ? $body : [];
    }

    /** @param array<string, list<string>> $errors */
    private static function invalid(array $errors): Response
    {
        $first = array_values($errors)[0][0];
        $more = count($errors) - 1;

        return self::json(422, ['message' => $first . ($more > 0 ? " (and {$more} more error" . ($more > 1 ? 's' : '') . ')' : ''), 'errors' => $errors]);
    }

    private static function whole(mixed $value): bool
    {
        return is_int($value) || (is_string($value) && preg_match('/^\d{1,9}$/', $value) === 1);
    }

    private static function uuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1;
    }

    private static function newUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** A moment as Laravel writes it: ISO 8601 in UTC, with microseconds; null for none. */
    private static function moment(mixed $unix): ?string
    {
        return is_int($unix) ? gmdate('Y-m-d\TH:i:s.000000\Z', $unix) : null;
    }

    private static function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
