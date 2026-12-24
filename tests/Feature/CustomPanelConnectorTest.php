<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Session\Session;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Providers\Drivers\Custom\CustomApiException;
use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Drivers\Custom\CustomPass;
use App\Modules\Providers\Drivers\Custom\CustomProvider;
use App\Modules\Providers\Drivers\Custom\Exchange;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Drivers\Custom\Trial\CustomTrial;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Credentials;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\DTO\PackageTerms;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\HttpTestCase;
use Tests\Support\FakeCustomPanel;
use Tests\Support\FakePackagePanel;
use Tests\Unit\Providers\Custom\RecipeTest;

/**
 * «پنل سفارشی» through the servers API and a sale, against a fake panel the fixture's recipe describes: added with its
 * recipe — kept and shown back as the object, its secrets never —, not sold until a full test run passed and its pass
 * was saved with it, unsellable again once its delivery changes without a new one, a pass of anything else refused, a
 * save that leaves the recipe out (the bot's) keeping it and its pass; then sold, its client made on the panel and its
 * link kept on the service. And a package panel — the fixture's package-panel recipe against a fake of a reseller's
 * API, built from its description —: its catalogue and balance read, a user made on a package with its username and password,
 * renewed by buying again (queued), given days, switched, its details changed, listed page by page, read once ended,
 * deleted; a billing refusal said as no credit, and a purchase whose answer was lost never bought twice.
 */
final class CustomPanelConnectorTest extends HttpTestCase
{
    private const GIB = 1024 ** 3;

    private FakeCustomPanel $panel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
        $this->panel = $this->outgoingFake(FakeCustomPanel::class);
    }

    public function testAServerSellsOnceAFullTestRunPassedForWhatItSaves(): void
    {
        $created = $this->decode($this->postJson('/api/admin/servers', self::form()));
        $id = $created['server']['id'];
        self::assertTrue($created['probe']['ok'], 'its connection test: the get of a name no user has, "not found"');
        self::assertTrue($created['server']['serves_subscriptions']);
        self::assertSame(CustomDriver::UNTRIED, $created['server']['unsellable_reason']);
        self::assertSame(Recipe::parse(RecipeTest::marzban())->toArray(), $created['server']['form']['recipe'], 'kept as the check writes it, shown back');
        self::assertSame(['set' => true, 'hint' => '••••••••'], $created['server']['form']['password']);
        self::assertSame(['inbounds' => false, 'link_rotation' => true, 'configs' => true], $created['server']['capabilities']);

        $run = $this->decode($this->postJson('/api/admin/servers/custom/trial', ['id' => $id] + self::form(['password' => ''])));
        self::assertTrue($run['ok']);
        self::assertIsString($run['pass']);
        self::assertSame([], $this->panel->users);

        $saved = $this->decode($this->putJson("/api/admin/servers/{$id}", self::form(['password' => '', 'recipe_pass' => $run['pass']])));
        self::assertNull($saved['server']['unsellable_reason'], 'it sells');
        $server = Server::query()->findOrFail($id);
        self::assertSame(CustomPass::fingerprint(Recipe::parse(RecipeTest::marzban()), 'https://panel.example', Delivery::Subscription), $server->meta[CustomPass::META] ?? null);

        // A save that leaves the recipe out — the bot's — keeps it, and its pass.
        $renamed = $this->decode($this->putJson("/api/admin/servers/{$id}", array_diff_key(self::form(['name' => 'Custom 2', 'password' => '']), ['recipe' => true])));
        self::assertNull($renamed['server']['unsellable_reason']);
        self::assertSame('Custom 2', $renamed['server']['name']);

        // Another delivery without a new pass: unsellable until a new run.
        $configs = $this->decode($this->putJson("/api/admin/servers/{$id}", self::form(['password' => '', 'delivery' => 'both'])));
        self::assertSame(CustomDriver::UNTRIED, $configs['server']['unsellable_reason']);

        // A pass of another delivery is refused.
        $response = $this->putJson("/api/admin/servers/{$id}", self::form(['password' => '', 'delivery' => 'configs', 'recipe_pass' => $run['pass']]));
        self::assertSame(422, $response->getStatusCode());
        self::assertSame([CustomDriver::PASS_REFUSED], $this->decode($response)['errors']['recipe_pass']);
    }

    public function testWhetherItServesLinksFollowsTheRecipeAsItIsSavedWithoutACheck(): void
    {
        $id = $this->decode($this->postJson('/api/admin/servers', self::form()))['server']['id'];
        $noLink = RecipeTest::marzban();
        unset($noLink['user']['link']);

        $saved = $this->decode($this->putJson("/api/admin/servers/{$id}", self::form(['password' => '', 'recipe' => $noLink])));
        self::assertFalse($saved['server']['serves_subscriptions'], 'a recipe that reads no link serves none — no check needed to see it');
        self::assertFalse(Server::query()->findOrFail($id)->servesSubscriptions());

        $saved = $this->decode($this->putJson("/api/admin/servers/{$id}", self::form(['password' => ''])));
        self::assertTrue($saved['server']['serves_subscriptions'], 'and one that reads it again serves them');
    }

    public function testARecipeIsCheckedAsItIsSavedAndATryReadsOneRequestOfADraft(): void
    {
        $broken = RecipeTest::marzban();
        $broken['requests']['get']['path'] = 'https://evil.example/x';
        $response = $this->postJson('/api/admin/servers', self::form(['recipe' => $broken]));
        self::assertSame(422, $response->getStatusCode());
        self::assertStringStartsWith('درخواست خواندن کاربر › مسیر:', $this->decode($response)['errors']['recipe'][0]);
        self::assertSame([], $this->panel->calls, 'nothing sent');

        $this->panel->users['sara'] = ['id' => 9, 'username' => 'sara', 'status' => 'active', 'used_traffic' => 5, 'data_limit' => 0, 'expire' => 0, 'subscription_url' => '/sub/x', 'links' => []];
        $tried = $this->decode($this->postJson('/api/admin/servers/custom/try', ['request' => 'get', 'user' => 'sara'] + self::form()));
        self::assertTrue($tried['step']['ok']);
        self::assertSame('sara', $tried['step']['read']['name']);
        self::assertSame('https://panel.example/sub/x', $tried['step']['read']['link']);
    }

    public function testEveryWayInAndEveryOptionalPartIsKeptAsTheSchemaSays(): void
    {
        $token = RecipeTest::marzban();
        $token['auth'] = ['mode' => 'token', 'token' => ['in' => 'query', 'name' => 'api_key', 'value' => '{{token}}']];
        $token['values'] = ['unlimited_traffic' => 'null', 'never_expires' => 'omit', 'on' => '1', 'off' => '0'];
        unset($token['user']['used']);
        $token['user'] += ['id' => 'id', 'upload' => ['path' => 'up', 'unit' => 'mb'], 'download' => ['path' => 'down', 'unit' => 'mb'], 'ip_limit' => ['path' => 'ip_limit']];
        $token['user']['root'] = 'data';
        $token['user']['expire'] = ['path' => 'expiry', 'unit' => 'days_left'];
        $token['user']['link'] = ['path' => 'sub', 'prefix' => 'https://sub.example/s/'];
        unset($token['user']['configs'], $token['user']['on_hold'], $token['requests']['create_on_hold'], $token['requests']['update_on_hold']);
        $token['requests']['configs'] = ['method' => 'GET', 'path' => '/api/user/{{id}}/configs', 'query' => [['raw', '1']], 'headers' => [['X-Shop', 'amo']], 'body' => ['type' => 'none', 'json' => '', 'form' => []]];
        $token['configs_answer'] = ['path' => '', 'format' => 'text'];
        $token['requests']['test'] = ['method' => 'GET', 'path' => '/api/system', 'query' => [], 'headers' => [], 'body' => ['type' => 'none', 'json' => '', 'form' => []], 'ok' => ['path' => 'version', 'equals' => null]];
        $token['errors']['not_found'] = ['status' => [400, 404], 'path' => 'detail', 'contains' => 'not found'];

        $none = RecipeTest::marzban();
        $none['auth'] = ['mode' => 'none'];

        $cookie = RecipeTest::marzban();
        $cookie['auth']['login'] = ['request' => $cookie['auth']['login']['request'], 'token_path' => '', 'minutes' => 30];

        foreach (['token' => [$token, ['api_token' => 'tok-123456']], 'none' => [$none, []], 'cookie' => [$cookie, []]] as $case => [$raw, $with]) {
            $recipe = Recipe::parse($raw)->toArray();
            self::assertSame($recipe, Recipe::parse($recipe)->toArray(), "{$case}: kept as it reads back");

            // Validated against resources/api/openapi.yaml both ways (HttpTestCase): the form sent, the row shown.
            $created = $this->decode($this->postJson('/api/admin/servers', self::form(['name' => "CP {$case}", 'recipe' => $raw] + $with)));
            self::assertSame($recipe, $created['server']['form']['recipe'], $case);
            $shown = $this->decode($this->get("/api/admin/servers/{$created['server']['id']}"));
            self::assertSame($recipe, $shown['server']['form']['recipe'], $case);
        }
    }

    public function testASaleMakesTheClientOnThePanelAndKeepsItsLink(): void
    {
        $server = $this->termsServer(RecipeTest::marzban());
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);

        $order = $this->buy($customer, $plan, $server);

        $subscription = Subscription::query()->findOrFail($order->refresh()->subscription_id);
        $client = $this->panel->users[$subscription->remote_name] ?? self::fail('no client on the panel');
        self::assertSame(30 * 1024 ** 3, $client['data_limit']);
        self::assertSame(['on_hold', 720 * 3600], [$client['status'], $client['on_hold_expire_duration']], 'its month from the first connection: the recipe\'s on-hold create');
        self::assertSame('https://panel.example' . $client['subscription_url'], $subscription->subscription_url);
    }

    /**
     * A panel that takes gigabytes and whole days reads 0 as "no limit": the smallest plan sold, and what a refund leaves
     * of a service that had nothing else, go out as something — and a plan without a limit as 0.
     */
    public function testAPanelThatTakesGigabytesAndDaysIsNeverSentNoLimitForASmallOne(): void
    {
        $raw = RecipeTest::marzban();
        unset($raw['requests']['create_on_hold'], $raw['requests']['update_on_hold'], $raw['user']['on_hold']);
        foreach (['create', 'update'] as $write) {
            $raw['requests'][$write]['body']['json'] = str_replace(['{{traffic_bytes}}', '{{expire_unix}}'], ['{{traffic_gb}}', '{{expire_days}}'], $raw['requests'][$write]['body']['json']);
        }
        $raw['user']['limit']['unit'] = 'gb';
        $raw['user']['expire']['unit'] = 'days_left';
        $server = $this->termsServer($raw);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $sent = function (Plan $plan) use ($customer, $server): array {
            $service = $this->buy($customer, $plan, $server)->subscription ?? self::fail('nothing delivered');

            return [$this->panel->users[$service->remote_name]['data_limit'], $this->panel->users[$service->remote_name]['expire']];
        };

        self::assertEquals([0.01, 1], $sent($this->plan(['traffic_gb' => 0.01, 'duration_hours' => 1], $server)), 'a hundredth of a GB for an hour');
        self::assertEquals([30, 2], $sent($this->plan(['traffic_gb' => 30, 'duration_hours' => 25], $server)), 'an hour past a day: two');
        self::assertEquals([0, 0], $sent($this->plan(['traffic_gb' => 0, 'duration_hours' => 0], $server)), 'no limit and no end');

        // All a service has is the 5 GB bought for it: refunded, next to nothing is left — no unlimited service.
        $this->extrasOnSale();
        $service = $this->buy($customer, $this->plan(['traffic_gb' => 1, 'duration_hours' => 720], $server), $server)->subscription ?? self::fail('nothing delivered');
        $extra = $this->paidExtra($service, ExtraKind::Traffic, 5, '10000');
        $this->panel->users[$service->remote_name]['data_limit'] = 5;
        $service->forceFill(['traffic_limit_bytes' => 5 * self::GIB])->save();

        self::assertSame(PaymentStatus::Refunded, $this->service(PaymentActions::class)->refund($extra->payments()->firstOrFail(), $this->panelActor(), null)->status);
        self::assertSame(0.000001, $this->panel->users[$service->remote_name]['data_limit'], 'the least the recipe\'s unit can say, never 0');
        self::assertSame(1074, $service->refresh()->traffic_limit_bytes, 'the shop keeps what the panel says');
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function notFound(): array
    {
        return [
            'statuses and words' => [['status' => [404], 'path' => 'detail', 'contains' => 'user not found']],
            // A status alone takes any answer of it — but a web page is no answer of the panel's.
            'a status alone' => [['status' => [404]]],
        ];
    }

    /** @param array<string, mixed> $notFound */
    #[DataProvider('notFound')]
    public function testAWebPageWhereThePanelShouldAnswerNeverMarksAServiceGone(array $notFound): void
    {
        $raw = RecipeTest::marzban();
        $raw['errors']['not_found'] = $notFound;
        $server = $this->termsServer($raw);
        $order = $this->buy($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server), $server);
        $subscription = Subscription::query()->findOrFail($order->refresh()->subscription_id);
        // Not in the list, so the sync asks for it on its own — and a web server in front answers with its own 404 page.
        unset($this->panel->users[$subscription->remote_name]);
        $this->panel->pages = 'GET /api/user/';

        try {
            $this->service(ProvisioningService::class)->syncServer($server);
            self::fail('a page is no answer of the panel\'s');
        } catch (ProviderException $e) {
            self::assertTrue($e->unavailable(), 'the panel out of reach: the server\'s turn stops');
        }
        self::assertSame(SubscriptionStatus::Active, $subscription->refresh()->status, 'never read as "no such user"');

        // The panel's own word that it has no such user: gone.
        $this->panel->pages = null;
        $this->service(ProvisioningService::class)->syncServer($server->refresh());
        self::assertSame(SubscriptionStatus::Deleted, $subscription->refresh()->status);
    }

    public function testATrialAndATryLetGoOfTheSessionBeforeTheyWaitOnThePanel(): void
    {
        $released = [];
        $this->panel->watch = function () use (&$released): void {
            $released[] = (new \ReflectionProperty(Session::class, 'released'))->getValue($this->service(Session::class));
        };

        self::assertTrue($this->decode($this->postJson('/api/admin/servers/custom/trial', self::form()))['ok']);
        $this->panel->users['sara'] = ['id' => 9, 'username' => 'sara', 'status' => 'active', 'used_traffic' => 5, 'data_limit' => 0, 'expire' => 0, 'subscription_url' => '/sub/x', 'links' => []];
        self::assertTrue($this->decode($this->postJson('/api/admin/servers/custom/try', ['request' => 'get', 'user' => 'sara'] + self::form()))['step']['ok']);

        self::assertGreaterThan(10, count($released));
        self::assertSame([true], array_values(array_unique($released, SORT_REGULAR)), 'the owner\'s other requests never wait behind one');
    }

    public function testAPackagePanelsFullTestRunNeedsItsPackageAndItsPassLetsTheServerBeSaved(): void
    {
        $packagePanel = $this->outgoingFake(FakePackagePanel::class);
        $form = self::packagePanelForm();

        $refused = $this->postJson('/api/admin/servers/custom/trial', $form);
        self::assertSame(422, $refused->getStatusCode());
        self::assertSame([CustomTrial::COST], $this->decode($refused)['errors']['package']);
        $refused = $this->postJson('/api/admin/servers/custom/trial', $form + ['package' => FakePackagePanel::PLAN_15, 'confirm_cost' => false]);
        self::assertSame([CustomTrial::COST], $this->decode($refused)['errors']['confirm_cost']);
        self::assertSame([], $packagePanel->calls, 'nothing bought, nothing sent');

        $run = $this->decode($this->postJson('/api/admin/servers/custom/trial', $form + ['package' => FakePackagePanel::PLAN_45, 'confirm_cost' => true]));
        self::assertTrue($run['ok']);
        self::assertSame([1, 1], [$packagePanel->purchases('store'), $packagePanel->purchases('add-plan')]);
        self::assertSame([], $packagePanel->clients);
        $packages = array_column($run['steps'], null, 'step')['packages']['read'];
        self::assertSame(['key' => FakePackagePanel::PLAN_45, 'title' => '(1x) 45GB-1M + 3D', 'total_bytes' => 45 * self::GIB, 'days' => 33, 'ip_limit' => 1, 'price' => '120000'], $packages['packages'][1]);

        $created = $this->decode($this->postJson('/api/admin/servers', $form + ['recipe_pass' => $run['pass']]));
        $fingerprint = CustomPass::fingerprint(Recipe::parse(RecipeTest::packagePanel()), 'https://panel.example' . FakePackagePanel::BASE, Delivery::SubscriptionCredentials);
        self::assertSame($fingerprint, Server::query()->findOrFail($created['server']['id'])->meta[CustomPass::META] ?? null, 'the pass of the package run kept');
    }

    public function testATryFetchesAPackagePanelsCatalogueAndCredit(): void
    {
        $packagePanel = $this->outgoingFake(FakePackagePanel::class);
        $packagePanel->blocked = true;

        $packages = $this->decode($this->postJson('/api/admin/servers/custom/try', ['request' => 'packages'] + self::packagePanelForm()))['step'];
        self::assertTrue($packages['ok']);
        self::assertSame(3, $packages['read']['count']);
        self::assertSame([FakePackagePanel::PLAN_15, FakePackagePanel::PLAN_45, FakePackagePanel::PLAN_UNLIMITED], array_column($packages['read']['packages'], 'key'));

        $balance = $this->decode($this->postJson('/api/admin/servers/custom/try', ['request' => 'balance'] + self::packagePanelForm()))['step'];
        self::assertSame('balance', $balance['step']);
        self::assertSame(['available' => '1000000', 'blocked' => true], $balance['read']);
        self::assertSame(['GET /clients/get-enabled-plans', 'GET /seller/balance'], $packagePanel->calls, 'reads alone');
    }

    public function testAPackagePanelsCatalogueIsItsInboundsAndItsBalanceIsRead(): void
    {
        [$packagePanel, $provider, $server] = $this->packagePanel();

        $capabilities = $this->service(ProviderRegistry::class)->capabilities($server);
        self::assertTrue($capabilities->packages && $capabilities->addDays && $capabilities->credentials && $capabilities->inbounds);
        self::assertFalse($capabilities->oneInbound, 'many of its packages on sale at once');

        $packages = $provider->listInbounds();
        self::assertSame([FakePackagePanel::PLAN_15, FakePackagePanel::PLAN_45, FakePackagePanel::PLAN_UNLIMITED], array_map(static fn(InboundInfo $inbound): string => $inbound->key, $packages), 'the enabled plans alone');
        self::assertSame('(1x) 15GB-1M + 3D', $packages[0]->remark);
        self::assertEquals(new PackageTerms('(1x) 15GB-1M + 3D', 15 * self::GIB, 33, 1, '60000'), $packages[0]->package);
        self::assertEquals(new PackageTerms('(4x) Unlimited-12M + 30D', 0, 390, 4, '1200000'), $packages[2]->package, '"Unlimited" is no limit');

        self::assertSame(['available' => '1000000', 'blocked' => false], $provider->balance());
        $packagePanel->blocked = true;
        $packagePanel->creditLimit = null;
        self::assertSame(['available' => null, 'blocked' => true], $provider->balance(), 'no limit is no number');

        // Without its token: the panel's 401, the token refused.
        $server->api_token = 'wrong-token-123456';
        $refused = self::failure(fn() => $this->service(ProviderRegistry::class)->forServer($server)->testConnection());
        self::assertInstanceOf(AuthenticationException::class, $refused);
        self::assertSame(AuthenticationFailure::Token, $refused->failure);
    }

    public function testASaleOnAPackageMakesTheUserThereAndHandsOverItsUsernameAndPassword(): void
    {
        [$packagePanel, $provider] = $this->packagePanel();

        $client = $provider->createClient([FakePackagePanel::PLAN_15], new ClientSpec('ali_1', 99 * self::GIB, Expiry::at(new \DateTimeImmutable('@' . (Carbon::now()->getTimestamp() + 3 * 86400))), 7, telegramId: 4242, comment: 'tg:4242'));

        $id = $packagePanel->idOf('ali_1') ?? self::fail('no user on the panel');
        $user = $packagePanel->clients[$id];
        self::assertSame(1, $packagePanel->purchases('store'));
        self::assertMatchesRegularExpression('/^' . FakePackagePanel::PREFIX . '[a-z]{5}\z/', $user['username'], 'the panel made its username');
        self::assertMatchesRegularExpression('/^[a-z0-9]{8}\z/', $user['password'], 'the secret the shop made, sent as a multipart form');
        self::assertSame('ali_1', $client->name);
        self::assertTrue($client->enabled);
        self::assertSame(15 * self::GIB, $client->totalBytes, 'the package\'s traffic, never the spec\'s');
        self::assertSame(Carbon::now()->getTimestamp() + 33 * 86400, $client->expiry->deadline()?->getTimestamp(), 'its days');
        self::assertSame($user['subscription_link'], $client->subscriptionUrl);
        self::assertEquals(new Credentials($user['username'], $user['password']), $client->credentials);
        self::assertSame($packagePanel->shown($id)['active_plan']['id'], $provider->read('ali_1')?->secondId, 'its active plan: {{second_id}}');

        // A package panel's client is made on one package, no more, no fewer: nothing sent otherwise.
        $calls = count($packagePanel->calls);
        $failure = self::failure(static fn() => $provider->createClient([FakePackagePanel::PLAN_15, FakePackagePanel::PLAN_45], new ClientSpec('ali_2')));
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertCount($calls, $packagePanel->calls);
    }

    public function testWhatATestRunSeesNeverShowsThePasswordTheShopMade(): void
    {
        [$packagePanel, $provider] = $this->packagePanel();
        $seen = [];
        $provider->client()->record(static function (Exchange $exchange) use (&$seen): void {
            $seen[] = $exchange->toArray();
        });

        $provider->createClient([FakePackagePanel::PLAN_15], new ClientSpec('ali_1'));
        $provider->findClient('ali_1');

        $password = $packagePanel->clients[(string) $packagePanel->idOf('ali_1')]['password'];
        self::assertCount(3, $seen, 'the create, its read, a read later');
        foreach ($seen as $i => $step) {
            self::assertIsString($step['answer']);
            self::assertStringNotContainsString($password, $step['answer'] . $step['request']['body'], "step {$i}");
            self::assertIsArray(json_decode($step['answer'], true), "step {$i}: still JSON");
        }
        self::assertStringContainsString('password: `' . Exchange::MASK . '`', (string) json_decode((string) $seen[0]['answer'], true)['text_to_copy'], 'the create\'s own answer');
        self::assertSame(Exchange::MASK, json_decode((string) $seen[2]['answer'], true)['clients']['data'][0]['password'], 'and every read after');
    }

    public function testARenewalBuysThePackageAgainWhichThePanelQueuesAndDaysAreAdded(): void
    {
        [$packagePanel, $provider] = $this->packagePanel();
        $provider->createClient([FakePackagePanel::PLAN_15], new ClientSpec('ali_1'));
        $id = (string) $packagePanel->idOf('ali_1');
        $packagePanel->use($id, 3);
        $end = Carbon::now()->getTimestamp() + 33 * 86400;

        $renewed = $provider->renewClient('ali_1', FakePackagePanel::PLAN_45);

        self::assertSame(1, $packagePanel->purchases('add-plan'));
        self::assertSame([15 * self::GIB, 3 * self::GIB, $end], [$renewed->totalBytes, $renewed->downloadBytes, $renewed->expiry->deadline()?->getTimestamp()], 'queued: what the panel shows is the plan in use, as it was');

        $extended = $provider->addDays('ali_1', 3);
        self::assertSame($end + 3 * 86400, $extended->expiry->deadline()?->getTimestamp(), 'days added to the plan in use');
        self::assertSame(1, $packagePanel->purchases('add-plan'), 'days cost no package');

        // The plan in use ends: the queued one runs from its end.
        $packagePanel->endPlan($id);
        $next = $provider->findClient('ali_1') ?? self::fail();
        self::assertSame([45 * self::GIB, 0], [$next->totalBytes, $next->downloadBytes]);
        self::assertSame(Carbon::now()->getTimestamp() + 33 * 86400, $next->expiry->deadline()?->getTimestamp());

        // Past what the panel adds at once: its refusal, nothing done.
        $failure = self::failure(static fn() => $provider->addDays('ali_1', 101));
        self::assertInstanceOf(CustomApiException::class, $failure);
        self::assertSame(422, $failure->httpStatus);
        self::assertFalse($failure->mayHaveBeenDone());
    }

    public function testAUserWhosePlanEndedReadsEndedItsEndKept(): void
    {
        [$packagePanel, $provider] = $this->packagePanel();
        $provider->createClient([FakePackagePanel::PLAN_15], new ClientSpec('ali_1'));
        $id = (string) $packagePanel->idOf('ali_1');
        $end = Carbon::now()->getTimestamp() + 33 * 86400;

        // Its days ran out: the end gone by, kept.
        Carbon::setTestNow(Carbon::now()->addDays(40));
        $ended = $provider->findClient('ali_1') ?? self::fail();
        self::assertNull($packagePanel->shown($id)['active_plan']);
        self::assertSame($end, $ended->expiry->deadline()?->getTimestamp());
        self::assertSame(0, $ended->totalBytes, 'no plan in use: no limit read — its end says it is over');
        self::assertNull($provider->read('ali_1')?->secondId);

        // Days cannot be added without the plan's id: not sent.
        $failure = self::failure(static fn() => $provider->addDays('ali_1', 3));
        self::assertStringContainsString('شناسه دوم', $failure->getMessage());
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertNotContains('POST /clients/extend-plan', $packagePanel->calls);

        // Its traffic used up while its end is still ahead: ended now.
        $provider->createClient([FakePackagePanel::PLAN_15], new ClientSpec('sara_1'));
        $packagePanel->use((string) $packagePanel->idOf('sara_1'), 15);
        self::assertSame(Carbon::now()->getTimestamp(), $provider->findClient('sara_1')?->expiry->deadline()?->getTimestamp());
    }

    public function testASwitchUsesItsRequestsAndAnUpdateSendsTheDetailsAlone(): void
    {
        [$packagePanel, $provider] = $this->packagePanel();
        $provider->createClient([FakePackagePanel::PLAN_15], new ClientSpec('ali_1'));
        $id = (string) $packagePanel->idOf('ali_1');

        $provider->setClientEnabled('ali_1', false);
        self::assertFalse($packagePanel->clients[$id]['is_active']);
        self::assertFalse($provider->findClient('ali_1')?->enabled);
        $provider->setClientEnabled('ali_1', true);
        self::assertTrue($packagePanel->clients[$id]['is_active']);

        $updated = $provider->updateClient(new ClientSpec('ali_1', 50 * self::GIB, comment: 'tg:7 @sara', enabled: false));
        self::assertSame('tg:7 @sara', $packagePanel->clients[$id]['notes'], 'its details');
        self::assertSame(15 * self::GIB, $updated->totalBytes, 'its terms the package\'s still');
        self::assertFalse($updated->enabled, 'and switched as wanted');
        self::assertSame(1, $packagePanel->purchases());
    }

    public function testTheListIsReadPageByPageAndAUserByItsExactName(): void
    {
        [$packagePanel, $provider] = $this->packagePanel();
        $packagePanel->creditLimit = null;
        for ($i = 1; $i <= 130; $i++) {
            $provider->create(new ClientSpec("user_{$i}"), FakePackagePanel::PLAN_15);
        }
        $packagePanel->calls = [];

        $names = array_map(static fn(ClientInfo $client): string => $client->name, $provider->listClients());

        self::assertCount(130, $names);
        self::assertContains('user_1', $names);
        self::assertContains('user_130', $names);
        self::assertSame(['GET /clients', 'GET /clients'], $packagePanel->calls, 'two pages of 100');

        // Its name matches 42 users in part (user_1, user_10…, user_100…): the one of its own name is read.
        $packagePanel->calls = [];
        self::assertSame('user_1', $provider->findClient('user_1')?->name);
        self::assertSame(['GET /clients'], $packagePanel->calls);

        // 111 match "user_1" in part, newest first, once 100 more are made: past the 100 a read gives, the oldest is not
        // among them — which says nothing of whether it is gone.
        $provider->create(new ClientSpec('user'), FakePackagePanel::PLAN_15);
        for ($i = 131; $i <= 230; $i++) {
            $provider->create(new ClientSpec("user_{$i}"), FakePackagePanel::PLAN_15);
        }
        $cut = self::failure(static fn() => $provider->findClient('user_1'));
        self::assertNotInstanceOf(NotFoundException::class, $cut);
        self::assertSame('پنل کاربرهای بیشتری از آنچه در جواب آمده با این نام دارد و کاربر در جواب نبود؛ نمی‌شود گفت کاربر حذف شده است.', $cut->getMessage());
        self::assertFalse($cut->unavailable(), 'no server down for it');
        $kept = self::failure(static fn() => $provider->deleteClient('user'));
        self::assertNotInstanceOf(NotFoundException::class, $kept, 'never taken for one gone');
        self::assertFalse($kept->mayHaveBeenDone());
        self::assertNotContains('POST /clients/delete', $packagePanel->calls);
        self::assertNull($provider->findClient('nobody_here'), 'none of its name, and none more: not there');
    }

    public function testADeleteRemovesTheUser(): void
    {
        [$packagePanel, $provider] = $this->packagePanel();
        $provider->createClient([FakePackagePanel::PLAN_15], new ClientSpec('ali_1'));
        $provider->renewClient('ali_1', FakePackagePanel::PLAN_15);

        $provider->deleteClient('ali_1');

        self::assertSame([], $packagePanel->clients);
        self::assertSame(['ali_1'], array_column($packagePanel->deleted, 'name'));
        self::assertSame(45000.0, $packagePanel->invoice, 'its queued plan refunded');
        self::assertNull($provider->findClient('ali_1'));
        self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $provider->deleteClient('ali_1')), 'gone already');
    }

    public function testABillingRefusalIsNoCreditAndNothingBought(): void
    {
        [$packagePanel, $provider] = $this->packagePanel();
        $packagePanel->creditLimit = 10000;

        $failure = self::failure(static fn() => $provider->createClient([FakePackagePanel::PLAN_15], new ClientSpec('ali_1')));

        self::assertInstanceOf(CustomApiException::class, $failure);
        self::assertSame(CustomApiException::NO_CREDIT, $failure->hint);
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertSame('Your credit is not enough for this plan.', $failure->panelMessage);
        self::assertSame('پنل درخواست را رد کرد. ' . CustomApiException::NO_CREDIT . ' (Your credit is not enough for this plan.)', ProviderErrorPresenter::describe($failure));
        self::assertSame(0, $packagePanel->purchases());

        $packagePanel->creditLimit = 1_000_000;
        $provider->createClient([FakePackagePanel::PLAN_15], new ClientSpec('ali_1'));
        $packagePanel->blocked = true;
        $failure = self::failure(static fn() => $provider->renewClient('ali_1', FakePackagePanel::PLAN_15));
        self::assertTrue($failure instanceof CustomApiException && $failure->hint === CustomApiException::NO_CREDIT);
        self::assertSame(1, $packagePanel->purchases());

        // Days cost nothing: the panel's 403 for an unlimited plan is its own refusal, in its words.
        $packagePanel->blocked = false;
        $provider->createClient([FakePackagePanel::PLAN_UNLIMITED], new ClientSpec('sara_1'));
        $refused = self::failure(static fn() => $provider->addDays('sara_1', 3));
        self::assertTrue($refused instanceof CustomApiException && $refused->hint !== CustomApiException::NO_CREDIT);
        self::assertSame([403, 'Unlimited plans cannot be extended.'], [$refused->httpStatus, $refused->panelMessage]);
        self::assertStringNotContainsString(CustomApiException::NO_CREDIT, ProviderErrorPresenter::describe($refused));
        self::assertFalse($refused->mayHaveBeenDone());
    }

    public function testAPurchaseWhoseAnswerWasLostIsNeverSentAgain(): void
    {
        [$packagePanel, $provider] = $this->packagePanel();

        $packagePanel->loses = 'POST /clients/store';
        $failure = self::failure(static fn() => $provider->createClient([FakePackagePanel::PLAN_15], new ClientSpec('ali_1')));
        self::assertInstanceOf(ConnectionException::class, $failure);
        self::assertTrue($failure->mayHaveBeenDone());
        self::assertSame(1, $packagePanel->purchases('store'));
        self::assertSame(['POST /clients/store'], $packagePanel->calls, 'never sent again, nothing after it');

        foreach (['loses' => ConnectionException::class, 'fails' => CustomApiException::class] as $how => $thrown) {
            $packagePanel->calls = [];
            $packagePanel->{$how} = 'POST /clients/add-plan';
            $failure = self::failure(static fn() => $provider->renewClient('ali_1', FakePackagePanel::PLAN_45));
            self::assertInstanceOf($thrown, $failure, $how);
            self::assertTrue($failure->mayHaveBeenDone(), $how);
            self::assertSame(['GET /clients', 'POST /clients/add-plan'], $packagePanel->calls, "{$how}: read first, bought once");
        }
        self::assertSame(2, $packagePanel->purchases('add-plan'));
    }

    /**
     * A saved server of the fake terms panel, described by `$raw`, a full test run of it passed.
     *
     * @param array<string, mixed> $raw
     */
    private function termsServer(array $raw): Server
    {
        $recipe = Recipe::parse($raw);

        return $this->panelServer('CP', [
            'driver' => 'custom', 'base_url' => 'https://panel.example', 'api_token' => null, 'username' => FakeCustomPanel::USERNAME, 'password' => FakeCustomPanel::PASSWORD, 'serves_subscriptions' => true,
            'meta' => ['recipe' => $recipe->toArray(), CustomPass::META => CustomPass::fingerprint($recipe, 'https://panel.example', Delivery::Subscription)],
        ]);
    }

    /**
     * The fixture's package-panel recipe on a saved server of the fake package panel, and its provider.
     *
     * @return array{FakePackagePanel, CustomProvider, Server}
     */
    private function packagePanel(): array
    {
        Carbon::setTestNow(new Carbon('2026-12-08 10:00:00', 'UTC'));
        $packagePanel = $this->outgoingFake(FakePackagePanel::class);
        $recipe = Recipe::parse(json_decode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/custom-panel-package.json'), true));
        $server = $this->panelServer('Reseller', [
            'driver' => 'custom', 'base_url' => 'https://panel.example' . FakePackagePanel::BASE, 'api_token' => FakePackagePanel::TOKEN, 'username' => null, 'password' => null, 'serves_subscriptions' => true,
            'meta' => ['recipe' => $recipe->toArray(), CustomPass::META => CustomPass::fingerprint($recipe, 'https://panel.example' . FakePackagePanel::BASE, Delivery::Subscription)],
        ]);
        $provider = $this->service(ProviderRegistry::class)->forServer($server);
        self::assertInstanceOf(CustomProvider::class, $provider);

        return [$packagePanel, $provider, $server];
    }

    /** @param \Closure(): mixed $call */
    private static function failure(\Closure $call): ProviderException
    {
        try {
            $call();
        } catch (ProviderException $e) {
            return $e;
        }

        self::fail('expected a ProviderException');
    }

    /**
     * The server form of the fixture's package-panel recipe on the fake package panel, delivering the link and the
     * username and password.
     *
     * @return array<string, mixed>
     */
    private static function packagePanelForm(): array
    {
        return [
            'driver' => 'custom', 'name' => 'Reseller', 'base_url' => 'https://panel.example' . FakePackagePanel::BASE, 'api_token' => FakePackagePanel::TOKEN,
            'recipe' => RecipeTest::packagePanel(), 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true, 'delivery' => 'subscription_credentials',
        ];
    }

    /**
     * The server form of the fixture's recipe on the fake panel.
     *
     * @param array<string, mixed> $with
     * @return array<string, mixed>
     */
    private static function form(array $with = []): array
    {
        return $with + [
            'driver' => 'custom', 'name' => 'Custom', 'base_url' => 'https://panel.example', 'username' => FakeCustomPanel::USERNAME, 'password' => FakeCustomPanel::PASSWORD,
            'recipe' => RecipeTest::marzban(), 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true, 'delivery' => 'subscription',
        ];
    }
}
