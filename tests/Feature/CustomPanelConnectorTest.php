<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Session\Session;
use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Drivers\Custom\CustomPass;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\HttpTestCase;
use Tests\Support\FakeCustomPanel;
use Tests\Unit\Providers\Custom\RecipeTest;

/**
 * «پنل سفارشی» through the servers API and a sale, against a fake panel the fixture's recipe describes: added with its
 * recipe — kept and shown back as the object, its secrets never —, not sold until a full test run passed and its pass
 * was saved with it, unsellable again once its delivery changes without a new one, a pass of anything else refused, a
 * save that leaves the recipe out (the bot's) keeping it and its pass; then sold, its client made on the panel and its
 * link kept on the service.
 */
final class CustomPanelConnectorTest extends HttpTestCase
{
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
        $recipe = Recipe::parse(RecipeTest::marzban());
        $server = $this->panelServer('CP', [
            'driver' => 'custom', 'base_url' => 'https://panel.example', 'api_token' => null, 'username' => FakeCustomPanel::USERNAME, 'password' => FakeCustomPanel::PASSWORD, 'serves_subscriptions' => true,
            'meta' => ['recipe' => $recipe->toArray(), CustomPass::META => CustomPass::fingerprint($recipe, 'https://panel.example', Delivery::Subscription)],
        ]);
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);

        $order = $this->buy($customer, $plan, $server);

        $subscription = Subscription::query()->findOrFail($order->refresh()->subscription_id);
        $client = $this->panel->users[$subscription->remote_name] ?? self::fail('no client on the panel');
        self::assertSame(30 * 1024 ** 3, $client['data_limit']);
        self::assertSame(['on_hold', 720 * 3600], [$client['status'], $client['on_hold_expire_duration']], 'its month from the first connection: the recipe\'s on-hold create');
        self::assertSame('https://panel.example' . $client['subscription_url'], $subscription->subscription_url);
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
        $recipe = Recipe::parse($raw);
        $server = $this->panelServer('CP', [
            'driver' => 'custom', 'base_url' => 'https://panel.example', 'api_token' => null, 'username' => FakeCustomPanel::USERNAME, 'password' => FakeCustomPanel::PASSWORD, 'serves_subscriptions' => true,
            'meta' => ['recipe' => $recipe->toArray(), CustomPass::META => CustomPass::fingerprint($recipe, 'https://panel.example', Delivery::Subscription)],
        ]);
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
