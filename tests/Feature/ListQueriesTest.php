<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Agency\Models\AgencyRequest;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\DepositStatus;
use App\Modules\Payments\Models\Deposit;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Reviews\Enums\ReviewStatus;
use App\Modules\Rewards\Enums\GiftCodeKind;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Rewards\Models\LotteryDraw;
use App\Modules\Rewards\Models\LotteryWinner;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Services\TestAccounts;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Services\Tickets;
use App\Modules\Telegram\Broadcasts\Audience;
use App\Modules\Telegram\Broadcasts\BroadcastKind;
use App\Modules\Telegram\Broadcasts\BroadcastMode;
use App\Modules\Telegram\Broadcasts\BroadcastStatus;
use App\Modules\Telegram\Models\Broadcast;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Enums\PlatformKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Users\Models\CustomerGroup;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use Illuminate\Database\Events\QueryExecuted;
use Tests\HttpTestCase;
use Tests\Support\GiftRows;

/**
 * A screen that lists or counts asks the same few queries however many rows there are: each row's relations come with
 * its page (eager loading — a relation read row by row fails every test, see TestCase), a tally comes from one grouped
 * query, never one a row. Every such screen of the owner's panel (those of the API's description, but NOT_HELD) — and every read of a shop's website, its catalogue
 * and a signed-in customer's own — is read with a few rows of everything, then with many more, and must not ask more.
 */
final class ListQueriesTest extends HttpTestCase
{
    use GiftRows;

    /** What the panels' API answers with no list that grows with the shop's rows: settings, files, one row's own form. */
    private const NO_LIST = [
        '/auth/me', '/changes', '/system', '/system/update', '/servers/drivers', '/servers/{id}/test-account', '/servers/{id}/freeze', '/payments/{id}/receipt', '/payments/{id}/rikhtam', '/subscriptions/{id}/refund-quote',
        '/subscriptions/{id}/transfer', '/tickets/{id}/messages/{message}/attachment', '/deposits/settings', '/payment-methods/drivers', '/payment-methods/{id}/webhook', '/bot/settings', '/bot/qr-background',
        '/preferences', '/backups', '/backups/download', '/backups/kept/{name}', '/bot/report-group', '/keyboards', '/schedule', '/currencies', '/rates', '/agency/settings',
        '/bot/custom-emojis/{id}/image', '/bot/custom-emojis/{id}/animation', '/bot/texts', '/tutorials/media/{id}/file', '/website', '/mini-app', '/mini-app/logo',
        '/settings/config', '/settings/config/cron-url', '/settings/config/sms/credit', '/settings/owner-telegram',
    ];

    /** Lists whose rows are not made here (a move of a server, the meter's charges, an import…): how many they ask is not held to anything yet. */
    private const NOT_HELD = [
        '/servers/{id}/migrations', '/servers/{id}/migrations/{migration}', '/users/{id}/orders/gifts', '/subscriptions/{id}/usage-charges', '/agency/agents/{id}/hidden',
        '/bot/custom-emojis', '/bot/premium-texts', '/imports', '/imports/{id}', '/imports/{id}/problems',
    ];

    private int $made = 0;

    private ?User $referrer = null;

    private ?PaymentMethod $card = null;

    /** The first customer's first ticket, whose conversation grows with the rows. */
    private ?Ticket $conversation = null;

    public function testTheScreensAskNoMoreForMoreRows(): void
    {
        $this->telegram();
        $this->loginAsAdmin();
        $this->referralProgram();
        // The shop sells extras: what each of a customer's services may buy is judged with its page.
        $this->extrasOnSale();
        // Free test accounts on: each customer takes one, the screen of tests and its servers grow with the rows.
        $this->botSettings('test_accounts', ['test_enabled' => true, 'test_per_user' => 1, 'test_period_days' => 0, 'test_daily_limit' => 0, 'test_newcomers_only' => false, 'test_cleanup' => true, 'test_cleanup_hours' => 24, 'test_unused_days' => 7]);
        // Ended services removed: every service row — the panels' and the website's — says when it goes, by rules read once.
        $this->botSettings('expired_services', ['expired_cleanup' => true, 'expired_cleanup_hours' => 24]);
        // A renewal window by the traffic left — all of it, so every service may be renewed: each of the website's service
        // rows leaves out what its renewals ahead gave, read with the page.
        $this->botSettings('renewal', ['renew_window_percent' => 100]);
        $website = $this->website(['reviews_enabled' => true]);
        $this->rows(2);
        $referrer = $this->referrer ?? self::fail('No customer was made.');
        // The website's reads are the first customer's, signed in: their services, orders and wallet lines grow with the rows.
        $this->bearer($this->customerSession($referrer));
        $plan = Plan::active()->value('id');
        $service = Subscription::query()->where('user_id', $referrer->id)->value('id');
        $order = Order::query()->where('user_id', $referrer->id)->value('id');
        $ticket = ($this->conversation ?? self::fail('No ticket was made.'))->id;
        $server = Server::query()->oldest('id')->value('id');
        $payment = Payment::query()->oldest('id')->value('id');
        $request = AgencyRequest::query()->oldest('id')->value('id');
        $agent = User::query()->whereNotNull('agency_level_id')->oldest('id')->value('id');

        $screens = [
            '/api/admin/shops',
            "/api/admin/servers/{$server}",
            '/api/admin/broadcasts',
            '/api/admin/plans/categories',
            "/api/admin/users/{$referrer->id}/payment-methods",
            "/api/admin/orders/{$order}",
            "/api/admin/payments/{$payment}",
            "/api/admin/subscriptions/{$service}",
            '/api/admin/deposits',
            "/api/admin/payment-methods/{$this->card?->id}/users",
            '/api/admin/bot/channels',
            "/api/admin/agency/requests/{$request}",
            "/api/admin/agency/agents/{$agent}/traffic",
            '/api/admin/agency/levels',
            '/api/admin/tutorials',
            '/api/admin/purchase-gifts',
            '/api/admin/purchase-gifts/report',
            '/api/admin/purchase-gifts/given',
            '/api/admin/gift-codes/unused?batch=FREE',
            '/api/admin/users',
            "/api/admin/users/{$referrer->id}",
            "/api/admin/users/{$referrer->id}/wallet",
            '/api/admin/customer-groups',
            '/api/admin/orders',
            '/api/admin/payments',
            '/api/admin/subscriptions',
            '/api/admin/plans',
            '/api/admin/plans/options',
            '/api/admin/servers',
            "/api/admin/servers/{$server}/grants",
            '/api/admin/mass-grants',
            '/api/admin/payment-methods',
            '/api/admin/referrals',
            '/api/admin/referrals/referrers',
            '/api/admin/referrals/invitees',
            '/api/admin/referrals/commissions',
            '/api/admin/referrals/alerts',
            '/api/admin/agency',
            '/api/admin/agency/requests',
            '/api/admin/agency/agents',
            '/api/admin/dashboard',
            '/api/admin/queues',
            '/api/admin/tickets',
            "/api/admin/tickets/{$ticket}",
            '/api/admin/reviews',
            '/api/admin/gift-codes',
            '/api/admin/gift-codes/batches',
            '/api/admin/wheel/prizes',
            '/api/admin/wheel/spins',
            '/api/admin/tests',
            '/api/admin/tests/servers',
            '/api/admin/loyalty/tiers',
            '/api/admin/cashback/rules',
            '/api/admin/lottery/draws',
            '/api/admin/discount-codes',
            '/api/admin/sales',
            $this->storeApi($website, '/plans'),
            $this->storeApi($website, "/plans/{$plan}"),
            $this->storeApi($website, '/status'),
            $this->storeApi($website, '/subscriptions'),
            $this->storeApi($website, "/subscriptions/{$service}"),
            $this->storeApi($website, "/subscriptions/{$service}/renewal"),
            $this->storeApi($website, "/subscriptions/{$service}/extras"),
            $this->storeApi($website, '/payment-methods?for=purchase'),
            $this->storeApi($website, '/payment-methods?for=extra_traffic'),
            $this->storeApi($website, '/orders'),
            $this->storeApi($website, "/orders/{$order}"),
            $this->storeApi($website, '/wallet'),
            $this->storeApi($website, '/wallet/transactions'),
            $this->storeApi($website, '/referral'),
            $this->storeApi($website, '/notifications'),
            $this->storeApi($website, '/me'),
            $this->storeApi($website, '/tickets'),
            $this->storeApi($website, "/tickets/{$ticket}"),
            $this->storeApi($website, '/reviews'),
        ];
        self::assertSame([], self::unread($screens), 'a list of the panels\' API not read here (or NO_LIST, when it is none)');
        $few = [];
        foreach ($screens as $path) {
            $few[$path] = $this->queriesOf($path);
        }

        $this->rows(6);

        foreach ($few as $path => $queries) {
            $more = $this->queriesOf($path);
            self::assertLessThanOrEqual(count($queries), count($more), "{$path} asks more for more rows:\n" . implode("\n", $more));
        }
    }

    /** Offers of a free service each of a plan of its own: whether a server delivers it is asked for all of them at once. */
    public function testTheGiftsWithAPurchaseAskNoMoreForMoreFreePlans(): void
    {
        $this->loginAsAdmin();
        $offers = function (int $count): void {
            foreach (range(1, $count) as $ignored) {
                $plan = $this->plan(['name' => 'پلن ' . ++$this->made], $this->sellingServer("سرور {$this->made}"));
                $this->giftOfferRow("هدیه {$this->made}", [['kind' => GiftKind::Service, 'plan_id' => $plan->id]]);
            }
        };
        $offers(2);
        $few = count($this->queriesOf('/api/admin/purchase-gifts'));
        $offers(6);

        self::assertLessThanOrEqual($few, count($this->queriesOf('/api/admin/purchase-gifts')));
    }

    /** Broadcasts each to a server or a group of its own: the names are read for the page at once. */
    public function testTheBroadcastsAskNoMoreForMoreServersAndGroups(): void
    {
        $this->loginAsAdmin();
        $sender = $this->customer(['telegram_id' => 6001]);
        $to = function (int $count) use ($sender): void {
            foreach (range(1, $count) as $ignored) {
                $n = ++$this->made;
                foreach ([Audience::SERVER => $this->fakeServer("سرور {$n}")->id, Audience::GROUP => $this->customerGroup("گروه {$n}")->id] as $key => $id) {
                    Broadcast::query()->create(['kind' => BroadcastKind::Message, 'user_id' => $sender->id, 'message_id' => $n, 'mode' => BroadcastMode::Copy, 'content' => 'text', 'excerpt' => 'پیام', 'audience' => $key, 'audience_id' => $id, 'status' => BroadcastStatus::Done, 'total' => 1]);
                }
            }
        };
        $to(1);
        $few = count($this->queriesOf('/api/admin/broadcasts'));
        $to(5);

        self::assertLessThanOrEqual($few, count($this->queriesOf('/api/admin/broadcasts')));
        $labels = array_column(array_column($this->decode($this->get('/api/admin/broadcasts'))['broadcasts'], 'audience'), 'label');
        self::assertSame(['گروه «گروه 6»', 'مشتری‌های سرور «سرور 6»'], array_slice($labels, 0, 2));
    }

    /**
     * An agent's shop whose pool is empty, every service of the customer renewed ahead of its period in use — every other
     * one onto another plan of its inbound: whether each may be renewed — on its own plan, or onto another of the same
     * inbounds — counts the traffic the renewal it would replace gives back to the pool (CustomerRenewal::plansFor(),
     * planChanges()), worked out with the page, the plan a renewal onto another would leave read with it: the website's
     * list of them asks no more for more services.
     */
    public function testAnAgentShopsServicesRenewedAheadOnAnEmptyPoolAskNoMoreForMoreRows(): void
    {
        $this->telegram();
        $this->botSettings('renewal', ['renew_window_percent' => 100]);
        $bot = $this->agentBot(traffic: 1000);
        $server = $this->sellingServer('Berlin');
        CurrentBot::run($bot, function () use ($bot, $server): void {
            $website = $this->website();
            $customer = $this->customer(['telegram_id' => 6001, 'username' => 'reza']);
            $inbound = $server->inbounds()->oldest('id')->firstOrFail()->id;
            $plans = [];
            foreach (['یک' => 30, 'دو' => 15, 'سه' => 50] as $name => $gb) {
                $plans[] = $plan = $this->plan(['name' => $name, 'traffic_gb' => $gb]);
                $this->planEntry($plan, $server, [$inbound]);
            }
            $renewed = function (int $count) use ($customer, $server, $plans): void {
                foreach (range(1, $count) as $ignored) {
                    $service = $this->mirrored($this->subscription($customer, $plans[0], $server, 'reza_' . ++$this->made));
                    $onto = $plans[$this->made % 2];
                    $this->service(WalletService::class)->credit($customer, $onto->price, 'test');
                    $order = $this->service(OrderService::class)->openRenewal($customer, $service, $onto, RenewalMethod::Extend, replacesSeen: CustomerRenewal::ahead($service)->modelKeys());
                    $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
                    self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
                }
            };
            $renewed(2);
            $this->traffic($bot, 0);
            $this->bearer($this->customerSession($customer));
            $path = $this->storeApi($website, '/subscriptions');
            $few = $this->queriesOf($path);

            $this->traffic($bot, 1000);
            $renewed(6);
            $this->traffic($bot, 0);

            $more = $this->queriesOf($path);
            self::assertLessThanOrEqual(count($few), count($more), "{$path} asks more for more rows:\n" . implode("\n", $more));
            $listed = $this->decode($this->get($path));
            self::assertCount(8, $listed['subscriptions'] ?? []);
            $answers = array_count_values(array_map(static fn(array $service): string => json_encode([$service['renewable'], $service['plan_change']], JSON_THROW_ON_ERROR), $listed['subscriptions']));
            ksort($answers);
            self::assertSame(['[true,false]' => 4, '[true,true]' => 4], $answers, 'each renewable by what its renewal ahead gives back — 30 GB onto the 15 GB plan too; 15 GB onto no bigger plan');
        });
    }

    /**
     * `$count` more of everything: a customer — brought by the first one — in a group of their own, who bought a plan on a
     * server of its own by card (the order, the payment, the service, the commission), took a free test there, asked to
     * become an agent, opened a ticket about their service and wrote a review (approved); an agent; a guest's review
     * waiting on support; and the first customer's own purchase of that plan — the notice of it —, a line of their
     * wallet, a ticket of theirs and support's answer in their first.
     */
    private function rows(int $count): void
    {
        $this->card ??= $this->cardMethod();
        foreach (range(1, $count) as $ignored) {
            $n = ++$this->made;
            $customer = $this->customer(['telegram_id' => 50_000 + $n, 'username' => "customer{$n}", 'referred_by' => $this->referrer?->id]);
            $this->referrer ??= $customer;
            $this->customerGroup("گروه {$n}", [$customer]);
            $server = $this->sellingServer("سرور {$n}", ['test_enabled' => true]);
            $plan = $this->plan(['name' => "پلن {$n}"], $server);
            $this->paidByCard($this->purchaseOrder($customer, $plan, $server), $this->card);
            $this->service(TestAccounts::class)->issue($customer, $server->id);
            $this->wallet($customer, (string) (10_000 * $n));
            $this->agencyRequest($customer);
            // An alert on them as a referrer: the referrers list marks them, the alerts list names them.
            $this->referralAlert($customer);
            $this->agent(overrides: ['telegram_id' => 90_000 + $n, 'username' => "agent{$n}"]);
            $this->service(CustomerNotifier::class)->paymentSettled($this->paidByCard($this->purchaseOrder($this->referrer, $plan, $server), $this->card));
            $this->wallet($this->referrer, (string) (20_000 * $n));
            $this->ticket($customer, "تیکت {$n}", overrides: ['subscription_id' => Subscription::query()->where('user_id', $customer->id)->value('id')]);
            $this->review($customer, "مشتری {$n}", overrides: ['status' => ReviewStatus::Approved, 'reviewer' => 'root', 'decided_at' => now()]);
            $this->review(null, "مهمان {$n}");
            // A gift code of a batch of its own their plan's service came of, a wheel slice of the plan, their spin of it.
            $bought = Order::query()->where('user_id', $customer->id)->latest('id')->firstOrFail();
            $this->giftCode("LIST{$n}CODEAB", ['batch' => "سری {$n}", 'kind' => GiftCodeKind::Plan, 'amount' => null, 'plan_id' => $plan->id, 'redeemed_by' => $customer->id, 'redeemed_at' => now(), 'order_id' => $bought->id]);
            $this->wheelPrize("جایزه {$n}", ['kind' => RewardKind::Plan, 'amount' => null, 'plan_id' => $plan->id]);
            $this->wheelSpin($customer, ['kind' => RewardKind::Plan, 'label' => "جایزه {$n}", 'amount' => null, 'order_id' => $bought->id, 'subscription_id' => $bought->subscription_id]);
            // A loyalty tier, a cashback rule for their group and the card, and a night's draw of a plan they won.
            $this->loyaltyTier("سطح {$n}", (string) (1_000 * $n));
            $this->cashbackRule(5, ['customer_group_id' => CustomerGroup::query()->latest('id')->value('id'), 'payment_method_id' => $this->card->id]);
            $draw = LotteryDraw::query()->create(['day' => sprintf('2026-01-%02d', $n), 'entries' => $n, 'prize_kind' => RewardKind::Plan, 'prize_plan_id' => $plan->id]);
            LotteryWinner::query()->create(['lottery_draw_id' => $draw->id, 'user_id' => $customer->id, 'outcome' => 'سرویس', 'order_id' => $bought->id, 'subscription_id' => $bought->subscription_id]);
            // A discount code for their plan and server, a purchase of the plan made with it, and a sale on the plan.
            $code = $this->discountCode("LIST{$n}", 10, ['plan_ids' => [$plan->id], 'server_ids' => [$server->id], 'max_uses' => 10]);
            $this->purchaseOrder($customer, $plan, $server, ['discount_code_id' => $code->id, 'discount_amount' => '12000.00', 'discounts' => [['source' => 'code', 'label' => "کد LIST{$n}", 'amount' => '12000.00', 'percent' => 10, 'id' => $code->id, 'code' => "LIST{$n}"]]]);
            $this->sale("حراج {$n}", 5, ['plan_ids' => [$plan->id]]);
            // A category of the plan's own, a channel to join, an agents' level, a device with its guide, a gift of the
            // plan's that came with the purchase, a deposit that paid it, and a broadcast from the first customer's chat to
            // the first server's customers (its name is looked up once a page, each other one named once more:
            // BroadcastDirectory).
            $plan->forceFill(['category_id' => $this->category(['name' => "دسته {$n}"])->id])->save();
            $this->channel(-1_001_000 - $n, "کانال {$n}");
            $this->agencyLevel(['name' => "نمایندگی {$n}"]);
            $platform = TutorialPlatform::query()->create(['name' => "دستگاه {$n}", 'kind' => PlatformKind::Other, 'is_active' => true, 'sort' => 50 + $n]);
            $guide = TutorialGuide::query()->create(['platform_id' => $platform->id, 'title' => "راهنما {$n}", 'links' => [], 'is_active' => true, 'sort' => 1]);
            TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Link, 'url' => 'https://example.com/video', 'label' => 'ویدیو', 'sort' => 1]);
            $offer = $this->giftOfferRow("هدیه {$n}", [['kind' => GiftKind::Wallet, 'amount' => '5000']], ['plan_ids' => [$plan->id], 'on_purchase' => false, 'on_renewal' => true]);
            $this->orderGiftRow($bought, $offer->items[0]);
            $this->giftCode("FREE{$n}CODEAB", ['batch' => 'FREE']);
            Deposit::query()->create(['source' => 'forapp', 'external_id' => "sms-{$n}", 'status' => DepositStatus::Matched,'amount_rial' => 1_200_000, 'payment_id' => $bought->payments()->value('id'), 'received_at' => now()]);
            Broadcast::query()->create(['kind' => BroadcastKind::Message, 'user_id' => $this->referrer->id, 'message_id' => $n, 'mode' => BroadcastMode::Copy, 'content' => 'text', 'excerpt' => "پیام {$n}", 'audience' => Audience::SERVER, 'audience_id' => Server::query()->min('id'), 'status' => BroadcastStatus::Done, 'total' => $n]);
            $this->conversation ??= $this->ticket($this->referrer, 'سوال اول');
            $this->ticket($this->referrer, "سوال {$n}");
            $this->service(Tickets::class)->answer($this->conversation->refresh(), $this->panelActor(), ['body' => "پاسخ {$n}"], null);
        }
    }

    /**
     * The reads of the panels' API (its description's) that are not among the addresses, NO_LIST or NOT_HELD.
     *
     * @param list<string> $screens
     * @return list<string>
     */
    private static function unread(array $screens): array
    {
        $unread = [];
        foreach (self::apiDescription()->paths as $path => $item) {
            if ($item->get === null || preg_match('~\A/api/(?:\{panel\}|admin)(/.*)\z~', (string) $path, $match) !== 1 || in_array($match[1], [...self::NO_LIST, ...self::NOT_HELD], true)) {
                continue;
            }
            $address = '~\A/api/admin' . preg_replace('/\\\\\{[a-z]+\\\\\}/', '[^/]+', preg_quote($match[1], '~')) . '(\?.*)?\z~';
            if (preg_grep($address, $screens) === []) {
                $unread[] = $match[1];
            }
        }

        return $unread;
    }

    /** @return list<string> The statements GET `$path` ran */
    private function queriesOf(string $path): array
    {
        // The change feed counts what the setup wrote before the next statement: that one is not the screen's.
        $this->db()->select('select 1');
        $queries = [];
        $response = $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        }, fn() => $this->get($path));
        self::assertSame(200, $response->getStatusCode(), $path);

        return $queries;
    }
}
