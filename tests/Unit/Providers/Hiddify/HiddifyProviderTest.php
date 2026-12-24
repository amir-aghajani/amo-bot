<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Hiddify;

use App\Modules\Providers\Drivers\Hiddify\HiddifyApiException;
use App\Modules\Providers\Drivers\Hiddify\HiddifyClient;
use App\Modules\Providers\Drivers\Hiddify\HiddifyKeys;
use App\Modules\Providers\Drivers\Hiddify\HiddifyProvider;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Enums\CoreState;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;

/**
 * The generic ProviderInterface on Hiddify Manager: a client made under a fresh random UUID every time, and only while no
 * user has its name; a client by its name at the UUID kept for it, else the oldest of that name in the admin's list; the
 * quota in GiB and the term in whole days on the panel's calendar (Tehran here); no inbounds; the user path read once for
 * the links; a link's UUIDs looked up, never a name; and a new link with fresh WireGuard and SSH keys.
 */
final class HiddifyProviderTest extends TestCase
{
    use CatchesPanelFailures;

    private const BASE = 'https://hd.example/Ad7Pq2Lm9Xc';
    private const API = '/Ad7Pq2Lm9Xc/api/v2/admin';
    private const INFO = '/Ad7Pq2Lm9Xc/api/v2/panel/info/';
    private const KEY = '6f1c2a3b-4d5e-4f60-8a1b-2c3d4e5f6a7b';
    private const NOW = '2026-12-03 10:00:00'; // 13:30 in Tehran
    private const GIB = 1024 ** 3;
    private const DAY = 86_400;
    /** amir_1's UUID on the panel. */
    private const MINE = 'b1f0c3d2-5e6f-4a7b-8c9d-0e1f2a3b4c5d';
    private const OTHER = 'c2d1f4a5-1234-4abc-8def-0123456789ab';
    private const PREFIX = 'https://sub.example.com/Us3rP4th';
    /** A random UUID, as Hiddify mints them too: version 4. */
    private const UUID4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    private FakePanel $panel;

    protected function setUp(): void
    {
        Carbon::setTestNow(new Carbon(self::NOW, 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    public function testTheConnectionTestReadsTheKeysAdminAndHoldsThePanelToItsFloor(): void
    {
        foreach (['10.50.0', '13.0.3', '14.2.0', 'v14.2.0.dev4'] as $version) {
            $provider = $this->provider([self::json(['name' => 'Owner', 'uuid' => self::KEY, 'mode' => 'super_admin']), self::json(['version' => $version])]);
            $provider->testConnection();
            self::assertSame(['GET ' . self::API . '/me/', 'GET ' . self::INFO], $this->panel->calls(), $version);
        }

        $provider = $this->provider([self::json(['name' => 'Owner', 'uuid' => self::KEY, 'mode' => 'admin']), self::json(['version' => '10.20.4'])]);
        $failure = self::failure(static fn() => $provider->testConnection());
        self::assertInstanceOf(HiddifyApiException::class, $failure);
        self::assertTrue($failure->unavailable());
        self::assertSame('Hiddify Manager 10.20.4 is older than 10.50', $failure->panelMessage);
        self::assertStringContainsString('10.50', $failure->hint);

        // JSON that is not the admin: something else answers at that address.
        $provider = $this->provider([self::json(['status' => 'ok'])]);
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->testConnection()));

        $provider = $this->provider([self::json(['name' => 'Owner', 'uuid' => self::KEY, 'mode' => 'admin']), self::json(['msg' => 'GET: PONG'])]);
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->testConnection()), 'no version');
    }

    public function testTheStatusMultipliesTheCpuBackAndReadsGibibytes(): void
    {
        $provider = $this->provider([self::json(['stats' => ['system' => [
            'cpu_percent' => 12.5, 'num_cpus' => 4, 'ram_used' => 1.5, 'ram_total' => 4.0, 'disk_used' => 10.25, 'disk_total' => 40.0, 'total_connections' => 321,
        ], 'top5' => []], 'usage_history' => []])]);

        $status = $provider->status();

        self::assertSame(['GET ' . self::API . '/server_status/'], $this->panel->calls());
        self::assertSame(50.0, $status->cpuPercent, 'Hiddify divides the whole machine\'s share by its cores once more');
        self::assertSame([(int) (1.5 * self::GIB), 4 * self::GIB, (int) (10.25 * self::GIB), 40 * self::GIB], [$status->memoryUsedBytes, $status->memoryTotalBytes, $status->diskUsedBytes, $status->diskTotalBytes]);
        self::assertSame(321, $status->connections);
        self::assertSame(CoreState::Unknown, $status->coreState);

        $provider = $this->provider([self::json(['stats' => ['system' => ['cpu_percent' => 40, 'num_cpus' => 8]]])]);
        self::assertSame(100.0, $provider->status()->cpuPercent);

        $provider = $this->provider([self::json(['stats' => []])]);
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->status()));
    }

    public function testThereAreNoInboundsTheServerIsSoldWhole(): void
    {
        self::assertSame([], $this->provider([])->listInbounds());
        self::assertSame([], $this->panel->calls());
    }

    public function testTheServersPrefixServesTheLinksWithoutAsking(): void
    {
        $provider = $this->provider([self::listOf($this->user())], prefix: self::PREFIX);

        self::assertTrue($provider->servesSubscriptions());
        self::assertSame([], $this->panel->calls());
        self::assertSame(self::PREFIX . '/' . self::MINE . '/', $provider->findClient('amir_1')?->subscriptionUrl);
    }

    public function testFourteenTellsAnyAdminTheUserPathOnItsUsersPageOnce(): void
    {
        $provider = $this->provider([
            self::json(['version' => 'v14.2.0']), // a leading v is read too
            self::json(['users' => [], 'me_uuid' => self::KEY, 'link_domains' => [
                ['domain' => 'hd.example', 'label' => 'hd.example', 'kind' => 'current', 'base' => 'https://hd.example/Us3rP4th/'],
                ['domain' => 'cdn.example', 'label' => 'CDN', 'kind' => 'cdn', 'base' => 'https://cdn.example/Us3rP4th/'],
            ]]),
            self::listOf($this->user()),
        ]);

        self::assertTrue($provider->servesSubscriptions());
        self::assertTrue($provider->servesSubscriptions());
        $client = $provider->findClient('amir_1');

        self::assertSame(['GET ' . self::INFO, 'GET ' . self::API . '/users/', 'GET ' . self::API . '/user/'], $this->panel->calls(), 'read once');
        self::assertSame('https://hd.example/Us3rP4th/' . self::MINE . '/', $client?->subscriptionUrl, 'on the panel\'s address, with its slash');
    }

    public function testBeforeFourteenOnlyASuperAdminIsToldTheUserPath(): void
    {
        $provider = $this->provider([
            self::json(['version' => '13.0.3']),
            self::json(['name' => 'Owner', 'uuid' => self::KEY, 'mode' => 'super_admin']),
            new Response(200, ['Content-Type' => 'text/html'], (string) json_encode(['users' => [], 'domains' => [], 'chconfigs' => [['proxy_path_client' => 'Us3rP4th', 'proxy_path_admin' => 'Ad7Pq2Lm9Xc']]])),
        ], base: 'https://hd.example:8443/Ad7Pq2Lm9Xc');
        self::assertTrue($provider->servesSubscriptions());
        self::assertSame(['GET ' . self::INFO, 'GET ' . self::API . '/me/', 'GET ' . self::API . '/all-configs/'], $this->panel->calls());

        // An admin or agent there is told none: such a server serves no link the shop knows — asked once.
        $provider = $this->provider([self::json(['version' => '13.0.3']), self::json(['name' => 'Reseller', 'uuid' => self::KEY, 'mode' => 'agent'])]);
        self::assertFalse($provider->servesSubscriptions());
        self::assertFalse($provider->servesSubscriptions());
        self::assertSame(['GET ' . self::INFO, 'GET ' . self::API . '/me/'], $this->panel->calls());

        // A 14.x without its users page asks a super admin's all-configs too.
        $provider = $this->provider([self::json(['version' => '14.0.0']), self::json(['detail' => [], 'message' => 'Not Found'], 404), self::json(['mode' => 'super_admin', 'uuid' => self::KEY]), self::json(['chconfigs' => ['0' => ['proxy_path_client' => 'Us3rP4th']]])]);
        self::assertTrue($provider->servesSubscriptions());
    }

    public function testTheRoleTheConnectionTestReadIsNotAskedAgain(): void
    {
        $provider = $this->provider([self::json(['mode' => 'admin', 'uuid' => self::KEY]), self::json(['version' => '12.3.3'])]);
        $provider->testConnection();
        $this->panel->reset();

        self::assertFalse($provider->servesSubscriptions());
        self::assertSame([], $this->panel->calls());
    }

    public function testANewClientIsPostedUnderAFreshRandomUuidAndReadFromTheAnswer(): void
    {
        $provider = $this->provider([self::none(), $this->echoed(['usage_limit_GB' => 30.0, 'package_days' => 30, 'start_date' => null, 'comment' => '42 | amir', 'telegram_id' => 42])], prefix: self::PREFIX);

        $client = $provider->createClient([], new ClientSpec('amir_1', 30 * self::GIB, Expiry::afterFirstUse(30 * self::DAY), ipLimit: 2, telegramId: 42, comment: '42 | amir'));

        self::assertSame(['GET ' . self::API . '/user/', 'POST ' . self::API . '/user/'], $this->panel->calls(), 'its name looked for; Hiddify answers the user it stored');
        $uuid = $this->minted(1);
        self::assertMatchesRegularExpression(self::UUID4, $uuid);
        self::assertSame([
            'name' => 'amir_1',
            'uuid' => $uuid,
            'usage_limit_GB' => 30,
            'package_days' => 30,
            'start_date' => null,
            'mode' => 'no_reset',
            'enable' => true,
            'comment' => '42 | amir',
            'telegram_id' => 42,
        ], $this->panel->params(1), 'only fields Hiddify describes; no device limit');

        self::assertSame('amir_1', $client->name);
        self::assertTrue($client->enabled);
        self::assertSame([30 * self::GIB, 0, 0, null], [$client->totalBytes, $client->uploadBytes, $client->downloadBytes, $client->ipLimit]);
        self::assertSame(30 * self::DAY, $client->expiry->pendingSeconds());
        self::assertSame(self::PREFIX . '/' . $uuid . '/', $client->subscriptionUrl);
        self::assertNull($client->online);

        // The UUID it was made under is the client's from then on.
        $this->panel->raw($this->echoed(['enable' => false]));
        $provider->setClientEnabled('amir_1', false);
        self::assertSame('PATCH ' . self::API . '/user/' . $uuid . '/', $this->panel->calls()[2]);
    }

    /**
     * A name comes free again — its service deleted, a name typed, a counter of another customer's — and is made again:
     * never under the UUID an earlier client of it had, whose old link would then reach the new one (Hiddify 13 and
     * later drop a deleted user kept aside when its UUID is sent again).
     */
    public function testTheSameNameMadeAgainGetsAnotherUuid(): void
    {
        $provider = $this->provider([self::none(), $this->echoed(), self::json(['status' => 200, 'msg' => 'ok']), self::none(), $this->echoed()], prefix: self::PREFIX);

        $first = $provider->createClient([], new ClientSpec('amir_1'))->subscriptionUrl;
        $provider->deleteClient('amir_1');
        $again = $provider->createClient([], new ClientSpec('amir_1'))->subscriptionUrl;

        self::assertSame(['GET ' . self::API . '/user/', 'POST ' . self::API . '/user/', 'DELETE ' . self::API . '/user/' . $this->minted(1) . '/', 'GET ' . self::API . '/user/', 'POST ' . self::API . '/user/'], $this->panel->calls());
        self::assertNotSame($this->minted(1), $this->minted(4));
        self::assertNotSame($first, $again);

        // Another request's client (or another server's, on the same panel) mints its own too.
        $provider = $this->provider([self::none(), $this->echoed()], prefix: self::PREFIX);
        $other = $provider->createClient([], new ClientSpec('amir_1'))->subscriptionUrl;
        self::assertNotContains($other, [$first, $again]);
    }

    /**
     * Hiddify takes any number of users by one name, and the shop finds its client by its name: one made beside another
     * would be found as the other. So a name a user has is refused before anything is sent — the conflict the shop reads
     * as a name taken, and tries its next.
     */
    public function testANameAlreadyOnThePanelIsRefusedAsTakenBeforeAnythingIsSent(): void
    {
        $provider = $this->provider([self::listOf($this->user(['uuid' => self::OTHER, 'id' => 9]))], prefix: self::PREFIX);

        $failure = self::failure(static fn() => $provider->createClient([], new ClientSpec('amir_1')));

        self::assertInstanceOf(HiddifyApiException::class, $failure);
        self::assertSame(409, $failure->httpStatus, 'ProvisioningService takes the next name without asking again');
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertSame(['GET ' . self::API . '/user/'], $this->panel->calls(), 'nothing sent');

        // One deleted (a 13.x panel keeps it aside) or by another name leaves the name free.
        $provider = $this->provider([self::listOf($this->user(['uuid' => self::OTHER, 'deleted' => true]), $this->user(['uuid' => 'a1111111-1111-4111-8111-111111111111', 'name' => 'amir_10'])), $this->echoed()], prefix: self::PREFIX);
        self::assertSame('amir_1', $provider->createClient([], new ClientSpec('amir_1'))->name);
        self::assertSame(['GET ' . self::API . '/user/', 'POST ' . self::API . '/user/'], $this->panel->calls());
    }

    public function testAMadeClientWhoseAnswerIsNotTheUserIsReadAfterAndAFailedReadIsAfterTheWrite(): void
    {
        $provider = $this->provider([self::none(), self::json(['status' => 200]), $this->echoed()], prefix: self::PREFIX);
        self::assertSame('amir_1', $provider->createClient([], new ClientSpec('amir_1'))->name);
        self::assertSame(['GET ' . self::API . '/user/', 'POST ' . self::API . '/user/', 'GET ' . self::API . '/user/' . $this->minted(1) . '/'], $this->panel->calls());

        $provider = $this->provider([self::none(), self::json(['status' => 200]), new Response(502, [], '')], prefix: self::PREFIX);
        $failure = self::failure(static fn() => $provider->createClient([], new ClientSpec('amir_1')));
        self::assertTrue($failure->mayHaveBeenDone());
    }

    /**
     * A create that got no answer may have been made: the UUID it was sent with is kept, so the look that follows
     * (ProvisioningService::makeOn()) reads the user at it — no listing; a refusal made nothing, and drops it.
     */
    public function testACreateThatGotNoAnswerIsFoundAtItsUuid(): void
    {
        $provider = $this->provider([self::none()], prefix: self::PREFIX);
        $this->panel->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->panel->raw($this->echoed());

        $failure = self::failure(static fn() => $provider->createClient([], new ClientSpec('amir_1')));
        self::assertInstanceOf(ConnectionException::class, $failure);
        self::assertTrue($failure->mayHaveBeenDone());

        self::assertSame(self::PREFIX . '/' . $this->minted(1) . '/', $provider->findClient('amir_1')?->subscriptionUrl);
        self::assertSame(['GET ' . self::API . '/user/', 'POST ' . self::API . '/user/', 'GET ' . self::API . '/user/' . $this->minted(1) . '/'], $this->panel->calls());

        $provider = $this->provider([self::none(), self::json(['msg' => 'User limit reached: you (or an admin above you) reached the max users, active users or total traffic'], 400), self::none()], prefix: self::PREFIX);
        self::failure(static fn() => $provider->createClient([], new ClientSpec('amir_1')));
        self::assertNull($provider->findClient('amir_1'));
        self::assertSame(['GET ' . self::API . '/user/', 'POST ' . self::API . '/user/', 'GET ' . self::API . '/user/'], $this->panel->calls(), 'looked for by its name');
    }

    /**
     * A create that got no answer made its user at its UUID or none: not there, it is none — never a user of its name
     * the list has (the name was free before the POST) —, and taking it back deletes nothing.
     */
    public function testACreateThatGotNoAnswerAndIsNotAtItsUuidIsNone(): void
    {
        $missing = static fn(): Response => self::json(['detail' => [], 'message' => 'User not found'], 404);
        $provider = $this->provider([self::none()], prefix: self::PREFIX);
        $this->panel->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->panel->raw($missing(), $missing());

        self::failure(static fn() => $provider->createClient([], new ClientSpec('amir_1')));
        self::assertNull($provider->findClient('amir_1'));
        self::assertSame(['GET ' . self::API . '/user/', 'POST ' . self::API . '/user/', 'GET ' . self::API . '/user/' . $this->minted(1) . '/'], $this->panel->calls(), 'no list read');

        $provider = $this->provider([self::none()], prefix: self::PREFIX);
        $this->panel->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->panel->raw($missing());
        self::failure(static fn() => $provider->createClient([], new ClientSpec('amir_1')));
        self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $provider->deleteClient('amir_1')));
        self::assertSame(['GET ' . self::API . '/user/', 'POST ' . self::API . '/user/', 'DELETE ' . self::API . '/user/' . $this->minted(1) . '/'], $this->panel->calls(), 'no user of its name deleted');
    }

    /**
     * The reads before the POST — the user path, the list of names — that time out or get a proxy's 5xx page sent no
     * create: it was not made (ProvisioningService::makeOn() looks for nothing), and the server still backs off.
     */
    public function testAFailedReadBeforeTheCreateSentNothing(): void
    {
        $timeout = PanelFailures::curl(PanelFailures::TIMEOUT);
        $cases = [
            'the list timed out' => [$timeout, self::PREFIX, ['GET ' . self::API . '/user/']],
            'the list a proxy\'s page' => [new Response(502, ['Content-Type' => 'text/html'], '<html><body><h1>502 Bad Gateway</h1></body></html>'), self::PREFIX, ['GET ' . self::API . '/user/']],
            'the user path timed out' => [$timeout, null, ['GET ' . self::INFO]],
        ];
        foreach ($cases as $case => [$late, $prefix, $calls]) {
            $provider = $this->provider([], prefix: $prefix);
            $late instanceof Response ? $this->panel->raw($late) : $this->panel->refuse($late);

            $failure = self::failure(static fn() => $provider->createClient([], new ClientSpec('amir_1')));

            self::assertFalse($failure->mayHaveBeenDone(), $case);
            self::assertTrue($failure->unavailable(), "{$case}: the server backs off");
            self::assertSame($calls, $this->panel->calls(), "{$case}: nothing sent");
        }
    }

    /** Every write, met by every failure: whether it may have been done is said right, and it is never sent twice. */
    public function testEveryWriteThatFailsSaysWhetherItMayHaveBeenDoneAndIsSentOnce(): void
    {
        $writes = [
            'create' => static fn(HiddifyProvider $p) => $p->createClient([], new ClientSpec('amir_1')),
            'update' => static fn(HiddifyProvider $p) => $p->updateClient(new ClientSpec('amir_1')),
            'switch' => static fn(HiddifyProvider $p) => $p->setClientEnabled('amir_1', false),
            'delete' => static fn(HiddifyProvider $p) => $p->deleteClient('amir_1'),
            'reset' => static fn(HiddifyProvider $p) => $p->resetClientTraffic('amir_1'),
        ] + (HiddifyKeys::available() ? ['rotate' => static fn(HiddifyProvider $p) => $p->rotateClientCredentials('amir_1')] : []);
        foreach ($writes as $write => $call) {
            foreach (PanelFailures::all() as $case => [$failure, $mayHave]) {
                $provider = $this->provider([$write === 'create' ? self::none() : self::listOf($this->user())], prefix: self::PREFIX);
                PanelFailures::queue($this->panel, $failure);

                self::assertSame($mayHave, self::failure(static fn() => $call($provider))->mayHaveBeenDone(), "{$write}: {$case}");
                self::assertCount(2, $this->panel->calls(), "{$write}: {$case}: sent once");
            }
        }
    }

    /** A read that fails is thrown, whatever failed it: never "no such client", nor an empty panel. */
    public function testAReadThatFailsIsNeverNothingThere(): void
    {
        $reads = [
            'a client' => static fn(HiddifyProvider $p) => $p->findClient('amir_1'),
            'every client' => static fn(HiddifyProvider $p) => $p->listClients(),
            'a link\'s' => static fn(HiddifyProvider $p) => $p->findClientByLink(self::link('vless://' . self::MINE . '@hd.example:443')),
            'the configs' => static fn(HiddifyProvider $p) => $p->configsOf('amir_1'),
        ];
        foreach ($reads as $read => $call) {
            foreach (PanelFailures::all() as $case => [$failure]) {
                $provider = $this->provider([], prefix: self::PREFIX);
                PanelFailures::queue($this->panel, $failure);

                self::assertNotInstanceOf(NotFoundException::class, self::failure(static fn() => $call($provider)), "{$read}: {$case}");
            }
        }
    }

    /** Hiddify answers a list of no users with a 404: a success without one user's UUID in it is another product's, or another shape. */
    public function testAnAnswerThatIsNoListOfUsersIsNoClientMissing(): void
    {
        foreach (['an empty object' => '{}', 'a list of something else' => '[{"id":1,"title":"hello"}]', 'a list of words' => '["hello"]'] as $case => $body) {
            foreach (['a client' => static fn(HiddifyProvider $p) => $p->findClient('amir_1'), 'every client' => static fn(HiddifyProvider $p) => $p->listClients()] as $read => $call) {
                $provider = $this->provider([new Response(200, ['Content-Type' => 'application/json'], $body)], prefix: self::PREFIX);
                self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $call($provider)), "{$read}: {$case}");
            }
        }

        self::assertNull($this->provider([self::listOf($this->user(['name' => 'sara_2']))], prefix: self::PREFIX)->findClient('amir_1'), 'a list of users without this one');
        self::assertNull($this->provider([self::listOf()], prefix: self::PREFIX)->findClient('amir_1'), 'an empty list');
        self::assertNull($this->provider([self::none()], prefix: self::PREFIX)->findClient('amir_1'), 'Hiddify\'s own word for none');
    }

    /** GiB on the wire, bytes in the shop; none is Hiddify's cap, never 0 — which stops a user at once. */
    public function testAQuotaIsItsExactGibibytesAtItsEdgesAndNoneIsHiddifysCap(): void
    {
        foreach ([
            'one byte, a service used up' => [1, 1 / self::GIB, 1],
            'half a gigabyte' => [(int) (0.5 * self::GIB), 0.5, (int) (0.5 * self::GIB)],
            'a gigabyte and a byte' => [self::GIB + 1, (self::GIB + 1) / self::GIB, self::GIB + 1],
            'the largest below the cap' => [999_999 * self::GIB, 999_999, 999_999 * self::GIB],
            'the cap' => [1_000_000 * self::GIB, 1_000_000, 0],
            'none' => [0, 1_000_000, 0],
        ] as $case => [$bytes, $sent, $read]) {
            $provider = $this->provider([self::listOf($this->user()), self::json($this->user(['usage_limit_GB' => $sent]))], prefix: self::PREFIX);

            $client = $provider->updateClient(new ClientSpec('amir_1', $bytes));

            self::assertSame($sent, $this->panel->params(1)['usage_limit_GB'], $case);
            self::assertSame($read, $client->totalBytes, "{$case}: read back");
        }
    }

    public function testAClientWantedSwitchedOffIsMadeSwitchedOff(): void
    {
        $provider = $this->provider([self::none(), $this->echoed(['enable' => false])], prefix: self::PREFIX);

        self::assertFalse($provider->createClient([], new ClientSpec('amir_1', enabled: false))->enabled);
        self::assertFalse($this->panel->params(1)['enable'], 'in the one POST: never on, not for a moment');
    }

    public function testAnyOtherRefusalOfACreateIsNotRetried(): void
    {
        $provider = $this->provider([self::none(), self::json(['msg' => 'User limit reached: you (or an admin above you) reached the max users, active users or total traffic'], 400)], prefix: self::PREFIX);

        $failure = self::failure(static fn() => $provider->createClient([], new ClientSpec('amir_1')));

        self::assertInstanceOf(HiddifyApiException::class, $failure);
        self::assertStringContainsString('سقف', $failure->hint);
        self::assertCount(2, $this->panel->calls());

        // A random UUID another user has (it never happens): refused, not made again.
        $provider = $this->provider([self::none(), self::json(['msg' => 'The user exists'], 400)], prefix: self::PREFIX);
        $failure = self::failure(static fn() => $provider->createClient([], new ClientSpec('amir_1')));
        self::assertInstanceOf(HiddifyApiException::class, $failure);
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertCount(2, $this->panel->calls());
    }

    public function testAnUpdatePatchesTheQuotaTermAndSwitchAtTheUuidFoundThenKept(): void
    {
        $provider = $this->provider([
            self::listOf($this->user()),
            self::json($this->user(['usage_limit_GB' => 50.0, 'start_date' => '2026-12-03', 'package_days' => 59])),
            self::json($this->user(['enable' => false])),
        ], prefix: self::PREFIX);

        $client = $provider->updateClient(new ClientSpec('amir_1', 50 * self::GIB, Expiry::at(new \DateTimeImmutable('2027-01-31 20:30:00 UTC')), telegramId: 42));

        self::assertSame(['GET ' . self::API . '/user/', 'PATCH ' . self::API . '/user/' . self::MINE . '/'], $this->panel->calls());
        self::assertSame(['usage_limit_GB' => 50, 'package_days' => 59, 'start_date' => '2026-12-03', 'mode' => 'no_reset', 'enable' => true, 'comment' => '42', 'telegram_id' => 42], $this->panel->params(1), 'both of the term\'s fields always: before 13 a start date goes only with its days');
        self::assertSame(50 * self::GIB, $client->totalBytes);
        self::assertSame('2027-01-31 20:30:00', $client->expiry->deadline()?->format('Y-m-d H:i:s'), 'a deadline on the panel\'s midnight comes back as it went');

        $this->panel->reset();
        $provider->updateClient(new ClientSpec('amir_1', 50 * self::GIB, Expiry::afterFirstUse(self::DAY), enabled: false));
        self::assertSame(['PATCH ' . self::API . '/user/' . self::MINE . '/'], $this->panel->calls(), 'the UUID kept: no lookup');
        self::assertSame([null, 1, false], [$this->panel->params(0)['start_date'], $this->panel->params(0)['package_days'], $this->panel->params(0)['enable']], 'back to the first connection: start_date null');
    }

    public function testAnUpdateWhoseAnswerIsNotTheUserAndWhoseReadFailsIsAfterTheWriteAndNotPatchedAgain(): void
    {
        $provider = $this->provider([self::listOf($this->user()), self::json([]), self::json(['detail' => [], 'message' => 'User not found'], 404)], prefix: self::PREFIX);

        $failure = self::failure(static fn() => $provider->updateClient(new ClientSpec('amir_1')));

        self::assertInstanceOf(NotFoundException::class, $failure);
        self::assertTrue($failure->mayHaveBeenDone());
        self::assertSame(['GET ' . self::API . '/user/', 'PATCH ' . self::API . '/user/' . self::MINE . '/', 'GET ' . self::API . '/user/' . self::MINE . '/'], $this->panel->calls());
    }

    public function testAKeptUuidThePanelNoLongerKnowsIsLookedForAfreshOnce(): void
    {
        $missing = static fn(): Response => self::json(['detail' => [], 'message' => 'User not found'], 404);
        $provider = $this->provider([self::listOf($this->user()), self::json($this->user())], prefix: self::PREFIX);
        $provider->resetClientTraffic('amir_1');

        // Deleted and made again by hand: another UUID under the same name.
        $this->panel->raw($missing(), self::listOf($this->user(['uuid' => self::OTHER, 'id' => 9])), self::json($this->user(['uuid' => self::OTHER])));
        $this->panel->reset();
        $provider->setClientEnabled('amir_1', false);
        self::assertSame(['PATCH ' . self::API . '/user/' . self::MINE . '/', 'GET ' . self::API . '/user/', 'PATCH ' . self::API . '/user/' . self::OTHER . '/'], $this->panel->calls());

        // Gone altogether: the panel answers an empty list with a 404.
        $this->panel->raw($missing(), self::none());
        $this->panel->reset();
        self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $provider->deleteClient('amir_1')));
        self::assertSame(['DELETE ' . self::API . '/user/' . self::OTHER . '/', 'GET ' . self::API . '/user/'], $this->panel->calls());
    }

    public function testSwitchingResettingAndDeletingPatchTheUserAtItsUuid(): void
    {
        $provider = $this->provider([self::listOf($this->user()), self::json($this->user(['enable' => false])), self::json($this->user()), self::json(['status' => 200, 'msg' => 'ok'])], prefix: self::PREFIX);

        $provider->setClientEnabled('amir_1', false);
        $provider->resetClientTraffic('amir_1');
        $provider->deleteClient('amir_1');

        $path = self::API . '/user/' . self::MINE . '/';
        self::assertSame(['GET ' . self::API . '/user/', 'PATCH ' . $path, 'PATCH ' . $path, 'DELETE ' . $path], $this->panel->calls());
        self::assertSame(['enable' => false], $this->panel->params(1));
        self::assertSame(['current_usage_GB' => 0], $this->panel->params(2));

        // Deleted: its UUID is forgotten, so the next call by its name looks again (a 13.x panel keeps it aside).
        $this->panel->raw(self::listOf($this->user(['deleted' => true])));
        $this->panel->reset();
        self::assertNull($provider->findClient('amir_1'));
        self::assertSame(['GET ' . self::API . '/user/'], $this->panel->calls());
    }

    public function testSwitchingBackOnPastTheAdminsActiveUsersIsRefusedWithWhatToDo(): void
    {
        $provider = $this->provider([self::listOf($this->user(['enable' => false])), self::json(['msg' => 'Active user limit reached: disable another user or raise max active users'], 400)], prefix: self::PREFIX);

        $failure = self::failure(static fn() => $provider->setClientEnabled('amir_1', true));

        self::assertInstanceOf(HiddifyApiException::class, $failure);
        self::assertStringContainsString('کاربر فعال', $failure->hint);
    }

    public function testAClientIsTheUserOfItsNameAtTheUuidKeptForIt(): void
    {
        $user = $this->user(['current_usage_GB' => 0.75, 'usage_limit_GB' => 30.0, 'start_date' => '2026-12-01', 'package_days' => 30, 'enable' => false]);
        $provider = $this->provider([self::listOf($user), self::json($user)], prefix: self::PREFIX);

        $client = $provider->findClient('amir_1');

        self::assertSame(['GET ' . self::API . '/user/'], $this->panel->calls());
        self::assertNotNull($client);
        self::assertSame([0, (int) (0.75 * self::GIB), 30 * self::GIB, false], [$client->uploadBytes, $client->downloadBytes, $client->totalBytes, $client->enabled], 'one total, as download');
        self::assertSame('2026-12-31 20:30:00', $client->expiry->deadline()?->format('Y-m-d H:i:s'));
        self::assertNull($client->online, 'not asked');
        self::assertNull($client->ipLimit, 'Hiddify keeps no device limit');

        // Kept from then on.
        $this->panel->reset();
        self::assertSame('amir_1', $provider->findClient('amir_1')?->name);
        self::assertSame(['GET ' . self::API . '/user/' . self::MINE . '/'], $this->panel->calls());
    }

    /**
     * Several users by one name: the client is the oldest (the lowest id), made before any other by that name — the
     * shop's own, which it made only while none had it. Not one deleted, nor a row whose UUID is no UUID: it would go
     * into the path of every call by that name, with the admin's key.
     */
    public function testOfSeveralUsersByOneNameTheClientIsTheOldest(): void
    {
        $list = self::listOf(
            $this->user(['uuid' => 'a2222222-2222-4222-8222-222222222222', 'id' => 12]),
            $this->user(['uuid' => 'a1111111-1111-4111-8111-111111111111', 'id' => 3]),
            $this->user(['uuid' => 'a3333333-3333-4333-8333-333333333333', 'id' => 2, 'deleted' => true]),
            $this->user(['uuid' => '../../admin_user/1', 'id' => 1]),
            $this->user(['uuid' => 'a4444444-4444-4444-8444-444444444444', 'name' => 'amir_10', 'id' => 0]),
        );
        $provider = $this->provider([$list, self::json($this->user(['uuid' => 'a1111111-1111-4111-8111-111111111111']))], prefix: self::PREFIX);

        self::assertSame(self::PREFIX . '/a1111111-1111-4111-8111-111111111111/', $provider->findClient('amir_1')?->subscriptionUrl, 'the lowest id, not one deleted, malformed or by another name');
        self::assertSame(['GET ' . self::API . '/user/'], $this->panel->calls());

        // Kept from then on.
        $this->panel->reset();
        $provider->findClient('amir_1');
        self::assertSame(['GET ' . self::API . '/user/a1111111-1111-4111-8111-111111111111/'], $this->panel->calls());

        // Ids the panel does not give: the first listed.
        $provider = $this->provider([self::listOf($this->user(['uuid' => self::OTHER, 'id' => null]), $this->user(['id' => null]))], prefix: self::PREFIX);
        self::assertSame(self::PREFIX . '/' . self::OTHER . '/', $provider->findClient('amir_1')?->subscriptionUrl);

        // The UUID kept, renamed by hand or another admin's since, is not this client.
        foreach (['renamed' => self::json($this->user(['name' => 'sara_9'])), 'another admin\'s' => self::json(['msg' => 'You don\'t have permission to access this user'], 403)] as $case => $holder) {
            $provider = $this->provider([self::listOf($this->user()), $holder, self::none()], prefix: self::PREFIX);
            $provider->findClient('amir_1');
            self::assertNull($provider->findClient('amir_1'), $case);
        }
    }

    /**
     * The shop's ali_1 got a new link (id 40), and another bot or an admin made an ali_1 since (id 55): once the UUID
     * kept is gone with its process, every call by the name — a sync, a renewal, a delete — still reaches the shop's.
     */
    public function testARotatedClientStaysTheOneItsNameFindsWhenANewerUserTakesTheName(): void
    {
        $rotated = 'a5555555-5555-4555-8555-555555555555';
        $list = static fn(): Response => self::listOf(
            ['id' => 55, 'uuid' => self::OTHER, 'name' => 'ali_1', 'current_usage_GB' => 9.0, 'enable' => true],
            ['id' => 40, 'uuid' => $rotated, 'name' => 'ali_1', 'current_usage_GB' => 1.0, 'enable' => true],
        );

        $provider = $this->provider([$list()], prefix: self::PREFIX);
        $clients = $provider->listClients();
        self::assertCount(1, $clients);
        self::assertSame([self::PREFIX . '/' . $rotated . '/', self::GIB], [$clients[0]->subscriptionUrl, $clients[0]->downloadBytes], 'the sync reads the shop\'s');

        foreach (['renewal' => static fn(HiddifyProvider $p) => $p->updateClient(new ClientSpec('ali_1')), 'delete' => static fn(HiddifyProvider $p) => $p->deleteClient('ali_1')] as $case => $call) {
            $provider = $this->provider([$list(), self::json(['id' => 40, 'uuid' => $rotated, 'name' => 'ali_1'])], prefix: self::PREFIX);
            $call($provider);
            self::assertStringEndsWith('/user/' . $rotated . '/', $this->panel->calls()[1], $case);
        }
    }

    public function testAnAnswerThatIsNotAUserIsNoClient(): void
    {
        $provider = $this->provider([self::listOf($this->user()), self::json(['uuid' => self::OTHER, 'name' => 'amir_1'])], prefix: self::PREFIX);
        $provider->findClient('amir_1');

        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->findClient('amir_1')), 'another UUID than asked');

        $provider = $this->provider([self::json(['users' => []])], prefix: self::PREFIX);
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->findClient('amir_1')), 'an object for the list');
    }

    public function testPresenceIsTrafficWithinTwoMinutesOnThePanelsClock(): void
    {
        $at = fn(string $tehran): array => $this->user(['last_online' => $tehran]);
        $provider = $this->provider([self::listOf($at('2026-12-03 13:29:00')), self::json($at('2026-12-03 13:20:00')), self::json($at('0001-01-01 00:00:00')), self::json($at('2026-12-03 17:00:00')), self::json($at('2026-12-03 13:29:00'))], prefix: self::PREFIX);

        $now = $provider->findClient('amir_1', presence: true);
        self::assertNotNull($now);
        self::assertTrue($now->online);
        self::assertSame('2026-12-03 09:59:00', $now->lastOnlineAt?->format('Y-m-d H:i:s'));
        self::assertFalse($provider->findClient('amir_1', presence: true)?->online, 'ten minutes ago');

        $never = $provider->findClient('amir_1', presence: true);
        self::assertSame([false, null], [$never->online, $never->lastOnlineAt], 'Hiddify\'s year 1 is never');

        $ahead = $provider->findClient('amir_1', presence: true);
        self::assertSame([null, null], [$ahead->online, $ahead->lastOnlineAt], 'hours ahead: the panel\'s clock is in another zone than the server says');

        self::assertNull($provider->findClient('amir_1')?->online, 'not asked');

        // The edges: two minutes ago, and a minute ahead (a clock a little off).
        foreach (['13:28:00' => true, '13:27:59' => false, '13:31:00' => true, '13:31:01' => null] as $time => $online) {
            $client = $this->provider([self::listOf($at("2026-12-03 {$time}"))], prefix: self::PREFIX)->findClient('amir_1', presence: true);
            self::assertNotNull($client);
            self::assertSame($online, $client->online, $time);
        }
    }

    public function testListClientsIsOneReadOneClientANameTheOldest(): void
    {
        $provider = $this->provider([self::listOf(
            $this->user(['id' => 4]),
            $this->user(['uuid' => self::OTHER, 'id' => 30]),
            $this->user(['uuid' => 'a5555555-5555-4555-8555-555555555555', 'name' => 'sara_2', 'id' => 5, 'current_usage_GB' => 2.0]),
            $this->user(['uuid' => 'a6666666-6666-4666-8666-666666666666', 'name' => 'gone', 'id' => 6, 'deleted' => true]),
            $this->user(['uuid' => '', 'name' => 'broken']),
            $this->user(['uuid' => '../admin_user/1', 'name' => 'odd']),
        )], prefix: self::PREFIX);

        $clients = $provider->listClients();

        self::assertSame(['GET ' . self::API . '/user/'], $this->panel->calls());
        self::assertSame(['amir_1', 'sara_2'], array_map(static fn($client): string => $client->name, $clients));
        self::assertSame(self::PREFIX . '/' . self::MINE . '/', $clients[0]->subscriptionUrl, 'the oldest by that name, not a newer one');
        self::assertSame(2 * self::GIB, $clients[1]->downloadBytes);
        self::assertNull($clients[0]->online);

        // Every name now has its UUID: a call by name needs no lookup.
        $this->panel->raw(self::json($this->user(['uuid' => 'a5555555-5555-4555-8555-555555555555', 'name' => 'sara_2'])));
        $this->panel->reset();
        $provider->resetClientTraffic('sara_2');
        self::assertSame(['PATCH ' . self::API . '/user/a5555555-5555-4555-8555-555555555555/'], $this->panel->calls());

        $provider = $this->provider([self::none()], prefix: self::PREFIX);
        self::assertSame([], $provider->listClients(), 'Hiddify answers none with a 404');
    }

    public function testAQuotaMadeByHandAsZeroIsUsedUpNotUnlimited(): void
    {
        $provider = $this->provider([self::listOf($this->user(['usage_limit_GB' => 0]))], prefix: self::PREFIX);

        self::assertSame(1, $provider->findClient('amir_1')?->totalBytes);
    }

    public function testALinksUuidFindsItsClientAndANameNever(): void
    {
        $mine = self::MINE;
        $read = ['GET ' . self::API . '/user/' . $mine . '/', 'GET ' . self::API . '/user/'];
        // The link's user, then the client its name finds: the same one.
        $found = fn(string $text): ?string => $this->provider([self::json($this->user()), self::listOf($this->user())], prefix: self::PREFIX)->findClientByLink(self::link($text))?->name;

        self::assertSame('amir_1', $found("سرویسم https://hd.example/Us3rP4th/{$mine}/"));
        self::assertSame($read, $this->panel->calls());

        self::assertSame('amir_1', $found("https://cdn.example/Us3rP4th/{$mine}/clash/"), 'a format after it');
        self::assertSame('amir_1', $found('vless://' . strtoupper($mine) . '@hd.example:443?security=reality#amir_1'));
        self::assertSame($read, $this->panel->calls(), 'in lower case');

        // Shadowsocks 2022: the server key, then the user's — its UUID's 32 digits, or its 16 bytes, in base64.
        $userKey = base64_encode(str_replace('-', '', $mine));
        self::assertSame('amir_1', $found('ss://' . base64_encode('2022-blake3-aes-256-gcm:' . base64_encode(str_repeat('k', 32)) . ':' . $userKey) . '@hd.example:443#amir_1'));
        self::assertSame($read, $this->panel->calls());
        $rawKey = base64_encode((string) hex2bin(str_replace('-', '', $mine)));
        self::assertSame('amir_1', $found('ss://2022-blake3-aes-128-gcm:' . rawurlencode(base64_encode(str_repeat('k', 16)) . ':' . $rawKey) . '@hd.example:443#amir_1'));

        // A name is no secret: a link that carries one asks nothing.
        self::assertNull($this->provider([], prefix: self::PREFIX)->findClientByLink(self::link('https://anything.example/Us3rP4th/amir_1234/')));
        self::assertSame([], $this->panel->calls());
    }

    /**
     * Two users named ali: the shop's (id 3) and a newer one (id 12) — the client "ali" is the older. A link to the newer
     * claims nothing, else every later call by the name would reach another customer's user; and the UUID kept for a
     * name stays the one the name finds.
     */
    public function testALinkToAUserItsNameDoesNotFindClaimsNothing(): void
    {
        $older = 'a1111111-1111-4111-8111-111111111111';
        $newer = 'a2222222-2222-4222-8222-222222222222';
        $ali = fn(string $uuid, int $id): array => $this->user(['uuid' => $uuid, 'name' => 'ali', 'id' => $id]);
        $provider = $this->provider([
            self::json($ali($newer, 12)),
            self::listOf($ali($older, 3), $ali($newer, 12)),
            self::json($ali($older, 3)),
        ], prefix: self::PREFIX);

        self::assertNull($provider->findClientByLink(self::link("https://hd.example/Us3rP4th/{$newer}/")));
        self::assertSame(['GET ' . self::API . '/user/' . $newer . '/', 'GET ' . self::API . '/user/'], $this->panel->calls());

        $this->panel->reset();
        $provider->setClientEnabled('ali', false);
        self::assertSame(['PATCH ' . self::API . '/user/' . $older . '/'], $this->panel->calls(), 'the name\'s own, not the link\'s');

        // The client kept for amir_1 stays its own when a link points at another user of that name.
        $provider = $this->provider([self::listOf($this->user()), self::json($this->user(['uuid' => self::OTHER, 'id' => 40])), self::json($this->user()), self::json($this->user())], prefix: self::PREFIX);
        $provider->findClient('amir_1');
        self::assertNull($provider->findClientByLink(self::link('vless://' . self::OTHER . '@hd.example:443')));
        $this->panel->reset();
        $provider->resetClientTraffic('amir_1');
        self::assertSame(['PATCH ' . self::API . '/user/' . self::MINE . '/'], $this->panel->calls());

        // A link to the user its name finds claims it.
        $provider = $this->provider([self::json($ali($older, 3)), self::listOf($ali($newer, 12), $ali($older, 3))], prefix: self::PREFIX);
        self::assertSame(self::PREFIX . '/' . $older . '/', $provider->findClientByLink(self::link("vless://{$older}@hd.example:443"))?->subscriptionUrl);
    }

    public function testALinkNoUserHasIsNoneAndOnlyAFewOfItsUuidsAreAsked(): void
    {
        $missing = static fn(): Response => self::json(['detail' => [], 'message' => 'User not found'], 404);
        $provider = $this->provider([$missing(), self::json(['msg' => 'You don\'t have permission to access this user'], 403), $missing(), $missing()], prefix: self::PREFIX);
        $uuids = ['a1111111-1111-4111-8111-111111111111', 'a2222222-2222-4222-8222-222222222222', 'a3333333-3333-4333-8333-333333333333', 'a4444444-4444-4444-8444-444444444444', 'a5555555-5555-4555-8555-555555555555'];

        self::assertNull($provider->findClientByLink(self::link(implode(' ', array_map(static fn(string $uuid): string => "vless://{$uuid}@hd.example:443", $uuids)))));
        self::assertCount(4, $this->panel->calls(), 'another admin\'s user is not the key\'s to sell; each UUID is a call');
    }

    #[RequiresPhpExtension('sodium')]
    public function testANewLinkIsAFreshUuidWithFreshWireGuardAndSshKeys(): void
    {
        $provider = $this->provider([self::listOf($this->user()), $this->echoed(), $this->echoed()], prefix: self::PREFIX);

        $client = $provider->rotateClientCredentials('amir_1');

        self::assertSame(['GET ' . self::API . '/user/', 'PATCH ' . self::API . '/user/' . self::MINE . '/'], $this->panel->calls());
        $patch = $this->panel->params(1);
        self::assertSame(['uuid', 'wg_pk', 'wg_pub', 'wg_psk', 'ed25519_private_key', 'ed25519_public_key'], array_keys($patch));
        self::assertMatchesRegularExpression(self::UUID4, $patch['uuid']);
        self::assertNotSame(self::MINE, $patch['uuid'], 'a random one: Hiddify checks no clash');
        self::assertSame($patch['wg_pub'], base64_encode(sodium_crypto_scalarmult_base((string) base64_decode($patch['wg_pk'], true))));
        self::assertStringStartsWith('-----BEGIN OPENSSH PRIVATE KEY-----', $patch['ed25519_private_key']);
        self::assertStringStartsWith('ssh-ed25519 ', $patch['ed25519_public_key']);
        self::assertSame(self::PREFIX . '/' . $patch['uuid'] . '/', $client->subscriptionUrl, 'the new link, from the answer');

        // The new UUID is the client's from then on.
        $provider->setClientEnabled('amir_1', false);
        self::assertSame('PATCH ' . self::API . '/user/' . $patch['uuid'] . '/', $this->panel->calls()[2]);
    }

    /** A new link whose answer never came: the client is found at the UUID it has, the new one or the one before. */
    #[RequiresPhpExtension('sodium')]
    public function testANewLinkThatGotNoAnswerLeavesTheClientFoundAtTheUuidItHas(): void
    {
        [$timeout] = PanelFailures::all()['timed out once sent'];
        foreach (['taken' => self::OTHER, 'not taken' => self::MINE] as $case => $uuid) {
            $provider = $this->provider([self::listOf($this->user())], prefix: self::PREFIX);
            PanelFailures::queue($this->panel, $timeout);
            self::assertTrue(self::failure(static fn() => $provider->rotateClientCredentials('amir_1'))->mayHaveBeenDone(), $case);

            $now = $this->user(['uuid' => $uuid]);
            $this->panel->raw(...($case === 'taken' ? [self::json(['detail' => [], 'message' => 'User not found'], 404), self::listOf($now)] : [self::json($now)]));

            self::assertSame(self::PREFIX . "/{$uuid}/", $provider->findClient('amir_1')?->subscriptionUrl, $case);
        }
    }

    #[RequiresPhpExtension('sodium')]
    public function testNoNewLinkWhileTheShopKnowsNoneOfThePanels(): void
    {
        // An admin before 14 is told no user path: the old link would stop, and no new one could be given.
        $provider = $this->provider([self::json(['version' => '13.0.3']), self::json(['mode' => 'admin', 'uuid' => self::KEY])]);

        self::assertInstanceOf(ProviderException::class, self::failure(static fn() => $provider->rotateClientCredentials('amir_1')));
        self::assertSame(['GET ' . self::INFO, 'GET ' . self::API . '/me/'], $this->panel->calls(), 'nothing changed');
    }

    /**
     * GET all-configs of the user API (configs_api.py AllConfigsAPI), under where the customer's links start — the
     * server's prefix here —, as the user itself: its UUID the key, never the admin's. Only its rows of the category
     * "config" — of none, as older panels give them, those that name a protocol — are configs; the subscription rows (web
     * addresses, an app's installer link), a row that carries an error and a pseudo-config (a node's info on a loopback)
     * are not.
     */
    public function testConfigsAreAskedOfTheUserApiAsTheUserUnderWhereItsLinksStart(): void
    {
        $vless = 'vless://' . self::MINE . '@hd.example:443?security=reality&type=tcp&sni=www.example.org&pbk=pUbK3y#amir_1%20vless%20reality';
        $trojan = 'trojan://' . self::MINE . '@cdn.example:443?security=tls&type=ws&host=cdn.example#amir_1%20trojan%20ws';
        $ss = 'ss://' . base64_encode('2022-blake3-aes-256-gcm:c2VydmVy:' . base64_encode(hex2bin(str_replace('-', '', self::MINE)) ?: '')) . '@hd.example:8443#amir_1%20ss';
        $provider = $this->provider([self::listOf($this->user()), self::json([
            ['name' => 'Auto', 'domain' => 'ALL', 'link' => self::PREFIX . '/' . self::MINE . '/auto/?asn=unknown#amir_1', 'protocol' => '', 'transport' => '', 'security' => '', 'type' => '', 'category' => 'subscription'],
            ['name' => 'Full Xray', 'domain' => 'ALL', 'link' => self::PREFIX . '/' . self::MINE . '/xray/?asn=unknown#amir_1', 'protocol' => '', 'transport' => '', 'security' => '', 'type' => '', 'category' => 'subscription'],
            ['name' => 'vless reality hd.example', 'domain' => 'direct', 'link' => $vless, 'protocol' => 'vless', 'transport' => 'tcp', 'security' => 'reality', 'type' => 'hd.example', 'category' => 'config'],
            ['name' => 'Wireguard', 'domain' => 'Wireguard', 'link' => self::PREFIX . '/' . self::MINE . '/wireguard/#amir_1', 'protocol' => '', 'transport' => '', 'security' => '', 'type' => '', 'category' => 'subscription'],
            ['name' => 'trojan ws CDN', 'domain' => 'cdn', 'link' => $trojan, 'protocol' => 'trojan', 'transport' => 'WS', 'security' => 'tls', 'type' => 'cdn.example', 'category' => 'config'],
            ['name' => 'broken', 'domain' => 'direct', 'link' => 'Error: template failed to render', 'protocol' => 'vless', 'transport' => '', 'security' => '', 'type' => '', 'category' => 'config'],
            ['name' => 'info', 'domain' => 'Node', 'link' => 'socks://127.0.0.1:1080#Days%20left%3A%2030', 'protocol' => 'socks', 'transport' => '', 'security' => '', 'type' => '127.0.0.1', 'category' => 'config'],
            ['name' => 'shadowsocks hd.example', 'domain' => 'direct', 'link' => $ss, 'protocol' => 'ss', 'transport' => '', 'security' => '', 'type' => 'hd.example'],
            ['name' => 'trojan ws CDN', 'domain' => 'cdn', 'link' => str_replace('%20ws', '%20sub', $trojan), 'protocol' => 'trojan', 'transport' => 'WS', 'security' => 'tls', 'type' => 'cdn.example', 'category' => 'subscription'],
        ])], prefix: self::PREFIX);

        self::assertSame([$vless, $trojan, $ss], $provider->configsOf('amir_1'));
        self::assertSame(['GET ' . self::API . '/user/', 'GET /Us3rP4th/api/v2/user/all-configs/'], $this->panel->calls(), 'the user read by the admin API, then its configs by the user API — never its UUID in a path');
        $asked = $this->panel->request(1);
        self::assertSame('sub.example.com', $asked->getUri()->getHost(), 'where its links start, never the admin\'s address');
        self::assertSame(self::MINE, $asked->getHeaderLine('Hiddify-API-Key'), 'the user\'s own UUID');
        self::assertStringNotContainsString(self::KEY, (string) json_encode($asked->getHeaders()), 'the admin\'s key goes nowhere near the user API');
        self::assertStringStartsWith('Amo-Connector/', $asked->getHeaderLine('User-Agent'), 'no word of Hiddify\'s bot list');

        // An older panel's rows, without a category: a config's names its protocol, a subscription's — an app's installer
        // link too, and one that looks like a config (Shadowrocket's sub://, its address in base64) — none.
        $provider = $this->provider([self::listOf($this->user()), self::json([
            ['name' => 'Auto', 'domain' => 'ALL', 'link' => self::PREFIX . '/' . self::MINE . '/auto/#amir_1', 'protocol' => '', 'transport' => '', 'security' => '', 'type' => ''],
            ['name' => 'Shadowrocket', 'domain' => 'ALL', 'link' => 'sub://' . base64_encode(self::PREFIX . '/' . self::MINE . '/all.txt') . '#amir_1', 'protocol' => '', 'transport' => '', 'security' => '', 'type' => ''],
            ['name' => 'Hiddify', 'domain' => 'ALL', 'link' => 'hiddify://import/' . self::PREFIX . '/' . self::MINE . '/#amir_1', 'protocol' => '', 'transport' => '', 'security' => '', 'type' => ''],
            ['name' => 'Clash Meta', 'domain' => 'ALL', 'link' => 'clashmeta://install-config?url=' . rawurlencode(self::PREFIX . '/' . self::MINE . '/clash/meta/all.yml') . '&name=amir_1', 'protocol' => '', 'transport' => '', 'security' => '', 'type' => ''],
            ['name' => 'Clash', 'domain' => 'ALL', 'link' => 'clash://install-config?url=' . self::PREFIX . '/' . self::MINE . '/clash/all.yml&name=amir_1', 'protocol' => '', 'transport' => '', 'security' => '', 'type' => '', 'category' => ''],
            ['name' => 'Singbox', 'domain' => 'ALL', 'link' => 'sing-box://import-remote-profile?url=' . self::PREFIX . '/' . self::MINE . '/singbox/#amir_1', 'transport' => '', 'security' => '', 'type' => ''],
            ['name' => 'vless reality hd.example', 'domain' => 'direct', 'link' => $vless, 'protocol' => 'vless', 'transport' => 'tcp', 'security' => 'reality', 'type' => 'hd.example'],
        ])], prefix: self::PREFIX);
        self::assertSame([$vless], $provider->configsOf('amir_1'));

        // None at all, and an answer that is no list.
        $provider = $this->provider([self::listOf($this->user()), self::json([])], prefix: self::PREFIX);
        self::assertSame([], $provider->configsOf('amir_1'));
        $provider = $this->provider([self::listOf($this->user()), self::json(['msg' => 'ok'])], prefix: self::PREFIX);
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->configsOf('amir_1')));
    }

    /** Without a prefix, the start the panel tells (14.x's users page) — the same the customer's link has. */
    public function testConfigsAreAskedWhereThePanelSaysItsLinksStart(): void
    {
        $provider = $this->provider([
            self::listOf($this->user()),
            self::json(['version' => '14.2.0']),
            self::json(['users' => [], 'link_domains' => [['domain' => 'hd.example', 'kind' => 'current', 'base' => 'https://hd.example/Us3rP4th/']]]),
            self::json([['name' => 'vless', 'domain' => 'direct', 'link' => 'vless://' . self::MINE . '@hd.example:443?security=tls#amir_1', 'protocol' => 'vless', 'transport' => 'tcp', 'security' => 'tls', 'type' => 'hd.example', 'category' => 'config']]),
        ]);

        self::assertSame(['vless://' . self::MINE . '@hd.example:443?security=tls#amir_1'], $provider->configsOf('amir_1'));
        self::assertSame(['GET ' . self::API . '/user/', 'GET ' . self::INFO, 'GET ' . self::API . '/users/', 'GET /Us3rP4th/api/v2/user/all-configs/'], $this->panel->calls());
        self::assertSame('hd.example', $this->panel->request(3)->getUri()->getHost());

        // An admin before 14 is told no start: there is no user API to ask.
        $provider = $this->provider([self::listOf($this->user()), self::json(['version' => '13.0.3']), self::json(['mode' => 'admin', 'uuid' => self::KEY])]);
        $failure = self::failure(static fn() => $provider->configsOf('amir_1'));
        self::assertFalse($failure->unavailable(), 'nothing wrong with the panel');
        self::assertSame(['GET ' . self::API . '/user/', 'GET ' . self::INFO, 'GET ' . self::API . '/me/'], $this->panel->calls());
    }

    /** Hiddify gives a switched-off or used-up user its real configs: only an active one's are given. */
    public function testConfigsOfAUserThatIsNotActiveAreNone(): void
    {
        foreach (['switched off' => ['enable' => false], 'out of time or traffic' => ['is_active' => false]] as $case => $overrides) {
            $provider = $this->provider([self::listOf($this->user($overrides))], prefix: self::PREFIX);
            self::assertSame([], $provider->configsOf('amir_1'), $case);
            self::assertSame(['GET ' . self::API . '/user/'], $this->panel->calls(), "{$case}: not asked");
        }

        // A panel that says no `is_active`: its switch alone.
        $user = $this->user();
        unset($user['is_active']);
        $provider = $this->provider([self::listOf($user), self::json([])], prefix: self::PREFIX);
        self::assertSame([], $provider->configsOf('amir_1'));
        self::assertCount(2, $this->panel->calls());
    }

    public function testConfigsOfAUserThePanelDoesNotHaveAreNotFound(): void
    {
        $provider = $this->provider([self::none()], prefix: self::PREFIX);

        self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $provider->configsOf('amir_1')));
        self::assertSame(['GET ' . self::API . '/user/'], $this->panel->calls());
    }

    /**
     * A read where the links start that times out is the server's failure as any timeout is — the server left alone for
     * a while, so no look waits the timeout out again —, with what to check there.
     */
    public function testATimeoutWhereTheLinksStartLeavesTheServerAloneWithWhatToCheck(): void
    {
        $provider = $this->provider([self::listOf($this->user())], prefix: self::PREFIX);
        $this->panel->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $failure = self::failure(static fn() => $provider->configsOf('amir_1'));

        self::assertInstanceOf(ConnectionException::class, $failure);
        self::assertSame(ConnectionFailure::Timeout, $failure->failure);
        self::assertTrue($failure->unavailable(), 'the server is left alone for it');
        self::assertStringContainsString('«آدرس اشتراک»', $failure->hint);
    }

    /**
     * Where the links start reaching no user API of this panel's — the UUID unknown there (401), the decoy site, a path
     * that is no user path, nothing taking the connection there, a proxy's error page, a redirect (https for http) — is
     * said so about that read alone, with what to check: the admin API works.
     */
    public function testAStartOfTheLinksThatIsNotThisPanelsIsSaidSoAboutThatReadAlone(): void
    {
        $answers = [
            'the UUID unknown there' => [self::json(['msg' => 'Unauthorized'], 401), 'به همین پنل نمی‌رسد'],
            'the decoy site' => [new Response(200, ['Content-Type' => 'text/html'], '<html><body><h1>Welcome to our blog</h1></body></html>'), 'به همین پنل نمی‌رسد'],
            'no user path' => [self::json(['msg' => 'invalid request'], 400), 'به همین پنل نمی‌رسد'],
            'nothing taking the connection' => [PanelFailures::curl('cURL error 7: Failed to connect to sub.example.com port 443 after 4 ms: Connection refused'), 'به همین پنل نمی‌رسد'],
            'a proxy\'s error page' => [new Response(502, ['Content-Type' => 'text/html'], '<html><body><h1>502 Bad Gateway</h1></body></html>'), 'به همین پنل نمی‌رسد'],
            'a redirect' => [new Response(301, ['Location' => 'https://sub.example.com/Us3rP4th/api/v2/user/all-configs/']), "\u{2068}https\u{2069} به جای \u{2068}http\u{2069}"],
        ];
        foreach ($answers as $case => [$answer, $hint]) {
            $provider = $this->provider([self::listOf($this->user())], prefix: self::PREFIX);
            $answer instanceof Response ? $this->panel->raw($answer) : $this->panel->refuse($answer);
            $failure = self::failure(static fn() => $provider->configsOf('amir_1'));

            self::assertInstanceOf(HiddifyApiException::class, $failure, $case);
            self::assertFalse($failure->unavailable(), "{$case}: the server is not left alone for it");
            self::assertStringContainsString('«آدرس اشتراک»', $failure->hint, $case);
            self::assertStringContainsString($hint, $failure->hint, $case);
            self::assertStringNotContainsString(self::MINE, $failure->getMessage(), "{$case}: the customer's UUID masked");
        }
    }

    /**
     * The user at the UUID the request this answers sent — its body's (one minted in the call, unknown beforehand), else
     * its path's —, `$overrides` on it: what Hiddify answers a write with.
     *
     * @param array<string, mixed> $overrides
     */
    private function echoed(array $overrides = []): Response
    {
        $done = false;

        return new Response(200, ['Content-Type' => 'application/json'], new PumpStream(function () use (&$done, $overrides): string|false {
            if ($done) {
                return false;
            }
            $done = true;
            $request = $this->panel->request(count($this->panel->history) - 1);
            $body = json_decode((string) $request->getBody(), true);
            $uuid = is_array($body) && is_string($body['uuid'] ?? null)
                ? $body['uuid']
                : (preg_match('#/user/([0-9a-f-]{36})/\z#', $request->getUri()->getPath(), $match) === 1 ? $match[1] : self::MINE);

            return (string) json_encode($this->user(['uuid' => $uuid] + $overrides));
        }));
    }

    /** The UUID the n-th request sent: one the call minted. */
    private function minted(int $index): string
    {
        $uuid = $this->panel->params($index)['uuid'] ?? null;

        return is_string($uuid) ? $uuid : self::fail("Request #{$index} sent no UUID.");
    }

    /**
     * @param list<Response> $responses
     */
    private function provider(array $responses, ?string $prefix = null, string $base = self::BASE): HiddifyProvider
    {
        $this->panel = new FakePanel();
        $this->panel->raw(...$responses);
        $connection = new PanelConnection($base, subscriptionUrl: $prefix);

        return new HiddifyProvider(
            new HiddifyClient(new PanelHttp($this->panel->client(), new NullLogger()), $connection, new PanelCredentials(AuthMode::Token, token: self::KEY)),
            $connection,
            new \DateTimeZone('Asia/Tehran'),
        );
    }

    /**
     * A user as Hiddify answers one: amir_1, 30 GiB waiting 30 days for its first connection.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function user(array $overrides = []): array
    {
        return $overrides + [
            'id' => 1,
            'uuid' => self::MINE,
            'name' => 'amir_1',
            'usage_limit_GB' => 30.0,
            'package_days' => 30,
            'mode' => 'no_reset',
            'start_date' => null,
            'current_usage_GB' => 0.0,
            'last_online' => '0001-01-01 00:00:00',
            'last_reset_time' => '2026-12-03',
            'comment' => null,
            'added_by_uuid' => self::KEY,
            'telegram_id' => null,
            'ed25519_private_key' => '-----BEGIN OPENSSH PRIVATE KEY-----',
            'ed25519_public_key' => 'ssh-ed25519 AAAA',
            'wg_pk' => 'c2VjcmV0',
            'wg_pub' => 'cHVibGlj',
            'wg_psk' => 'cHNr',
            'lang' => 'fa',
            'enable' => true,
            'is_active' => true,
        ];
    }

    /** @param array<string, mixed> ...$users */
    private static function listOf(array ...$users): Response
    {
        return self::json(array_values($users));
    }

    /** Hiddify's answer to a list of no users: a 404. */
    private static function none(): Response
    {
        return self::json(['msg' => 'You have no user'], 404);
    }

    private static function json(mixed $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    private static function link(string $text): ClientLink
    {
        return ClientLink::find($text) ?? self::fail("No link in: {$text}");
    }
}
