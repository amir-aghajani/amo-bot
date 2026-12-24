<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Session\Session;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Drivers\Custom\CustomPass;
use App\Modules\Providers\Drivers\Custom\CustomProvider;
use App\Modules\Providers\Drivers\Custom\CustomWaiver;
use App\Modules\Providers\Drivers\Custom\Detect\ApiDescription;
use App\Modules\Providers\Drivers\Custom\Detect\RecipeBuilder;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Providers\Services\ServerReadiness;
use App\Modules\Providers\Services\ServerService;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Services\WalletService;
use App\Support\Persian;
use App\Support\Validation;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;
use Tests\Support\FakeCustomPanel;
use Tests\Support\FakePackagePanel;
use Tests\Unit\Providers\Custom\RecipeTest;

/**
 * «بدون آزمایش کامل بفروش» through the servers API (`sell_untried`): a «پنل سفارشی» server saved so is first checked on
 * its panel, read-only, on the form's credentials — the connection test, a package panel's packages and credit, the
 * list's first page when a bare-404 «کاربر پیدا نشد» proves no address (none to read: refused) —, any
 * failure refusing the save as a check says it, and then sells, its owner's choice kept with who made it and when; the
 * choice stays across saves of the same recipe, address and delivery without a check again — unless asked for again on
 * other credentials or another way to the panel —, checks past their time say so, a custom panel's probe ends within its
 * own, a change of the recipe, address or delivery drops it for good, a pass of a full test run takes its place, and
 * false drops it. A server sold so sells for real, yet stops at every other gate — switched off, an account its panel
 * blocks (the credit the checks read kept as the sync keeps it) —, and sells nothing once its choice is dropped.
 */
final class CustomServerUntriedTest extends HttpTestCase
{
    private const URL = 'https://panel.example';

    private FakeCustomPanel $panel;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(new Carbon('2026-12-12 09:30:00', 'UTC'));
        $this->loginAsAdmin();
        $this->panel = $this->outgoingFake(FakeCustomPanel::class);
    }

    public function testASaveToSellUntriedChecksThePanelReadOnlyAndTheServerSells(): void
    {
        $released = [];
        $this->panel->watch = function () use (&$released): void {
            $released[] = (new \ReflectionProperty(Session::class, 'released'))->getValue($this->service(Session::class));
        };

        $created = $this->decode($this->postJson('/api/admin/servers', self::form(['sell_untried' => true])));
        $id = $created['server']['id'];
        self::assertNull($created['server']['unsellable_reason'], 'it sells');
        self::assertFalse($created['server']['recipe_passed'], 'no pass sells it');
        self::assertSame(['at' => now()->toIso8601String()], $created['server']['sold_untried'], 'since when (who chose it kept beside it)');
        self::assertTrue($created['probe']['ok']);
        self::assertSame([], $this->panel->users, 'no user made');
        self::assertSame([], self::writes($this->panel->calls), 'reads alone: the sign-in and the get of a name no user has');
        self::assertNotSame([], preg_grep('#^GET /api/user/amonone#', $this->panel->calls), 'its connection test: the get of a made-up name');
        self::assertSame([true], array_values(array_unique($released, SORT_REGULAR)), 'the owner\'s other requests never wait behind it');

        $server = Server::query()->findOrFail($id);
        $fingerprint = CustomPass::fingerprint(Recipe::parse(RecipeTest::marzban()), self::URL, Delivery::Subscription);
        self::assertSame(['fingerprint' => $fingerprint, 'by' => self::ADMIN_USERNAME, 'at' => now()->toIso8601String()], $server->meta[CustomWaiver::META] ?? null);
        self::assertArrayNotHasKey(CustomPass::META, $server->meta ?? []);
        self::assertNull($this->service(ServerReadiness::class)->problem($server));

        // Shown as it is kept, on the list and the server's page alike.
        $listed = array_column($this->decode($this->get('/api/admin/servers'))['servers'], null, 'id')[$id];
        self::assertSame($created['server']['sold_untried'], $listed['sold_untried']);
        self::assertSame($created['server']['sold_untried'], $this->decode($this->get("/api/admin/servers/{$id}"))['server']['sold_untried']);
    }

    public function testEachCheckThatFailsRefusesTheSaveAsACheckOfTheServerSaysIt(): void
    {
        // A wrong password: the sign-in refused.
        $response = $this->postJson('/api/admin/servers', self::form(['password' => 'Wrong-Pass1', 'sell_untried' => true]));
        self::assertSame(422, $response->getStatusCode());
        self::assertSame([self::failed('test', $this->failure(self::form(['password' => 'Wrong-Pass1'])))], $this->decode($response)['errors']['sell_untried']);
        self::assertSame(0, Server::query()->count(), 'nothing saved');

        // The panel's get answers a 500: the connection test failed.
        $this->panel->refuses = 'GET /api/user/';
        $response = $this->postJson('/api/admin/servers', self::form(['sell_untried' => true]));
        self::assertSame([self::failed('test', $this->failure(self::form()))], $this->decode($response)['errors']['sell_untried']);
        self::assertSame(0, Server::query()->count());
        self::assertSame([], self::writes($this->panel->calls), 'never a write');

        // An edit refused leaves the server as it was.
        $this->panel->refuses = null;
        $id = $this->decode($this->postJson('/api/admin/servers', self::form()))['server']['id'];
        $this->panel->refuses = 'GET /api/user/';
        $response = $this->putJson("/api/admin/servers/{$id}", self::form(['name' => 'Renamed', 'password' => '', 'sell_untried' => true]));
        self::assertSame(422, $response->getStatusCode());
        $server = Server::query()->findOrFail($id);
        self::assertSame(['Custom', null], [$server->name, $server->meta[CustomWaiver::META] ?? null]);

        // Not a switch.
        $this->panel->refuses = null;
        $response = $this->unchecked()->putJson("/api/admin/servers/{$id}", self::form(['password' => '', 'sell_untried' => 'maybe']));
        self::assertSame([Validation::NOT_A_SWITCH], $this->decode($response)['errors']['sell_untried']);
    }

    public function testAPackagePanelIsCheckedForItsConnectionPackagesAndCreditAndNothingIsBought(): void
    {
        $package = $this->outgoingFake(FakePackagePanel::class);

        $created = $this->decode($this->postJson('/api/admin/servers', self::packageForm(['sell_untried' => true])));
        self::assertNull($created['server']['unsellable_reason']);
        self::assertNotNull($created['server']['sold_untried']);
        self::assertContains('GET /clients/get-enabled-plans', $package->calls, 'its packages read');
        self::assertContains('GET /seller/balance', $package->calls, 'its credit read');
        self::assertSame([], array_values(array_filter($package->calls, static fn(string $call): bool => !str_starts_with($call, 'GET '))), 'reads alone');
        self::assertSame(0, $package->purchases(), 'nothing bought');
        Server::query()->delete();

        foreach (['packages' => 'GET /clients/get-enabled-plans', 'balance' => 'GET /seller/balance'] as $step => $call) {
            $package->fails = $call;
            $response = $this->postJson('/api/admin/servers', self::packageForm(['sell_untried' => true]));
            self::assertSame(422, $response->getStatusCode(), $step);
            self::assertStringStartsWith(sprintf(CustomWaiver::FAILED[$step], ''), $this->decode($response)['errors']['sell_untried'][0], $step);
            self::assertStringEndsWith('(Server Error)', $this->decode($response)['errors']['sell_untried'][0], "{$step}: the panel's own words after the diagnosis");
        }

        $package->plans = [];
        $response = $this->postJson('/api/admin/servers', self::packageForm(['sell_untried' => true]));
        self::assertSame([CustomWaiver::NO_PACKAGES], $this->decode($response)['errors']['sell_untried'], 'a catalogue none was read from');

        $response = $this->postJson('/api/admin/servers', self::packageForm(['api_token' => 'wrong-token-123456', 'sell_untried' => true]));
        self::assertSame([self::failed('test', $this->failure(self::packageForm(['api_token' => 'wrong-token-123456'])))], $this->decode($response)['errors']['sell_untried'], 'the token refused');
        self::assertSame(0, Server::query()->count());
        self::assertSame(0, $package->purchases());
    }

    public function testTheChoiceStaysWithoutACheckAgainAndGoesForGoodWithAChangeOfRecipeAddressOrDelivery(): void
    {
        $id = $this->decode($this->postJson('/api/admin/servers', self::form(['sell_untried' => true])))['server']['id'];
        $kept = Server::query()->findOrFail($id)->meta[CustomWaiver::META];

        // Ticked again, nothing of the three changed: kept as it was, nothing asked; left out (the bot's save), kept too.
        Carbon::setTestNow(now()->addHour());
        $this->panel->calls = [];
        $saved = $this->decode($this->putJson("/api/admin/servers/{$id}", self::form(['name' => 'Custom 2', 'password' => '', 'sell_untried' => true])));
        self::assertNull($saved['server']['unsellable_reason']);
        self::assertSame([], $this->panel->calls, 'no check again');
        self::assertSame($kept, Server::query()->findOrFail($id)->meta[CustomWaiver::META]);
        $saved = $this->decode($this->putJson("/api/admin/servers/{$id}", array_diff_key(self::form(['notes' => 'n', 'password' => '']), ['recipe' => true])));
        self::assertNull($saved['server']['unsellable_reason'], 'the bot\'s save keeps it');
        self::assertSame($kept, Server::query()->findOrFail($id)->meta[CustomWaiver::META]);

        // Ticked again on another way to the panel (its timeout) or other credentials: checked again — chosen anew, or
        // refused —; left out (the bot's save), kept without a check.
        $this->panel->calls = [];
        $other = $this->decode($this->putJson("/api/admin/servers/{$id}", self::form(['password' => '', 'timeout' => 45, 'sell_untried' => true])));
        self::assertNull($other['server']['unsellable_reason']);
        self::assertNotSame([], $this->panel->calls, 'another timeout: checked again');
        self::assertSame(['at' => now()->toIso8601String()], $other['server']['sold_untried'], 'chosen anew');
        $refused = $this->putJson("/api/admin/servers/{$id}", self::form(['password' => 'Wrong-Pass1', 'timeout' => 45, 'sell_untried' => true]));
        self::assertSame(422, $refused->getStatusCode(), 'another password: checked again, and refused');
        self::assertSame(FakeCustomPanel::PASSWORD, Server::query()->findOrFail($id)->password, 'nothing saved');
        $this->panel->calls = [];
        $this->decode($this->putJson("/api/admin/servers/{$id}", array_diff_key(self::form(['password' => '', 'timeout' => 60]), ['recipe' => true])));
        self::assertSame([], $this->panel->calls);
        self::assertIsArray(Server::query()->findOrFail($id)->meta[CustomWaiver::META] ?? null, 'the bot\'s save on another timeout keeps it');

        $changed = RecipeTest::marzban();
        $changed['names']['max'] = 30;
        $cases = [
            'another recipe' => ['recipe' => $changed],
            'another address' => ['base_url' => 'https://other.example', 'password' => FakeCustomPanel::PASSWORD],
            'another delivery' => ['delivery' => 'both'],
        ];
        foreach ($cases as $case => $change) {
            $this->decode($this->putJson("/api/admin/servers/{$id}", self::form(['password' => '', 'sell_untried' => true])));
            self::assertIsArray(Server::query()->findOrFail($id)->meta[CustomWaiver::META] ?? null, $case);

            $moved = $this->decode($this->putJson("/api/admin/servers/{$id}", array_diff_key(self::form($change + ['password' => '']), ['sell_untried' => true])));
            self::assertSame(CustomDriver::UNTRIED, $moved['server']['unsellable_reason'], $case);
            self::assertNull($moved['server']['sold_untried'], $case);
            self::assertArrayNotHasKey(CustomWaiver::META, Server::query()->findOrFail($id)->meta ?? [], "{$case}: dropped");

            // Back as it was: it never comes back with it.
            $back = $this->decode($this->putJson("/api/admin/servers/{$id}", self::form(['password' => FakeCustomPanel::PASSWORD])));
            self::assertSame(CustomDriver::UNTRIED, $back['server']['unsellable_reason'], "{$case}, back");
        }

        // A change made with the box ticked is checked again — on the password kept (the form's blank) — and chosen anew.
        $this->panel->calls = [];
        $again = $this->decode($this->putJson("/api/admin/servers/{$id}", self::form(['recipe' => $changed, 'password' => '', 'sell_untried' => true])));
        self::assertNull($again['server']['unsellable_reason']);
        self::assertContains('POST /api/admin/token', $this->panel->calls, 'signed in on the password kept');
        self::assertSame(CustomPass::fingerprint(Recipe::parse($changed), self::URL, Delivery::Subscription), Server::query()->findOrFail($id)->meta[CustomWaiver::META]['fingerprint'] ?? null);

        // False drops it.
        $dropped = $this->decode($this->putJson("/api/admin/servers/{$id}", self::form(['recipe' => $changed, 'password' => '', 'sell_untried' => false])));
        self::assertSame(CustomDriver::UNTRIED, $dropped['server']['unsellable_reason']);
        self::assertArrayNotHasKey(CustomWaiver::META, Server::query()->findOrFail($id)->meta ?? []);
    }

    public function testAPassOfAFullTestRunTakesItsPlaceAndAServerAPassSellsTakesNoChoice(): void
    {
        $id = $this->decode($this->postJson('/api/admin/servers', self::form(['sell_untried' => true])))['server']['id'];

        // The pass a full test run of what is saved answers (CustomTrial; its run is CustomPanelConnectorTest's).
        $pass = $this->service(CustomPass::class)->token(CustomPass::fingerprint(Recipe::parse(RecipeTest::marzban()), self::URL, Delivery::Subscription));
        $passed = $this->decode($this->putJson("/api/admin/servers/{$id}", self::form(['password' => '', 'recipe_pass' => $pass, 'sell_untried' => true])));
        self::assertNull($passed['server']['unsellable_reason']);
        self::assertNull($passed['server']['sold_untried'], 'the pass sells it');
        self::assertTrue($passed['server']['recipe_passed']);
        $meta = Server::query()->findOrFail($id)->meta ?? [];
        self::assertArrayHasKey(CustomPass::META, $meta);
        self::assertArrayNotHasKey(CustomWaiver::META, $meta, 'the choice gone');

        // Ticked on a server its pass sells: nothing asked, nothing kept.
        $this->panel->calls = [];
        $again = $this->decode($this->putJson("/api/admin/servers/{$id}", self::form(['password' => '', 'sell_untried' => true])));
        self::assertNull($again['server']['sold_untried']);
        self::assertSame([], $this->panel->calls);
        self::assertArrayNotHasKey(CustomWaiver::META, Server::query()->findOrFail($id)->meta ?? []);

        // A choice kept beside a pass that holds (as an older save may have left it) is not what sells it.
        $server = Server::query()->findOrFail($id);
        $server->forceFill(['meta' => ($server->meta ?? []) + [CustomWaiver::META => CustomWaiver::of((string) CustomPass::of($server), 'someone')]])->save();
        self::assertNull(CustomWaiver::standing($server));
        self::assertNull($this->decode($this->get("/api/admin/servers/{$id}"))['server']['sold_untried']);
    }

    public function testChecksPastTheirTimeAreSaidSoAndAProbeOfACustomPanelEndsWithinItsOwn(): void
    {
        // Each answer takes 100 seconds on a panel given 120: the first request, cut to the checks' 60, outlives them.
        $this->panel->takes = 100;
        $response = $this->postJson('/api/admin/servers', self::form(['timeout' => 120, 'sell_untried' => true]));
        self::assertSame([sprintf(CustomWaiver::TIME_UP, Persian::digits('60'))], $this->decode($response)['errors']['sell_untried']);

        // One its own timeout ends while the checks have time left: the panel's failure, as a check says it.
        $this->panel->takes = 40;
        $refusal = $this->decode($this->postJson('/api/admin/servers', self::form(['timeout' => 30, 'sell_untried' => true])))['errors']['sell_untried'][0];
        self::assertStringStartsWith(sprintf(CustomWaiver::FAILED['test'], ''), $refusal);
        self::assertSame(0, Server::query()->count());

        // A probe of a custom panel ends within 45 seconds, its every request together: the sign-in took 40, the get had 5.
        $start = now()->getTimestamp();
        $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form(['timeout' => 120])))['probe'];
        self::assertFalse($probe['ok']);
        self::assertSame(45, now()->getTimestamp() - $start);
        self::assertSame([sprintf(ServerService::PROBE_TIME_UP, Persian::digits('45')), null], [$probe['error'], $probe['error_detail']], 'its time ran out: not the panel\'s own timeout to raise');

        // Adding one sold untried ends within 85 seconds: the checks took 50 (25 a request), its first check has the 35 left.
        $this->panel->takes = 25;
        $start = now()->getTimestamp();
        $created = $this->decode($this->postJson('/api/admin/servers', self::form(['timeout' => 120, 'sell_untried' => true])));
        self::assertNotNull($created['server']['sold_untried'], 'added, sold untried');
        self::assertSame(sprintf(ServerService::PROBE_TIME_UP, Persian::digits('35')), $created['probe']['error']);
        self::assertSame(85, now()->getTimestamp() - $start);
        Server::query()->delete();

        // A saved server's client, kept for it, has its own time again after its probe.
        $this->panel->takes = 0;
        $server = $this->service(ServerService::class)->create(self::form(['timeout' => 120]));
        self::assertTrue($this->service(ServerService::class)->check($server)['ok']);
        $this->panel->takes = 50;
        $this->service(ProviderRegistry::class)->forServer($server)->testConnection();
    }

    public function testARecipeWhoseNotFoundIsAStatusAloneMustProveItsAddressByARead(): void
    {
        // «کاربر پیدا نشد» a bare 404, on a token: any wrong address answering 404 passes the connection test.
        $bare = RecipeTest::marzban();
        $bare['errors']['not_found'] = ['status' => [404]];
        $bare['auth'] = ['mode' => 'token', 'token' => ['in' => 'header', 'name' => 'Authorization', 'value' => 'Bearer {{token}}']];
        $form = static fn(array $with): array => $with + self::form(['recipe' => $bare, 'username' => '', 'password' => '', 'api_token' => FakeCustomPanel::TOKEN, 'sell_untried' => true]);

        // A wrong address: its connection test passes on the 404, the list's first page does not.
        $response = $this->postJson('/api/admin/servers', $form(['base_url' => self::URL . '/wrong']));
        self::assertSame(422, $response->getStatusCode());
        self::assertStringStartsWith(sprintf(CustomWaiver::FAILED['list'], ''), $this->decode($response)['errors']['sell_untried'][0]);
        self::assertContains('GET /wrong/api/users', $this->panel->calls, 'the list read, as the recipe reads it');

        // The right one: its list's first page is a list of users where the recipe says.
        $created = $this->decode($this->postJson('/api/admin/servers', $form([])));
        self::assertNull($created['server']['unsellable_reason']);
        self::assertNotNull($created['server']['sold_untried']);

        // No list, no test request: nothing could prove the address — refused, asking for the words.
        $noList = $bare;
        unset($noList['requests']['list'], $noList['list']);
        $response = $this->postJson('/api/admin/servers', $form(['recipe' => $noList, 'name' => 'Custom 2']));
        self::assertSame([CustomWaiver::UNPROVEN], $this->decode($response)['errors']['sell_untried']);
        self::assertSame([], self::writes($this->panel->calls), 'reads alone');

        // A recipe built from Remnawave's description (its «کاربر پیدا نشد» a bare 404) where every route answers a 404:
        // refused.
        $built = RecipeBuilder::build(ApiDescription::read((string) file_get_contents(dirname(__DIR__) . '/Fixtures/remnawave-openapi.json')))->recipe ?? self::fail('nothing built');
        self::assertSame(['status' => [404]], $built['errors']['not_found'] ?? null, 'a bare 404, as built');
        $this->panel->calls = [];
        $response = $this->postJson('/api/admin/servers', $form(['recipe' => $built, 'name' => 'Built', 'base_url' => self::URL . '/wrong']));
        self::assertSame(422, $response->getStatusCode());
        self::assertStringStartsWith(sprintf(CustomWaiver::FAILED['list'], ''), $this->decode($response)['errors']['sell_untried'][0]);
        self::assertSame(1, Server::query()->count(), 'the right one alone added');
        self::assertSame([], self::writes($this->panel->calls));
    }

    public function testAServerSoldUntriedSellsForReal(): void
    {
        $server = $this->service(ServerService::class)->create(self::form(['sell_untried' => true]), self::ADMIN_USERNAME);
        $server->forceFill(['serves_subscriptions' => true])->save();
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);

        $order = $this->buy($customer, $plan, $server);

        $subscription = Subscription::query()->findOrFail($order->refresh()->subscription_id);
        self::assertArrayHasKey($subscription->remote_name, $this->panel->users, 'its client made on the panel');
        self::assertSame(self::URL . $this->panel->users[$subscription->remote_name]['subscription_url'], $subscription->subscription_url);
    }

    public function testAServerSoldUntriedStillStopsAtEveryOtherGateAndNoLongerSellsOnceItsChoiceIsDropped(): void
    {
        // Switched off, it is off.
        $id = $this->decode($this->postJson('/api/admin/servers', self::form(['sell_untried' => true])))['server']['id'];
        $off = $this->decode($this->putJson("/api/admin/servers/{$id}", self::form(['password' => '', 'is_active' => false])));
        self::assertSame('سرور غیرفعال است.', $off['server']['unsellable_reason']);
        self::assertNotNull($off['server']['sold_untried']);

        // Its choice dropped (another delivery saved, the bot's way), a purchase paid on it fails and nothing is made.
        $this->putJson("/api/admin/servers/{$id}", array_diff_key(self::form(['password' => '', 'delivery' => 'both', 'is_active' => true]), ['recipe' => true]));
        $server = Server::query()->findOrFail($id);
        self::assertSame(CustomDriver::UNTRIED, $this->service(ServerReadiness::class)->problem($server));
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $this->service(WalletService::class)->credit($customer, $plan->price, 'test');
        $order = $this->service(OrderService::class)->openPurchase($customer, $plan, $server);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
        self::assertSame([OrderStatus::Failed, '0.00'], [$order->refresh()->status, $customer->balance()], 'paid, not delivered: support retries it or gives the money back');
        self::assertSame([], $this->panel->users, 'nothing made on the panel');

        // The credit the checks read is kept as the sync keeps it: a blocked account sells nothing from now on.
        $package = $this->outgoingFake(FakePackagePanel::class);
        $package->blocked = true;
        $created = $this->decode($this->postJson('/api/admin/servers', self::packageForm(['sell_untried' => true])));
        self::assertSame(ServerReadiness::BLOCKED, $created['server']['unsellable_reason']);
        self::assertSame(['available' => '1000000', 'blocked' => true, 'read_at' => now()->toIso8601String()], $created['server']['panel_balance']);
        self::assertNotNull($created['server']['sold_untried'], 'chosen all the same: it sells once paid');
    }

    /**
     * What the connection test of the server `$form` describes fails with, as the servers' own check meets it.
     *
     * @param array<string, mixed> $form
     */
    private function failure(array $form): ProviderException
    {
        $provider = $this->service(ProviderRegistry::class)->forServer($this->service(ServerService::class)->draft($form));
        self::assertInstanceOf(CustomProvider::class, $provider);
        try {
            $provider->testConnection();
        } catch (ProviderException $e) {
            return $e;
        }

        self::fail('the connection test passed');
    }

    /** The refusal of a check `$step` that failed with `$e`. */
    private static function failed(string $step, ProviderException $e): string
    {
        return sprintf(CustomWaiver::FAILED[$step], ProviderErrorPresenter::describe($e));
    }

    /**
     * The calls of `$calls` (FakeCustomPanel's) that write: all but the sign-in and the reads.
     *
     * @param list<string> $calls
     * @return list<string>
     */
    private static function writes(array $calls): array
    {
        return array_values(array_filter($calls, static fn(string $call): bool => !str_starts_with($call, 'GET ') && $call !== 'POST /api/admin/token'));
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
            'driver' => 'custom', 'name' => 'Custom', 'base_url' => self::URL, 'username' => FakeCustomPanel::USERNAME, 'password' => FakeCustomPanel::PASSWORD,
            'recipe' => RecipeTest::marzban(), 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true, 'delivery' => 'subscription',
        ];
    }

    /**
     * The server form of the fixture's package recipe on the fake package panel.
     *
     * @param array<string, mixed> $with
     * @return array<string, mixed>
     */
    private static function packageForm(array $with = []): array
    {
        return $with + [
            'driver' => 'custom', 'name' => 'Packages', 'base_url' => self::URL . FakePackagePanel::BASE, 'api_token' => FakePackagePanel::TOKEN,
            'recipe' => RecipeTest::packagePanel(), 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true, 'delivery' => 'subscription',
        ];
    }
}
