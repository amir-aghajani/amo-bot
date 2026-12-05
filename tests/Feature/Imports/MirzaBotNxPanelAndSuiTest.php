<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Core\Security\Encrypter;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Imports\Models\Import;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Tests\HttpTestCase;
use Tests\Support\FakePanel;

/**
 * A MirzaBot shop on two panels this shop has no server for, brought over end to end through the owner's panel from
 * tests/Fixtures/imports/mirzabot/nx-sui.sql (a 0.9.3 backup): its Nexora panel — NX-Panel since 0.1.0 — and the S-UI
 * panel an older MirzaBot added, each reached by the API token MirzaBot kept as its password, each with one customer's
 * live service. The review proposes adding both; the import adds them through their connectors (the HTTP those send,
 * answered by address, a wrong token refused), only reading them, takes each service in as its panel has it, and the
 * same import again brings nothing twice.
 */
final class MirzaBotNxPanelAndSuiTest extends HttpTestCase
{
    use ImportSteps;

    private const FIXTURE = __DIR__ . '/../../Fixtures/imports/mirzabot/nx-sui.sql';

    /** Nexora-DE's token, MirzaBot's `password_panel`: made with users:read, users:write and templates:read alone. */
    private const NX_TOKEN = 'nxt_MirzaFixtureNexoraToken_0123456789abcdef';

    /** SUI-FR's API token, MirzaBot's `password_panel`. */
    private const SUI_TOKEN = 'MirzaFixtureSuiToken0123456789Ab';

    private const GIB = 1024 ** 3;

    /**
     * What the import asks the panels, in its order: each checked as a new server is — NX-Panel's token and admin, its
     * readout (which the token may not read: its release unknown, let through) for its release and its host, its
     * templates; S-UI's version, its host, its inbounds —, then each one's clients listed once: NX-Panel's first page,
     * S-UI's list, the full row of the one client without a deadline, and its settings for the links.
     */
    private const READS = [
        'GET nx.mirzashop.example.com/Sx8Kp/api/v1/me',
        'GET nx.mirzashop.example.com/Sx8Kp/api/v1/panel/info',
        'GET nx.mirzashop.example.com/Sx8Kp/api/v1/panel/info',
        'GET nx.mirzashop.example.com/Sx8Kp/api/v1/templates?limit=1000&offset=0',
        'GET sui.mirzashop.example.com/app/apiv2/status?r=sys',
        'GET sui.mirzashop.example.com/app/apiv2/status?r=cpu,mem,dsk,sys,sbd',
        'GET sui.mirzashop.example.com/app/apiv2/inbounds',
        'GET nx.mirzashop.example.com/Sx8Kp/api/v1/users?limit=1000&offset=0',
        'GET sui.mirzashop.example.com/app/apiv2/clients',
        'GET sui.mirzashop.example.com/app/apiv2/clients?id=9',
        'GET sui.mirzashop.example.com/app/apiv2/settings',
    ];

    /** S-UI's settings: its subscription server on the panel's own host, with a certificate — the links MirzaBot handed out. */
    private const SUI_SETTINGS = ['subPort' => '2096', 'subPath' => '/sub/', 'subDomain' => '', 'subCertFile' => '/root/cert.pem', 'subKeyFile' => '/root/key.pem', 'subURI' => ''];

    private const UNCHECKED_TLS = 'ربات قبلی گواهی TLS پنل‌ها را بررسی نمی‌کرد، ولی این فروشگاه بررسی می‌کند: پنلی با گواهی خودامضا یا منقضی به‌عنوان سرور تازه اضافه نمی‌شود؛ آن را در «سرورها» با «بررسی گواهی TLS» خاموش اضافه کنید و همان را برایش انتخاب کنید.';
    private const NX_VERSION = "پنل «\u{2068}Nexora-DE\u{2069}» با نوع «\u{2068}NX-Panel\u{2069}» اضافه می‌شود: نسخه 0.1.0 یا بالاتر لازم است (پیش از آن نامش \u{2068}Nexora\u{2069} بود) و توکن \u{2068}API\u{2069} آن باید دسترسی \u{2068}users:read\u{2069}، \u{2068}users:write\u{2069} و \u{2068}templates:read\u{2069} را داشته باشد؛ وگرنه اضافه نمی‌شود و دلیلش در گزارش می‌آید.";
    private const SUI_VERSION = "پنل «\u{2068}SUI-FR\u{2069}» با نوع «\u{2068}S-UI\u{2069}» اضافه می‌شود: نسخه 1.6.8 یا بالاتر لازم است؛ پنل قدیمی‌تر اضافه نمی‌شود و دلیلش در گزارش می‌آید.";

    /** The kinds this shop's backup brings. */
    private const KINDS = ['customers' => true, 'servers' => true, 'plans' => true, 'categories' => true, 'services' => true];

    /** @var list<string> Every request the panels got, "METHOD host/path?query" */
    private array $panelCalls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
        $this->panelHttp();
        $transport = $this->app()->container()->get('http.transport');
        self::assertInstanceOf(HandlerStack::class, $transport);
        $transport->setHandler($this->panels(...));
    }

    public function testTheReviewProposesAddingBothOnTheTokensMirzaBotKept(): void
    {
        $import = $this->read();

        $survey = $import['survey'];
        self::assertSame(['customers' => 2, 'services' => 2, 'plans' => 1], array_intersect_key($survey['counts'], ['customers' => true, 'services' => true, 'plans' => true]));
        self::assertSame([
            ['Nexora-DE', 'nexora', 'nxpanel', true, 1, null, null],
            ['SUI-FR', 's_ui', 's-ui', true, 1, null, null],
        ], self::panelRows($survey), 'Nexora on the NX-Panel connector, S-UI on its own; no server of the shop at either address');
        foreach ([self::UNCHECKED_TLS, self::NX_VERSION, self::SUI_VERSION] as $note) {
            self::assertContains($note, $survey['warnings']);
        }
        self::assertSame(['Nexora-DE' => ['add', null], 'SUI-FR' => ['add', null]], self::proposed($import));
        self::assertSame(['https://nx.mirzashop.example.com:28431/Sx8Kp', 'token', self::NX_TOKEN, null, ''], $this->kept($import['id'], 'Nexora-DE', ['base_url', 'auth_mode', 'api_token', 'username', 'subscription_url']), 'the token MirzaBot kept as the password, its username «null» none; links the panel\'s own');
        self::assertSame(['https://sui.mirzashop.example.com:2095/app', 'token', self::SUI_TOKEN, null, ''], $this->kept($import['id'], 'SUI-FR', ['base_url', 'auth_mode', 'api_token', 'username', 'subscription_url']), 'under its web base path, by its token');
        self::assertSame([], $this->panelCalls, 'reading asks no panel');
    }

    public function testBothAreAddedAndTheirServicesTakenInByOnlyReadingThem(): void
    {
        $done = $this->importAll();

        self::assertSame(self::READS, $this->panelCalls, 'nothing written to either panel, nothing asked twice');
        self::assertSame([
            // [name, driver, address, on, serves links, inbounds]
            ['Nexora-DE', 'nxpanel', 'https://nx.mirzashop.example.com:28431/Sx8Kp', true, true, [3 => 'Germany']],
            ['SUI-FR', 's-ui', 'https://sui.mirzashop.example.com:2095/app', true, true, [1 => 'vless-443']],
        ], $this->servers(), 'added through their connectors\' forms and first checks, named as MirzaBot named them; NX-Panel\'s templates and S-UI\'s inbounds kept');
        self::assertSame([
            // [customer, server, plan, link, traffic limit, used, end, devices, claimed, status]
            'ali_nx' => [5023456781, 'Nexora-DE', 'یک ماهه ۳۰ گیگ', 'https://nx.mirzashop.example.com:2096/sub/f3a9c1d7e5b20486', 30 * self::GIB, 3 * self::GIB, '2030-06-01 00:00:00', 2, false, 'active'],
            'neda_sui' => [5023456782, 'SUI-FR', 'یک ماهه ۳۰ گیگ', 'https://sui.mirzashop.example.com:2096/sub/neda_sui', 30 * self::GIB, 2 * self::GIB, '2030-07-01 00:00:00', 0, false, 'active'],
        ], $this->services(), "each adopted as its panel has it: NX-Panel's link, its device limit from the listing; S-UI's link on its settings (the one MirzaBot gave, the client's plain name), no device limit; sold from MirzaBot's product");
        self::assertSame(['یک ماهه ۳۰ گیگ' => ['Nexora-DE', 'SUI-FR']], $this->plans(), 'a product of every panel sold on both new servers');
        self::assertSame([
            'customers' => ['created' => 2, 'linked' => 0, 'skipped' => 0],
            'servers' => ['created' => 2, 'linked' => 0, 'skipped' => 0],
            'plans' => ['created' => 1, 'linked' => 0, 'skipped' => 0],
            'categories' => ['created' => 1, 'linked' => 0, 'skipped' => 0],
            'services' => ['created' => 2, 'linked' => 0, 'skipped' => 0],
        ], array_intersect_key($done['counts'], self::KINDS));
        self::assertSame([], $this->problems($done['id']), 'no server refused, no service left behind');
    }

    public function testTheSameImportAgainBringsNothingTwice(): void
    {
        $this->importAll();
        $nexora = Server::query()->where('name', 'Nexora-DE')->sole();
        $sui = Server::query()->where('name', 'SUI-FR')->sole();
        $services = $this->services();
        $this->panelCalls = [];

        $import = $this->read();
        self::assertSame(['Nexora-DE' => ['server', $nexora->id], 'SUI-FR' => ['server', $sui->id]], self::proposed($import), 'each panel now on the server added at its address');
        $again = $this->finish($import['id']);

        self::assertSame(2, Server::query()->count(), 'no server added twice');
        self::assertSame($services, $this->services(), 'not a service brought twice, each as it was');
        self::assertSame(['customers' => 2, 'plans' => 1, 'services' => 2], array_filter(array_map(static fn(array $count): int => $count['linked'], array_intersect_key($again['counts'], self::KINDS))), 'what the first brought, recognised');
        self::assertSame(0, array_sum(array_column(array_intersect_key($again['counts'], self::KINDS), 'created')));
        self::assertSame([], $this->panelCalls, 'every service recognised by what it became: no panel asked again');
    }

    /**
     * The servers as the import left them, each as [name, driver, address, on, serves links, inbounds by key].
     *
     * @return list<list<mixed>>
     */
    private function servers(): array
    {
        return Server::query()->orderBy('id')->get()->map(static fn(Server $server): array => [
            $server->name,
            $server->driver,
            $server->base_url,
            (bool) $server->is_active,
            (bool) $server->serves_subscriptions,
            $server->inbounds()->oldest('id')->pluck('remark', 'remote_key')->all(),
        ])->all();
    }

    /**
     * The services by their client's name, each as the owner reads it.
     *
     * @return array<string, list<mixed>>
     */
    private function services(): array
    {
        $servers = Server::query()->pluck('name', 'id')->all();
        $plans = Plan::query()->pluck('name', 'id')->all();
        $telegram = User::query()->pluck('telegram_id', 'id')->all();

        return Subscription::query()->orderBy('id')->get()->mapWithKeys(static fn(Subscription $service): array => [$service->remote_name => [
            $telegram[$service->user_id],
            $servers[$service->server_id],
            $service->plan_id === null ? null : $plans[$service->plan_id],
            $service->subscription_url,
            $service->traffic_limit_bytes,
            $service->usedBytes(),
            $service->expires_at?->format('Y-m-d H:i:s'),
            $service->ip_limit,
            $service->claimed_at !== null,
            $service->status->value,
        ]])->all();
    }

    /**
     * The plans by name, each with the servers it is sold on.
     *
     * @return array<string, list<string>>
     */
    private function plans(): array
    {
        $servers = Server::query()->pluck('name', 'id')->all();
        $plans = [];
        foreach (Plan::query()->orderBy('sort')->get() as $plan) {
            $plans[$plan->name] = array_map(static fn(mixed $id): string => $servers[(int) $id], $this->db()->table('plan_servers')->where('plan_id', $plan->id)->orderBy('sort')->pluck('server_id')->all());
        }

        return $plans;
    }

    /**
     * The import's problems with a server or a service, each as [kind, key, reason].
     *
     * @return list<list<mixed>>
     */
    private function problems(int $id): array
    {
        $problems = $this->decode($this->get("/api/admin/imports/{$id}/problems"))['problems'];

        return array_values(array_map(
            static fn(array $problem): array => [$problem['kind'], $problem['source_key'], $problem['reason']],
            array_filter($problems, static fn(array $problem): bool => in_array($problem['kind'], ['servers', 'services'], true)),
        ));
    }

    /**
     * The review's proposal for each panel, as [action, server].
     *
     * @param array<string, mixed> $import
     * @return array<string, array{mixed, mixed}>
     */
    private static function proposed(array $import): array
    {
        return array_map(static fn(array $choice): array => [$choice['action'], $choice['server_id']], $import['proposed']['panels']);
    }

    /**
     * The survey's panels, each as [key, type, driver, addable, services, suggested server, why unsupported].
     *
     * @param array<string, mixed> $survey
     * @return list<list<mixed>>
     */
    private static function panelRows(array $survey): array
    {
        return array_map(static fn(array $panel): array => [$panel['key'], $panel['type'], $panel['driver'], $panel['addable'], $panel['services'], $panel['suggested_server_id'], $panel['unsupported']], $survey['panels']);
    }

    /**
     * What the import keeps of a panel's connection (encrypted apart from the survey), as `$fields`.
     *
     * @param list<string> $fields
     * @return list<mixed>
     */
    private function kept(int $id, string $panel, array $fields): array
    {
        $kept = json_decode($this->service(Encrypter::class)->decrypt((string) Import::query()->findOrFail($id)->panels), true);
        self::assertIsArray($kept);
        self::assertIsArray($kept[$panel] ?? null, $panel);

        return array_map(static fn(string $field): mixed => $kept[$panel][$field] ?? null, $fields);
    }

    /**
     * The backup uploaded and read through to its review, the page calling continue as it does.
     *
     * @return array<string, mixed> The import in review
     */
    private function read(): array
    {
        $uploaded = $this->upload('/api/admin/imports', 'file', 'backup_2026-12-04.sql', (string) file_get_contents(self::FIXTURE), ['migrator' => 'mirzabot']);
        self::assertSame(201, $uploaded->getStatusCode(), (string) $uploaded->getBody());

        return $this->continueWhile($this->decode($uploaded)['import']['id'], 'reading');
    }

    /**
     * The import started on the review's proposed choices and continued until it is done.
     *
     * @return array<string, mixed> The import, done
     */
    private function finish(int $id): array
    {
        self::assertSame('importing', $this->decode($this->postJson("/api/admin/imports/{$id}/start"))['import']['phase']);
        $done = $this->continueWhile($id, 'importing');
        self::assertSame(['done', null], [$done['phase'], $done['error']]);

        return $done;
    }

    /**
     * The backup brought in whole on the review's proposed choices.
     *
     * @return array<string, mixed> The import, done
     */
    private function importAll(): array
    {
        return $this->finish($this->read()['id']);
    }

    /**
     * MirzaBot's two panels, answering by address: NX-Panel and S-UI as nexora() and sui() say; anything else a 404.
     *
     * @param array<string, mixed> $options
     */
    private function panels(RequestInterface $request, array $options): PromiseInterface
    {
        $uri = $request->getUri();
        $query = rawurldecode($uri->getQuery());
        $call = "{$request->getMethod()} {$uri->getHost()}{$uri->getPath()}" . ($query !== '' ? "?{$query}" : '');
        $this->panelCalls[] = $call;

        return new FulfilledPromise(match ($uri->getHost()) {
            'nx.mirzashop.example.com' => self::nexora($request, $call),
            'sui.mirzashop.example.com' => self::sui($request, $call),
            default => new Response(404),
        });
    }

    /**
     * Nexora-DE, as NX-Panel's /api/v1 answers under its secret path a token of users:read, users:write and
     * templates:read: its admin, a 403 for the panel's own readout (which wants settings:read), one template, and its
     * users — ali_nx, MirzaBot's live service, and one that is no service of it. Another token is a 401.
     */
    private static function nexora(RequestInterface $request, string $call): Response
    {
        $json = static fn(int $status, array $body): Response => new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
        if ($request->getHeaderLine('Authorization') !== 'Bearer ' . self::NX_TOKEN) {
            return $json(401, ['error' => 'invalid or expired token']);
        }
        $page = static fn(array $items): array => ['items' => $items, 'total' => count($items), 'limit' => 1000, 'offset' => 0];
        $user = static fn(int $id, string $name, string $uuid, string $subId, int $volume, int $ipLimit, int $expiry, int $used, string $desc): array => [
            'id' => $id, 'name' => $name, 'enable' => true, 'disabledReason' => '', 'config' => ['uuid' => $uuid, 'password' => "pw-{$subId}", 'flow' => 'xtls-rprx-vision'],
            'desc' => $desc, 'contact' => [], 'subToken' => strrev($subId), 'subId' => $subId, 'volume' => $volume, 'ipLimit' => $ipLimit,
            'expiry' => $expiry, 'duration' => 0, 'activatedAt' => $expiry > 0 ? $expiry - 30 * 86400 : 0, 'up' => intdiv($used, 3), 'down' => $used - intdiv($used, 3),
            'onlineAt' => 0, 'allTemplates' => false, 'templateIds' => [3], 'subUrl' => "https://nx.mirzashop.example.com:2096/sub/{$subId}",
        ];

        return match ($call) {
            'GET nx.mirzashop.example.com/Sx8Kp/api/v1/me' => $json(200, ['id' => 1, 'username' => 'token:MirzaBot', 'role' => 'sudo', 'base' => 'sudo', 'token' => true, 'scopes' => ['users:read', 'users:write', 'templates:read']]),
            'GET nx.mirzashop.example.com/Sx8Kp/api/v1/panel/info' => $json(403, ['error' => 'token scope does not cover GET /api/panel/info']),
            'GET nx.mirzashop.example.com/Sx8Kp/api/v1/templates?limit=1000&offset=0' => $json(200, $page([
                ['id' => 3, 'name' => 'Germany', 'remark' => '', 'inbounds' => [['id' => 1, 'tag' => 'vless-reality', 'type' => 'vless']], 'endpoints' => []],
            ])),
            'GET nx.mirzashop.example.com/Sx8Kp/api/v1/users?limit=1000&offset=0' => $json(200, $page([
                $user(5, 'not_from_mirzabot', '0a1b2c3d-4e5f-4a6b-8c7d-8e9f0a1b2c3d', '7e6d5c4b3a291807', 0, 0, 0, 0, ''),
                $user(12, 'ali_nx', 'c2d4e6f8-1a3b-4c5d-8e7f-9a0b1c2d3e4f', 'f3a9c1d7e5b20486', 30 * self::GIB, 2, 1906502400, 3 * self::GIB, '5023456781 | ali_rahimi | buy'),
            ])),
            default => $json(404, ['error' => 'not found']),
        };
    }

    /**
     * SUI-FR, as S-UI's /apiv2 answers the token: its version (1.6.9) and host, one inbound, its clients — neda_sui,
     * MirzaBot's live service, by its plain name, and one without a deadline, whose full row is asked for — and its
     * settings. Another token is S-UI's refusal.
     */
    private static function sui(RequestInterface $request, string $call): Response
    {
        if ($request->getHeaderLine('Token') !== self::SUI_TOKEN) {
            return new Response(200, ['Content-Type' => 'application/json'], '{"success":false,"msg":": invalid token","obj":null}');
        }
        // A client as the list has it (no credentials, the term's and totals' columns as zeros), or its full row.
        $client = static fn(int $id, string $name, string $uuid, int $volume, int $expiry, int $used, string $desc, bool $full): array => [
            'id' => $id, 'enable' => true, 'name' => $name, 'inbounds' => [1], 'volume' => $volume, 'expiry' => $expiry, 'up' => intdiv($used, 4), 'down' => $used - intdiv($used, 4),
            'desc' => $desc, 'group' => '', 'remark' => '', 'onlineAt' => 0, 'createdAt' => 1731500000,
            'delayStart' => false, 'autoReset' => false, 'resetDays' => 0, 'nextReset' => 0, 'totalUp' => 0, 'totalDown' => 0,
        ] + ($full ? ['config' => ['vless' => ['name' => $name, 'uuid' => $uuid, 'flow' => 'xtls-rprx-vision']], 'links' => []] : []);
        $friend = static fn(bool $full): array => $client(9, 'old_friend', '1f2e3d4c-5b6a-4978-8695-a4b3c2d1e0f9', 0, 0, 0, '', $full);

        return match ($call) {
            'GET sui.mirzashop.example.com/app/apiv2/status?r=sys' => FakePanel::success(['sys' => ['appVersion' => '1.6.9', 'coreVersion' => '1.13.4']]),
            'GET sui.mirzashop.example.com/app/apiv2/status?r=cpu,mem,dsk,sys,sbd' => FakePanel::success(['cpu' => 3.5, 'mem' => ['current' => 1, 'total' => 4], 'dsk' => ['current' => 2, 'total' => 20], 'sys' => ['appVersion' => '1.6.9', 'coreVersion' => '1.13.4', 'bootTime' => 1731000000], 'sbd' => ['running' => true]]),
            'GET sui.mirzashop.example.com/app/apiv2/inbounds' => FakePanel::success(['inbounds' => [['id' => 1, 'type' => 'vless', 'tag' => 'vless-443', 'enable' => true, 'tls_id' => 1, 'listen_port' => 443, 'users' => ['neda_sui', 'old_friend']]]]),
            'GET sui.mirzashop.example.com/app/apiv2/clients' => FakePanel::success(['clients' => [
                $client(4, 'neda_sui', '3c4d5e6f-7a8b-4c9d-8e0f-1a2b3c4d5e6f', 30 * self::GIB, 1909094400, 2 * self::GIB, '5023456782 | neda_moradi | buy', false),
                $friend(false),
            ]]),
            'GET sui.mirzashop.example.com/app/apiv2/clients?id=9' => FakePanel::success(['clients' => [$friend(true)]]),
            'GET sui.mirzashop.example.com/app/apiv2/settings' => FakePanel::success(self::SUI_SETTINGS),
            default => new Response(404),
        };
    }
}
