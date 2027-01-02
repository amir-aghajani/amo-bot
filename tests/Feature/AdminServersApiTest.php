<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\CurrentBot;
use App\Modules\Providers\Drivers\ThreeXui\ThreeXuiDriver;
use App\Modules\Providers\Enums\Unsellable;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Models\ServerInbound;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Services\PanelBalances;
use App\Modules\Providers\Services\ServerReadiness;
use App\Modules\Providers\Services\ServerService;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Keyboard\KeyboardLayout;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Texts\PremiumText;
use App\Support\Validation;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;
use Tests\Support\FakeCustomPanel;
use Tests\Support\FakePanel;
use Tests\Unit\Providers\Custom\RecipeTest;

/**
 * The servers API against a fake 3x-ui panel (FakePanel on the outgoing HTTP client): each connector described with the
 * whole server form; adding, editing and probing a server (each question to a good connection asked on its own, and what
 * the server it tested can do — a Hiddify, Guard or custom panel's answered in their own shapes); a check
 * that keeps what it could not learn; the inbound copy kept in step; why a server is not sold; and a delete refused while
 * services are on it.
 */
final class AdminServersApiTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
    }

    public function testTheConnectorsAreDescribedWithAServersFormOnEach(): void
    {
        $data = $this->decode($this->get('/api/admin/servers/drivers'));

        self::assertSame(['3x-ui', 'pasarguard', 'hmpanel', 'marzban', 'rebecca', 'remnawave', 'nxpanel', 'hiddify', 's-ui', 'guard', 'zagros', 'f-ui', 'w-ui', 'vpn-ui', 'marzneshin', 'eylandoo', 'wgdashboard', 'wg-easy', 'x-panel', 'ibsng', 'custom'], array_column($data['drivers'], 'key'), 'in the order they are registered');
        $driver = $data['drivers'][0];
        self::assertSame(['key' => '3x-ui', 'label' => '3X-UI'], ['key' => $driver['key'], 'label' => $driver['label']]);
        self::assertSame(['mark' => '3X', 'vendor' => 'MHSanaei', 'docs_url' => 'https://github.com/MHSanaei/3x-ui', 'inbounds' => true, 'link_rotation' => true, 'configs' => true, 'no_links' => (new ThreeXuiDriver())->capabilities()->noLinks], $driver['traits'], 'what the picker draws it by, what its panels can do, and what to do when one serves no links');
        self::assertNotEmpty(array_filter($driver['notes'], static fn(string $note): bool => str_contains($note, 'نسخه 3')), 'the versions it needs');
        self::assertSame(
            ['name', 'emoji_id', 'base_url', 'auth_mode', 'api_token', 'username', 'password', 'totp_secret', 'verify_tls', 'timeout', 'subscription_url', 'proxy_enabled', 'proxy_host', 'proxy_port', 'proxy_username', 'proxy_password', 'delivery', 'link_configs', 'capacity', 'notes', 'is_active', 'button_style', 'button_row'],
            array_column($driver['fields'], 'name'),
            'the server\'s name, the connector\'s connection, the server\'s own columns, its button in the bot',
        );
        self::assertSame(
            ['verify_tls', 'timeout', 'subscription_url', 'proxy_enabled', 'proxy_host', 'proxy_port', 'proxy_username', 'proxy_password', 'delivery', 'link_configs', 'capacity', 'notes', 'is_active', 'button_style', 'button_row'],
            array_column(array_filter($driver['fields'], static fn(array $field): bool => $field['advanced']), 'name'),
            'under «تنظیمات پیشرفته»',
        );
    }

    public function testItsLocationButtonInTheBotHasAColourAndARowWidth(): void
    {
        $this->panelHttp()->healthyPanel();

        $server = $this->decode($this->postJson('/api/admin/servers', ['button_style' => 'danger', 'button_row' => '2'] + self::tokenForm()))['server'];
        self::assertSame(['danger', '2'], [$server['form']['button_style'], $server['form']['button_row']]);
        $kept = Server::query()->findOrFail($server['id']);
        self::assertSame(['danger', 2], [$kept->buttonStyle(), $kept->buttonRow()]);

        $refused = $this->unchecked()->postJson('/api/admin/servers', ['button_style' => 'purple', 'button_row' => '4'] + self::tokenForm());
        self::assertSame(
            ['button_style' => [KeyboardLayout::STYLE_REFUSED], 'button_row' => [KeyboardLayout::ROW_REFUSED]],
            $this->decode($refused)['errors'] ?? null,
            'in the words a plan\'s button is refused with',
        );
    }

    public function testItsNamesLeadingEmojiMayBePremiumInTheBot(): void
    {
        $this->panelHttp()->healthyPanel();

        $server = $this->decode($this->postJson('/api/admin/servers', ['name' => '🇩🇪 آلمان', 'emoji_id' => '5368324170671202286'] + self::tokenForm()))['server'];
        self::assertSame(['🇩🇪 آلمان', '5368324170671202286'], [$server['name'], $server['form']['emoji_id']], 'the name plain, its premium emoji beside it');
        self::assertSame('5368324170671202286', Server::query()->findOrFail($server['id'])->emojiId());

        $refused = $this->postJson('/api/admin/servers', ['name' => 'آلمان', 'emoji_id' => '42'] + self::tokenForm());
        self::assertSame(['emoji_id' => [PremiumText::NO_EMOJI]], $this->decode($refused)['errors'] ?? null);
        $refused = $this->postJson('/api/admin/servers', ['name' => '🇩🇪 آلمان', 'emoji_id' => 'flag'] + self::tokenForm());
        self::assertSame(['emoji_id' => [PremiumText::ID_REFUSED]], $this->decode($refused)['errors'] ?? null);
        $refused = $this->postJson('/api/admin/servers', ['name' => '<tg-emoji emoji-id="42">🇩🇪</tg-emoji> آلمان'] + self::tokenForm());
        self::assertSame(['name' => [PremiumText::TAG_IN_NAME]], $this->decode($refused)['errors'] ?? null);

        $data = $this->decode($this->putJson("/api/admin/servers/{$server['id']}", ['name' => '🇩🇪 آلمان', 'emoji_id' => ''] + self::tokenForm()));
        self::assertSame('', $data['server']['form']['emoji_id'], 'blank: none');
        self::assertNull(Server::query()->findOrFail($server['id'])->emojiId());
    }

    public function testAServersFormReportsEveryRefusalAtOnce(): void
    {
        $response = $this->postJson('/api/admin/servers', ['name' => '', 'base_url' => 'panel.example', 'capacity' => '۲۰۰ گیگ', 'timeout' => 1, 'api_token' => ''] + self::tokenForm());
        $data = $this->decode($response);

        self::assertSame(422, $response->getStatusCode());
        self::assertEqualsCanonicalizing(['name', 'capacity', 'base_url', 'api_token', 'timeout'], array_keys($data['errors']), 'the server\'s own columns and its connection, in one answer');
        self::assertSame(0, Server::query()->count());

        $max = (int) (new \ReflectionClassConstant(ServerService::class, 'NAME_MAX'))->getValue();
        $response = $this->postJson('/api/admin/servers', ['name' => str_repeat('س', $max + 1)] + self::tokenForm());
        self::assertSame([Validation::tooLong('نام سرور', $max)], $this->decode($response)['errors']['name']);

        $response = $this->postJson('/api/admin/servers', ['base_url' => 'https://host:2053/base/panel/', 'auth_mode' => 'password', 'username' => 'admin'] + self::tokenForm());
        $data = $this->decode($response);
        self::assertEqualsCanonicalizing(['base_url', 'password'], array_keys($data['errors']), '/panel must be stripped by the admin, and a password way in has its password');
    }

    /** The server calls the address the owner types: http or https alone, no login in it, and nothing asked before it passes. */
    public function testAnAddressThatIsNoPanelsIsRefusedBeforeAnythingIsCalled(): void
    {
        foreach (['file:///etc/passwd', 'ftp://panel.example', 'gopher://panel.example:6379/_INFO', 'javascript:alert(1)', '//panel.example', 'https://admin:pw@panel.example', 'https://', "https://panel.example\r\nX-Evil: 1", 'https://panel.example/?next=http://169.254.169.254/', 'https://panel.example/#/login'] as $address) {
            foreach (['/api/admin/servers', '/api/admin/servers/test'] as $door) {
                $refused = $this->postJson($door, ['base_url' => $address] + self::tokenForm());
                self::assertSame([422, ['base_url']], [$refused->getStatusCode(), array_keys($this->decode($refused)['errors'] ?? [])], "{$door} «{$address}»: {$refused->getBody()}");
            }
        }
        self::assertSame([[], 0], [$this->panelHttp()->calls(), Server::query()->count()]);
    }

    public function testAServerIsOnAConnectorThisInstallationHasAndStaysOnIt(): void
    {
        // A connector none of the requests' shapes names: a request no panel sends.
        $response = $this->unchecked()->postJson('/api/admin/servers', ['driver' => 'nopanel', 'name' => 'x', 'base_url' => 'https://x.example']);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['driver'], array_keys($this->decode($response)['errors']));
        self::assertSame(['driver'], array_keys($this->decode($this->unchecked()->postJson('/api/admin/servers/test', ['driver' => 'nopanel', 'name' => 'x', 'base_url' => 'https://x.example']))['errors']), 'nor is one probed');

        $server = $this->panelServer();
        $pasarguard = ['driver' => 'pasarguard', 'api_token' => 'pg_key_6f1c2a3b-4d5e-4f60-8a1b-2c3d4e5f6a7b'] + self::tokenForm();
        $response = $this->putJson("/api/admin/servers/{$server->id}", $pasarguard);
        self::assertSame(['driver'], array_keys($this->decode($response)['errors']), 'a server\'s connector does not change');
        self::assertSame(['driver'], array_keys($this->decode($this->postJson('/api/admin/servers/test', ['id' => $server->id] + $pasarguard))['errors']));
        self::assertSame('3x-ui', $server->refresh()->driver);
    }

    public function testCapacityTakesPersianDigitsAndBlankMeansUnlimited(): void
    {
        $this->panelHttp()->healthyPanel();
        $data = $this->decode($this->postJson('/api/admin/servers', self::tokenForm() + ['capacity' => '۲۰۰']));
        self::assertSame(200, $data['server']['capacity']);

        $data = $this->decode($this->putJson("/api/admin/servers/{$data['server']['id']}", self::tokenForm() + ['capacity' => '']));
        self::assertNull($data['server']['capacity']);
        self::assertSame('', $data['server']['form']['capacity'], 'no limit, as the form holds it');

        $data = $this->decode($this->putJson("/api/admin/servers/{$data['server']['id']}", self::tokenForm() + ['capacity' => 0]));
        self::assertSame(0, $data['server']['capacity'], 'zero is a full server, not "unlimited"');
    }

    /**
     * «کانفیگ‌های داخل لینک»: on for a new server; a form sent without it (one made before it) keeps what the server
     * holds; switched off, it stays off through another delivery that hides it and back; anything but a switch refused.
     */
    public function testTheConfigsInsideTheLinkOptionKeepsWhatTheOwnerChose(): void
    {
        $this->panelHttp()->healthyPanel();
        $id = $this->decode($this->postJson('/api/admin/servers', self::tokenForm()))['server']['id'];
        $kept = static fn(): mixed => Server::query()->findOrFail($id)->meta['link_configs'] ?? null;
        self::assertTrue($kept(), 'on for a new server');

        $this->putJson("/api/admin/servers/{$id}", self::tokenForm() + ['link_configs' => false]);
        self::assertFalse($kept());
        self::assertSame(200, $this->putJson("/api/admin/servers/{$id}", self::tokenForm())->getStatusCode());
        self::assertFalse($kept(), 'left out: what the server holds, never the default');

        $this->putJson("/api/admin/servers/{$id}", self::tokenForm() + ['delivery' => 'configs']);
        self::assertFalse($kept(), 'another delivery hides it: still off');
        $data = $this->decode($this->putJson("/api/admin/servers/{$id}", self::tokenForm() + ['delivery' => 'subscription']));
        self::assertFalse($kept(), 'the link handed again: still off, as the owner left it');
        self::assertFalse($data['server']['form']['link_configs']);

        $this->assertRefusedUnder('link_configs', Validation::NOT_A_SWITCH, $this->unchecked()->putJson("/api/admin/servers/{$id}", self::tokenForm() + ['link_configs' => 'perhaps']));
    }

    /**
     * A connector that never gives config links (VPN-UI's) refuses a delivery that hands them, as the form is saved: such
     * a server could deliver nothing. One whose configs depend on the server (Hiddify's) is not judged by its draft.
     */
    public function testConfigsAreDeliveredOnlyOnAConnectorThatCanGiveThem(): void
    {
        $vpnUi = ['driver' => 'vpn-ui', 'name' => 'VU', 'base_url' => 'https://vu.example:2083/aX9k2m', 'auth_mode' => 'password', 'username' => 'root', 'password' => 'pw', 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
        foreach (['configs', 'both'] as $delivery) {
            $response = $this->postJson('/api/admin/servers', ['delivery' => $delivery] + $vpnUi);

            self::assertSame(422, $response->getStatusCode(), $delivery);
            self::assertSame([ServerReadiness::NO_CONFIGS], $this->decode($response)['errors']['delivery'] ?? null, $delivery);
        }
        self::assertSame(0, Server::query()->count(), 'refused before anything is saved or asked of the panel');

        $hiddify = ['driver' => 'hiddify', 'name' => 'HD', 'base_url' => 'https://hd.example/AdminPath', 'auth_mode' => 'token', 'api_token' => '3f1c2b4a-5d6e-4f70-8a9b-0c1d2e3f4a5b', 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true, 'delivery' => 'configs'];
        self::assertArrayNotHasKey('delivery', $this->decode($this->postJson('/api/admin/servers', $hiddify))['errors'] ?? [], 'what a Hiddify server gives is learned from its panel');
    }

    public function testUnsavedCredentialsCanBeProbedAndTheProbeCarriesNoClientSecrets(): void
    {
        $this->panelHttp()->healthyPanel();

        $response = $this->postJson('/api/admin/servers/test', self::tokenForm());
        $probe = $this->decode($response)['probe'];

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($probe['ok']);
        self::assertSame('running', $probe['status']['core_state']);
        self::assertSame('Xray', $probe['status']['core_name']);
        self::assertCount(2, $probe['inbounds']);
        self::assertSame(['remote_key' => '1', 'tag' => 'in-443', 'protocol' => 'vless', 'port' => 443, 'remark' => 'VLESS', 'enabled' => true, 'network' => 'tcp', 'security' => 'reality', 'client_count' => 1, 'package' => null], $probe['inbounds'][0]);
        self::assertStringNotContainsString('secret-uuid', (string) $response->getBody(), 'the panel\'s client settings never reach the browser');
        self::assertTrue($probe['serves_subscriptions']);
        self::assertTrue($probe['subscription_probed']);
        self::assertSame($this->service(ProviderRegistry::class)->capabilities('3x-ui')->traits(), $probe['capabilities'], 'what its panel can do: the connector\'s');
        self::assertSame(0, Server::query()->count(), 'a probe must not persist anything');
        self::assertSame('Bearer tok-1', $this->panelHttp()->request(0)->getHeaderLine('Authorization'));
    }

    public function testAProbeSaysWhatTheServerItTestedCanDoWithWhatItLearnedOfItsLinks(): void
    {
        $hiddify = ['driver' => 'hiddify', 'name' => 'HD', 'base_url' => 'https://hd.example/Ad7Pq2Lm9Xc', 'auth_mode' => 'token', 'api_token' => '6F1C2A3B-4D5E-4F60-8A1B-2C3D4E5F6A7B', 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true, 'delivery' => 'configs'];
        $answers = static fn(string $mode, array $users): array => [
            self::answer(['name' => 'Owner', 'uuid' => '6f1c2a3b-4d5e-4f60-8a1b-2c3d4e5f6a7b', 'mode' => $mode]), // the connection test
            self::answer(['version' => '14.2.0']),
            self::answer(['stats' => ['system' => ['cpu_percent' => 6.25, 'num_cpus' => 4, 'ram_used' => 1.0, 'ram_total' => 4.0, 'disk_used' => 8.0, 'disk_total' => 40.0, 'total_connections' => 12], 'top5' => []], 'usage_history' => []]),
            self::answer(['users' => [], 'me_uuid' => '6f1c2a3b-4d5e-4f60-8a1b-2c3d4e5f6a7b'] + $users),
        ];

        // A Hiddify panel that tells where its links start: its configs are read under there — the draft knew none of it.
        $this->panelHttp()->raw(...$answers('super_admin', ['link_domains' => [['domain' => 'hd.example', 'label' => 'hd.example', 'kind' => 'current', 'base' => 'https://hd.example/Us3rP4th/']]]));
        $probe = $this->decode($this->postJson('/api/admin/servers/test', $hiddify))['probe'];
        self::assertSame([true, true], [$probe['serves_subscriptions'], $probe['capabilities']['configs']]);

        // One that tells none (an admin, not its super admin): no configs either, so no way round its missing links.
        $this->panelHttp()->raw(...$answers('admin', []));
        $probe = $this->decode($this->postJson('/api/admin/servers/test', $hiddify))['probe'];
        self::assertSame([false, false], [$probe['serves_subscriptions'], $probe['capabilities']['configs']]);
        self::assertSame(0, Server::query()->count());

        // Guard's link is renewed by its key alone: no «تغییر لینک» on a server handing configs — said as the form holds
        // it, whatever the connection did.
        $guard = ['driver' => 'guard', 'name' => 'GD', 'base_url' => 'https://guard.example', 'auth_mode' => 'token', 'api_token' => 'gk_3f9a1c7e2b8d6a3f5e0c9b7a1d2e4f6a', 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
        foreach (['configs' => false, 'subscription' => true] as $delivery => $rotation) {
            $this->panelHttp()->raw(new Response(401, ['Content-Type' => 'text/plain; charset=utf-8'], 'Invalid or expired credentials'));
            $probe = $this->decode($this->postJson('/api/admin/servers/test', ['delivery' => $delivery] + $guard))['probe'];
            self::assertSame([false, $rotation], [$probe['ok'], $probe['capabilities']['link_rotation']], $delivery);
        }
    }

    public function testAProbeOfACustomPanelSaysWhetherItsDraftsRecipeReadsConfigs(): void
    {
        $this->outgoingFake(FakeCustomPanel::class);
        $form = static fn(array $recipe): array => [
            'driver' => 'custom', 'name' => 'Custom', 'base_url' => 'https://panel.example', 'username' => FakeCustomPanel::USERNAME, 'password' => FakeCustomPanel::PASSWORD,
            'recipe' => $recipe, 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true, 'delivery' => 'configs',
        ];
        $reads = RecipeTest::marzban();
        $readsNone = $reads;
        unset($readsNone['user']['configs']);

        $probe = $this->decode($this->postJson('/api/admin/servers/test', $form($reads)))['probe'];
        self::assertSame([true, true], [$probe['ok'], $probe['capabilities']['configs']], 'the recipe reads a user\'s configs');
        $probe = $this->decode($this->postJson('/api/admin/servers/test', $form($readsNone)))['probe'];
        self::assertSame([true, false], [$probe['ok'], $probe['capabilities']['configs']], 'nor configs where it reads none: the draft\'s own recipe, not the connector\'s best');
    }

    public function testCreatingAServerStoresEncryptedSecretsAndRunsAFirstCheck(): void
    {
        $this->panelHttp()->healthyPanel();

        $response = $this->postJson('/api/admin/servers', ['capacity' => 250, 'verify_tls' => false, 'notes' => 'Hetzner'] + self::tokenForm());
        $data = $this->decode($response);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('DE-1', $data['server']['name']);
        self::assertSame([
            'name' => 'DE-1',
            'emoji_id' => '',
            'base_url' => 'https://panel.example:2053/base',
            'auth_mode' => 'token',
            'api_token' => ['set' => true, 'hint' => '••••••••'],
            'username' => '',
            'password' => ['set' => false, 'hint' => ''],
            'totp_secret' => ['set' => false, 'hint' => ''],
            'verify_tls' => false,
            'timeout' => 30,
            'subscription_url' => '',
            'proxy_enabled' => false,
            'proxy_host' => '',
            'proxy_port' => 1080,
            'proxy_username' => '',
            'proxy_password' => ['set' => false, 'hint' => ''],
            'delivery' => 'subscription',
            'link_configs' => true,
            'capacity' => 250,
            'notes' => 'Hetzner',
            'is_active' => true,
            'button_style' => '',
            'button_row' => '1',
        ], $data['server']['form'], 'its form as kept: no secret, only whether one is kept');
        self::assertArrayNotHasKey('api_token', $data['server']);
        self::assertSame(250, $data['server']['capacity']);
        self::assertSame('Hetzner', $data['server']['notes']);
        self::assertNotNull($data['server']['last_checked_at']);
        self::assertNull($data['server']['last_error']);
        self::assertTrue($data['probe']['ok']);
        self::assertSame(['inbounds' => 2, 'selectable_inbounds' => 0, 'active_subscriptions' => 0, 'shop_active_subscriptions' => 0], $data['server']['counts']);
        self::assertTrue($data['server']['serves_subscriptions'], 'the check remembers whether the panel serves subscriptions');

        $server = Server::query()->findOrFail($data['server']['id']);
        self::assertSame('tok-1', $server->api_token, 'decrypted transparently by the cast');
        self::assertNotSame('tok-1', $server->getRawOriginal('api_token'), 'stored encrypted');
        self::assertSame(['verify_tls' => false, 'timeout' => 30, 'delivery' => 'subscription', 'link_configs' => true, 'button_row' => '1'], $server->meta);
        self::assertSame(1, $server->sort);
        $inbounds = $server->inbounds()->oldest('id')->get();
        self::assertSame(['1', '2'], $inbounds->pluck('remote_key')->all());
        self::assertSame(['reality', 'tls'], $inbounds->pluck('security')->all());
        self::assertSame([1, 0], $inbounds->pluck('client_count')->all());
    }

    public function testAPanelWithoutASubscriptionServerIsRememberedAsUnsellable(): void
    {
        $this->panelHttp()->healthyPanel(subscriptions: false);

        $data = $this->decode($this->postJson('/api/admin/servers', self::tokenForm()));

        self::assertTrue($data['probe']['ok']);
        self::assertFalse($data['probe']['serves_subscriptions']);
        self::assertFalse($data['server']['serves_subscriptions']);

        // Turned on since, and checked again: sellable.
        $this->panelHttp()->healthyPanel();
        $checked = $this->decode($this->postJson("/api/admin/servers/{$data['server']['id']}/test"));
        self::assertTrue($checked['server']['serves_subscriptions']);

        // A check that could not reach the panel does not forget what it knew.
        $this->panelHttp()->fail('unauthorized', 401);
        $failed = $this->decode($this->postJson("/api/admin/servers/{$data['server']['id']}/test"));
        self::assertNotNull($failed['server']['last_error']);
        self::assertFalse($failed['probe']['subscription_probed']);
        self::assertTrue($failed['server']['serves_subscriptions'], 'unchanged: the question was not asked');
    }

    public function testANewServerIsNotSellableUntilItsFirstSuccessfulCheck(): void
    {
        $this->panelHttp()->fail('unauthorized', 401);

        $data = $this->decode($this->postJson('/api/admin/servers', self::tokenForm()));

        self::assertNull($data['server']['serves_subscriptions'], 'never asked');
        self::assertFalse(Server::query()->findOrFail($data['server']['id'])->servesSubscriptions());
    }

    public function testFailedCheckIsRecordedInPersianWithTheDriversHint(): void
    {
        $this->panelHttp()->fail('unauthorized', 401);

        $data = $this->decode($this->postJson('/api/admin/servers', self::tokenForm()));

        self::assertFalse($data['probe']['ok']);
        self::assertStringContainsString('توکن', $data['probe']['error']);
        self::assertStringContainsString('Settings → Security → API Token', $data['probe']['error'], 'where on a 3x-ui panel the token is made');
        self::assertStringContainsString('توکن', $data['server']['last_error']);
        self::assertSame(0, $data['server']['counts']['inbounds']);
    }

    public function testEditingKeepsSecretsUnlessReplaced(): void
    {
        $server = $this->panelServer(overrides: ['meta' => ['verify_tls' => true, 'timeout' => 30]]);

        $data = $this->decode($this->putJson("/api/admin/servers/{$server->id}", ['name' => 'DE-1 (Falkenstein)', 'base_url' => 'https://de-1.example:2053/other-base', 'api_token' => ''] + self::tokenForm()));
        self::assertSame('DE-1 (Falkenstein)', $data['server']['name']);
        self::assertSame('tok-1', $server->refresh()->api_token, 'a blank token keeps the stored one while the panel stays on its host');

        // Moved to another host, the stored token is never sent there: it is typed again.
        $moved = ['base_url' => 'https://elsewhere.example:2053/base', 'api_token' => ''] + self::tokenForm();
        $response = $this->putJson("/api/admin/servers/{$server->id}", $moved);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['api_token'], array_keys($this->decode($response)['errors']));
        self::assertSame('https://de-1.example:2053/other-base', $server->refresh()->base_url, 'nothing changed');
        $response = $this->postJson('/api/admin/servers/test', ['id' => $server->id] + $moved);
        self::assertSame(422, $response->getStatusCode(), 'nor does a probe of the edited form send it');
        self::assertSame([], $this->panelHttp()->calls());

        $login = ['base_url' => 'https://de-1.example:2053/other-base', 'auth_mode' => 'password', 'username' => 'admin', 'password' => 'pw', 'totp_secret' => 'jbsw y3dp ehpk 3pxp', 'is_active' => false] + self::tokenForm();
        $data = $this->decode($this->putJson("/api/admin/servers/{$server->id}", $login));
        $form = $data['server']['form'];
        self::assertSame(['password', 'admin'], [$form['auth_mode'], $form['username']]);
        self::assertSame([false, true, true], [$form['api_token']['set'], $form['password']['set'], $form['totp_secret']['set']]);
        self::assertFalse($data['server']['is_active']);
        $server->refresh();
        self::assertNull($server->api_token, 'switching the way in drops the other credential');
        self::assertSame('pw', $server->password);
        self::assertSame('JBSWY3DPEHPK3PXP', $server->totp_secret, 'as an authenticator shows it, kept in one form');

        // The panel's two-factor login switched off: its secret cleared, the login kept.
        $this->putJson("/api/admin/servers/{$server->id}", ['password' => '', 'totp_secret' => '', 'clear_totp_secret' => true] + $login);
        self::assertSame(['pw', null], [$server->refresh()->password, $server->totp_secret]);

        // A token again: the login's secrets go.
        $this->putJson("/api/admin/servers/{$server->id}", ['api_token' => 'tok-2'] + self::tokenForm());
        self::assertSame(['tok-2', null, null], [$server->refresh()->api_token, $server->username, $server->password]);
    }

    public function testAServersFormIsItsDescribedFieldsAsTheServerKeepsThem(): void
    {
        $server = $this->panelServer(overrides: ['api_token' => null, 'username' => 'admin', 'password' => 'pw', 'meta' => ['verify_tls' => false, 'timeout' => 45, 'subscription_url' => 'https://sub.example.com/s']]);
        $this->panelServer('Gone', ['driver' => 'nopanel']);

        $fields = array_column(array_column($this->decode($this->get('/api/admin/servers/drivers'))['drivers'], null, 'key')['3x-ui']['fields'], 'name');
        $servers = array_column($this->decode($this->get('/api/admin/servers'))['servers'], 'form', 'name');

        self::assertSame($fields, array_keys((array) $servers['DE-1']), 'its connector\'s fields, nothing else');
        self::assertSame(['password', 'admin', false, 45, 'https://sub.example.com/s'], [$servers['DE-1']['auth_mode'], $servers['DE-1']['username'], $servers['DE-1']['verify_tls'], $servers['DE-1']['timeout'], $servers['DE-1']['subscription_url']]);
        self::assertSame(['set' => true, 'hint' => '••••••••'], $servers['DE-1']['password'], 'a password\'s hint gives none of it away');
        self::assertNull($servers['Gone'], 'a connector this installation has not: nothing of its form to show');
        self::assertSame($servers['DE-1'], $this->decode($this->get("/api/admin/servers/{$server->id}"))['server']['form']);
    }

    public function testInboundsCanBeSyncedAndMarkedSelectable(): void
    {
        $server = $this->panelServer();
        $this->inbound($server, '9', ['tag' => 'old', 'protocol' => 'vmess', 'port' => 80]);

        $this->panelHttp()->ok(FakePanel::inboundList());
        $data = $this->decode($this->postJson("/api/admin/servers/{$server->id}/inbounds/sync"));

        self::assertSame(['9', '1', '2'], array_column($data['inbounds'], 'remote_key'), 'in the order they were first seen');
        self::assertNotNull($data['server']['last_checked_at'], 'a sync is a check');
        self::assertNull($data['server']['last_error']);
        $gone = ServerInbound::query()->where('server_id', $server->id)->where('remote_key', '9')->firstOrFail();
        self::assertFalse($gone->enabled, 'inbounds that vanished from the panel are disabled, not deleted');
        self::assertTrue($gone->is_selectable, 'what the owner chose stays, for when it comes back');
        self::assertSame([], $server->sellableInbounds()->pluck('remote_key')->all(), 'but nothing disabled is sold');

        $vless = ServerInbound::query()->where('server_id', $server->id)->where('remote_key', '1')->firstOrFail();
        $data = $this->decode($this->patchJson("/api/admin/servers/{$server->id}/inbounds/{$vless->id}", ['is_selectable' => true]));
        self::assertTrue($vless->refresh()->is_selectable);
        self::assertSame(['1'], array_values(array_column(array_filter($data['inbounds'], static fn(array $row): bool => $row['is_selectable'] && $row['enabled']), 'remote_key')), 'for sale: the one opted in that the panel has');

        $response = $this->patchJson("/api/admin/servers/{$server->id}/inbounds/{$gone->id}", ['is_selectable' => true]);
        self::assertSame(422, $response->getStatusCode());
        self::assertArrayHasKey('is_selectable', $this->decode($response)['errors']);
    }

    public function testAnInboundThatComesBackIsSoldAgainAsTheOwnerHadIt(): void
    {
        $server = $this->panelServer();
        $this->inbound($server, '1');

        $this->panelHttp()->ok([]);
        $this->postJson("/api/admin/servers/{$server->id}/inbounds/sync");
        self::assertSame([], $server->sellableInbounds()->pluck('remote_key')->all(), 'a panel with none really has none');

        $this->panelHttp()->ok(FakePanel::inboundList());
        $this->postJson("/api/admin/servers/{$server->id}/inbounds/sync");
        self::assertSame(['1'], $server->sellableInbounds()->pluck('remote_key')->all());
    }

    public function testAProbeLosesOnlyTheAnswersItsFlakyEndpointsCouldNotGive(): void
    {
        $server = $this->panelServer(overrides: ['serves_subscriptions' => true]);
        $this->panelHttp()->ok([]);                       // the connection test
        $this->panelHttp()->fail('database is locked', 500); // the status
        $this->panelHttp()->ok(FakePanel::inboundList());
        $this->panelHttp()->fail('database is locked', 500); // the settings: whether it serves subscription links

        $data = $this->decode($this->postJson("/api/admin/servers/{$server->id}/test"));

        self::assertTrue($data['probe']['ok'], 'the panel answered');
        self::assertNull($data['probe']['status']);
        self::assertSame(['1', '2'], array_column((array) $data['probe']['inbounds'], 'remote_key'), 'the question that worked kept its answer');
        self::assertSame([null, false], [$data['probe']['serves_subscriptions'], $data['probe']['subscription_probed']]);
        self::assertTrue($data['server']['serves_subscriptions'], 'what the check could not ask, it does not forget');
        self::assertNull($data['server']['last_error']);
    }

    public function testAFailedCheckIsKeptOnOneLineAndShownAsTheDiagnosisAndItsDetailApart(): void
    {
        $server = $this->panelServer();
        $curl = 'cURL error 7: Failed to connect to de-1.example port 2053 after 3 ms: Connection refused (see https://curl.se/libcurl/c/libcurl-errors.html)';
        $this->panelHttp()->refuse(new ConnectException($curl, new Request('GET', 'x')));

        $data = $this->decode($this->postJson("/api/admin/servers/{$server->id}/test"));

        self::assertSame([$data['probe']['error'], $data['probe']['error_detail']], [$data['server']['last_error'], $data['server']['last_error_detail']], "the server's last error, as the check found it");
        self::assertStringNotContainsString('cURL', (string) $data['server']['last_error'], 'the diagnosis is Persian alone');
        self::assertStringContainsString('Connection refused', (string) $data['server']['last_error_detail']);
        self::assertSame("{$data['server']['last_error']} ({$data['server']['last_error_detail']})", $server->refresh()->last_error, 'kept on one line, as the reports and the tasks read it');

        $server->forceFill(['last_error' => 'پنل جواب نداد.'])->save();
        $shown = $this->decode($this->get("/api/admin/servers/{$server->id}"))['server'];
        self::assertSame(['پنل جواب نداد.', null], [$shown['last_error'], $shown['last_error_detail']], 'no detail: none to show');
    }

    /**
     * A page in front of a panel that prints the request it got — its credential too —, a refusal that repeats the token,
     * a redirect with it in the address: said to the owner without it, in the answer, on the row and in the report group.
     */
    public function testAPanelsWordsNeverCarryItsOwnSecretBack(): void
    {
        $this->telegram();
        $this->reportGroup();
        $server = $this->panelServer(overrides: ['api_token' => 'tok-very-secret', 'last_checked_at' => Carbon::now()->subHour()]);
        $told = [];
        foreach ([
            new Response(500, ['Content-Type' => 'text/html'], '<pre>GET /panel/api Authorization: Bearer tok-very-secret</pre>'),
            new Response(200, ['Content-Type' => 'application/json'], '{"success":false,"msg":"bad token tok-very-secret"}'),
            new Response(302, ['Location' => 'https://de-1.example/login?token=tok-very-secret']),
        ] as $said) {
            $this->panelHttp()->raw($said);
            $answer = $this->postJson("/api/admin/servers/{$server->id}/test");
            self::assertFalse($this->decode($answer)['probe']['ok']);
            $told[] = (string) $answer->getBody();
            $told[] = (string) $server->refresh()->last_error;
        }
        $told = implode("\n", [...$told, ...ReportMessage::query()->pluck('text')->all()]);
        self::assertStringNotContainsString('tok-very-secret', $told, 'a panel\'s words never carry the server\'s own token to the answer, the row or the report group');

        self::assertStringContainsString('Authorization: Bearer', $told, 'the rest of its words stay');
    }

    public function testTheOwnersCheckAsksAPanelTheShopLeavesAloneAWhile(): void
    {
        // Its last contact failed a minute ago: the tasks and the customers' screens leave it alone for now.
        $server = $this->panelServer(overrides: ['last_error' => 'پنل جواب نداد (تایم‌اوت).', 'last_checked_at' => Carbon::now()->subMinute()]);
        self::assertTrue($server->isBackingOff());
        $this->panelHttp()->healthyPanel();

        $data = $this->decode($this->postJson("/api/admin/servers/{$server->id}/test"));

        self::assertTrue($data['probe']['ok'], 'the owner asked: the panel is asked');
        self::assertNull($data['server']['last_error']);
        self::assertFalse($server->refresh()->isBackingOff());
    }

    public function testEachServerSaysWhyCustomersAreNotSoldOnIt(): void
    {
        $this->panelServer('Ready', ['serves_subscriptions' => true]);
        $this->panelServer('Unchecked');
        $this->panelServer('NoLinks', ['serves_subscriptions' => false]);
        $this->panelServer('Off', ['serves_subscriptions' => true, 'is_active' => false]);
        $this->panelServer('Full', ['serves_subscriptions' => true, 'capacity' => 0]);
        $this->panelServer('Gone', ['serves_subscriptions' => true, 'driver' => 'nopanel']);
        $this->panelServer('HiddifyNoLinks', ['serves_subscriptions' => false, 'driver' => 'hiddify', 'base_url' => 'https://hd.example/AdminPath']);
        $this->panelServer('MarzbanNoLinks', ['serves_subscriptions' => false, 'driver' => 'marzban', 'base_url' => 'https://mz.example:8000']);

        $this->panelServer('NoCredentials', ['serves_subscriptions' => true, 'meta' => ['delivery' => 'credentials']]);
        $this->panelServer('Blocked', ['serves_subscriptions' => true, 'meta' => [PanelBalances::META => ['available' => '0', 'blocked' => true, 'read_at' => '2026-12-01T00:00:00+00:00']]]);
        $this->panelServer('Frozen', ['serves_subscriptions' => true])->forceFill(['frozen_at' => Carbon::now()])->save();
        $this->panelServer('Closed', ['serves_subscriptions' => true])->forceFill(['sales_closed_at' => Carbon::now()])->save();

        $servers = $this->decode($this->get('/api/admin/servers'))['servers'];
        $reasons = array_column($servers, 'unsellable_reason', 'name');
        self::assertEquals([
            'Ready' => null, 'Unchecked' => 'unchecked', 'NoLinks' => 'no_links', 'HiddifyNoLinks' => 'no_links', 'MarzbanNoLinks' => 'no_links', 'Off' => 'switched_off',
            'Full' => 'full', 'Gone' => 'no_connector', 'NoCredentials' => 'no_credentials', 'Blocked' => 'blocked', 'Frozen' => 'frozen', 'Closed' => 'sales_closed',
        ], array_column($servers, 'unsellable_code', 'name'), 'what a screen tells the reasons apart by');
        $untried = $this->service(ServerReadiness::class)->verdict(new Server(['name' => 'Untried', 'driver' => 'custom', 'is_active' => true]));
        self::assertSame(Unsellable::Connector, $untried[0] ?? null, 'the connector\'s own word: a «پنل سفارشی» with nothing tried');
        self::assertEqualsCanonicalizing(array_column(Unsellable::cases(), 'value'), ['connector', 'no_configs', ...array_values(array_unique(array_filter(array_column($servers, 'unsellable_code'))))], 'every one of them, but the one no connector here has any more (ConfigDeliveryTest)');
        foreach ($servers as $server) {
            self::assertSame($server['unsellable_reason'] === null, $server['unsellable_code'] === null, $server['name']);
            self::assertSame($server['name'] === 'Closed' ? null : $server['unsellable_reason'], $server['move_refusal'], "{$server['name']}: a service may be moved to a server closed to new purchases alone");
        }

        self::assertNull($reasons['Ready']);
        self::assertStringContainsString('بررسی نشده', (string) $reasons['Unchecked'], 'never checked: not known to serve links');
        // What to do is the connector's own: 3x-ui's subscription service switched on, Hiddify's «آدرس اشتراک» filled in.
        self::assertSame('سرور لینک اشتراک نمی‌دهد؛ ' . (new ThreeXuiDriver())->capabilities()->noLinks . ' به جای آن می‌توانید «تحویل سرویس» سرور را «کانفیگ» کنید.', $reasons['NoLinks'], 'and 3x-ui gives configs: a way round it');
        self::assertSame('سرور لینک اشتراک نمی‌دهد؛ ' . $this->service(ProviderRegistry::class)->capabilities('hiddify')->noLinks, $reasons['HiddifyNoLinks']);
        self::assertSame('سرور لینک اشتراک نمی‌دهد؛ سرور را دوباره بررسی کنید. به جای آن می‌توانید «تحویل سرویس» سرور را «کانفیگ» کنید.', $reasons['MarzbanNoLinks'], 'a connector that says nothing: no advice of another\'s — but Marzban gives configs: a way round it');
        self::assertStringContainsString('غیرفعال', (string) $reasons['Off']);
        self::assertStringContainsString('ظرفیت', (string) $reasons['Full']);
        self::assertStringContainsString('کانکتور', (string) $reasons['Gone'], 'its connector is not in this installation');
    }

    public function testACheckThatCouldNotListTheInboundsChangesNoneOfThem(): void
    {
        $server = $this->panelServer(overrides: ['serves_subscriptions' => true]);
        $this->inbound($server, '1');
        $this->inbound($server, '2', ['is_selectable' => false]);

        $this->panelHttp()->ok([], ['cpu' => 1, 'xray' => ['state' => 'running']]);
        $this->panelHttp()->fail('database is locked', 500);
        $this->panelHttp()->ok(['subEnable' => true]);
        $data = $this->decode($this->postJson("/api/admin/servers/{$server->id}/test"));

        self::assertTrue($data['probe']['ok'], 'the panel answered; one question failed');
        self::assertNull($data['probe']['inbounds']);
        self::assertNull($data['server']['last_error']);
        $inbounds = $server->inbounds()->oldest('id')->get();
        self::assertSame([true, true], $inbounds->pluck('enabled')->all(), 'a listing that failed is no empty panel');
        self::assertSame([true, false], $inbounds->pluck('is_selectable')->all());
        self::assertSame(['1'], $server->sellableInbounds()->pluck('remote_key')->all());
    }

    public function testAFailedSyncIsRecordedAndAnswered502(): void
    {
        $server = $this->panelServer();
        $this->panelHttp()->raw(new Response(401));

        $response = $this->postJson("/api/admin/servers/{$server->id}/inbounds/sync");

        self::assertSame(502, $response->getStatusCode());
        self::assertStringContainsString('توکن', $this->decode($response)['message']);
        self::assertStringContainsString('توکن', (string) $server->refresh()->last_error);
    }

    public function testAServerWhoseConnectorIsGoneIsNotCheckedButSaidWhy(): void
    {
        $server = $this->panelServer('Gone', ['driver' => 'nopanel']);

        foreach (['check' => "/api/admin/servers/{$server->id}/test", 'inbounds' => "/api/admin/servers/{$server->id}/inbounds/sync"] as $what => $path) {
            $response = $this->postJson($path);

            self::assertSame(422, $response->getStatusCode(), $what);
            self::assertSame(['driver' => [ServerReadiness::NO_CONNECTOR]], $this->decode($response)['errors'], $what);
        }
        self::assertSame([], $this->panelHttp()->calls(), 'nothing to ask its panel with');
        self::assertNull($server->refresh()->last_checked_at, 'nor anything recorded');
    }

    public function testDeletingIsRefusedWhileSubscriptionsAreOnTheServer(): void
    {
        $server = $this->panelServer();
        $subscription = $this->subscription($this->customer(), $this->plan(), $server, 'amir_1');

        $response = $this->deleteJson("/api/admin/servers/{$server->id}");
        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('منتقل یا حذف کنید', $this->decode($response)['message']);
        self::assertTrue(Server::query()->whereKey($server->id)->exists());

        // One whose client the panel lost is still a row on it: the admin deletes it first.
        $subscription->forceFill(['status' => SubscriptionStatus::Deleted])->save();
        $response = $this->deleteJson("/api/admin/servers/{$server->id}");
        self::assertSame(409, $response->getStatusCode());

        $subscription->delete();
        $response = $this->deleteJson("/api/admin/servers/{$server->id}");
        self::assertSame(204, $response->getStatusCode());
        self::assertFalse(Server::query()->whereKey($server->id)->exists());
    }

    public function testAServersServicesAreEveryBotsWhicheverShopAsks(): void
    {
        $server = $this->panelServer();
        $bot = $this->agentBot();
        CurrentBot::run($bot, fn(): Subscription => $this->subscription($this->customer(['telegram_id' => 2001, 'username' => 'reza']), $this->plan(), $server, 'reza_1'));
        $this->subscription($this->customer(['telegram_id' => 2002]), $this->plan(), $server, 'ali_1');
        $this->subscription($this->customer(['telegram_id' => 2003]), $this->plan(), $server, 'sara_1', ['status' => SubscriptionStatus::Expired]);
        $counts = fn(): array => array_intersect_key($this->decode($this->get("/api/admin/servers/{$server->id}"))['server']['counts'], array_flip(['active_subscriptions', 'shop_active_subscriptions']));

        self::assertSame(2, $this->decode($this->get('/api/admin/servers'))['servers'][0]['counts']['active_subscriptions'], "the agent's bot's service is on it too");
        self::assertSame(['active_subscriptions' => 2, 'shop_active_subscriptions' => 1], $counts(), "of them, the open shop's: what its subscriptions screen lists");
        $this->openShop($bot);
        self::assertSame(['active_subscriptions' => 2, 'shop_active_subscriptions' => 1], $counts(), "the agent's shop open: its own");
        self::assertSame(409, $this->deleteJson("/api/admin/servers/{$server->id}")->getStatusCode(), 'so it is not deleted from under it');
    }

    public function testListingCarriesCountsAndNoSecrets(): void
    {
        $server = $this->panelServer(overrides: ['api_token' => null, 'username' => 'admin', 'password' => 'pw']);
        $this->inbound($server, '1');

        $data = $this->decode($this->get('/api/admin/servers'));

        self::assertCount(1, $data['servers']);
        $row = $data['servers'][0];
        self::assertSame(['password', 'admin'], [$row['form']['auth_mode'], $row['form']['username']]);
        self::assertStringNotContainsString('pw', json_encode($row, JSON_THROW_ON_ERROR));
        self::assertSame(['inbounds' => 1, 'selectable_inbounds' => 1, 'active_subscriptions' => 0, 'shop_active_subscriptions' => 0], $row['counts']);
        self::assertSame('3X-UI', $row['driver_label']);
        self::assertNull($row['serves_subscriptions']);

        $data = $this->decode($this->get("/api/admin/servers/{$server->id}"));
        self::assertSame('DE-1', $data['server']['name']);
        self::assertSame(['1'], array_column($data['inbounds'], 'remote_key'));
        self::assertSame(404, $this->get('/api/admin/servers/999')->getStatusCode());
    }

    /** @return array<string, mixed> A 3X-UI server's form with an API token, as the screen sends it */
    private static function tokenForm(): array
    {
        return ['driver' => '3x-ui', 'name' => 'DE-1', 'base_url' => 'https://panel.example:2053/base/', 'auth_mode' => 'token', 'api_token' => 'tok-1', 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
    }

    /** A panel's JSON answer, as Hiddify's and Guard's APIs give every one. */
    private static function answer(mixed $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}
