<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\NxPanel;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\NxPanel\NxPanelApiException;
use App\Modules\Providers\Drivers\NxPanel\NxPanelDriver;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Enums\CoreState;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Carbon;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;
use Tests\TestCase;

/**
 * The generic ProviderInterface on NX-Panel: its users by name through a search paged to the exact name, then by the id
 * it keeps — read again and held to the name before each write —; its templates, named explicitly; its term both ways;
 * an Idempotency-Key new to each create; a link renewed only once the panel's link is seen to follow it, and put back
 * when its credentials are refused; a link claimed by one of the user's secrets alone, within a few of the token's
 * calls; and its token's scopes, release and calls per minute.
 */
final class NxPanelProviderTest extends TestCase
{
    use CatchesPanelFailures;

    private const TOKEN = 'nxt_4f9a1c7e2b8d6a3f5e0c9b7a1d2e4f6a8c0b3d5e';
    private const NOW = '2026-12-03 10:00:00';
    private const MONTH = 30 * 86400;
    private const GIB = 1024 ** 3;
    private const UUID = 'b1c0e3f4-1234-4abc-8def-0123456789ab';
    private const SUB_ID = 'a1b2c3d4e5f60718';
    private const SUB_TOKEN = 'tK9mQ2xW7pL4vB8n';

    /** What a rotation's answers carry for the subscription id it sent (provider()). */
    private const NEW_SUB_ID = 'NEWSUBID00000000';

    private FakePanel $panel;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(new Carbon(self::NOW, 'UTC'));
    }

    public function testTheConnectionTestReadsTheTokenHoldsItsScopesAndThePanelsRelease(): void
    {
        $cases = [
            'unrestricted' => [],
            'the three the shop calls' => ['users:read', 'users:write', 'templates:read', 'stats:read'],
            'a write covers its read' => ['users:write', 'templates:read'],
        ];
        foreach ($cases as $case => $scopes) {
            $provider = $this->provider([self::json(200, self::me($scopes)), self::json(200, self::info('v0.2.1'))]);

            $provider->testConnection();

            self::assertSame(['GET /api/v1/me', 'GET /api/v1/panel/info'], $this->sent(), $case);
        }

        $provider = $this->provider([self::json(200, self::me(['users:read', 'nodes:read']))]);
        try {
            $provider->testConnection();
            self::fail('the token cannot make a user');
        } catch (AuthenticationException $e) {
            self::assertSame(AuthenticationFailure::Scope, $e->failure);
            self::assertSame('Missing scope: users:write, templates:read', $e->panelMessage);
            self::assertStringStartsWith("توکن \u{2068}API\u{2069} دسترسی users:write، templates:read را ندارد؛", $e->hint);
            self::assertSame(['GET /api/v1/me'], $this->sent(), 'refused before anything else is asked');
        }
    }

    public function testAPanelOlderThanTheFloorIsRefusedAndOneThatCannotSayIsLetThrough(): void
    {
        $provider = $this->provider([self::json(200, self::me([])), self::json(200, self::info('0.0.2'))]);
        try {
            $provider->testConnection();
            self::fail('a Nexora-era panel');
        } catch (NxPanelApiException $e) {
            self::assertStringContainsString('0.0.2', $e->hint);
            self::assertStringContainsString('0.1.0', $e->hint);
            self::assertTrue($e->unavailable());
            self::assertFalse($e->mayHaveBeenDone());
        }

        foreach (['0.1.0', '0.1.0-rc2', 'v0.1.1'] as $version) {
            $this->provider([self::json(200, self::me([])), self::json(200, self::info($version))])->testConnection();
        }

        // A token that may not read the panel's readout, a release without numbers, a readout that fails: unknown, let through.
        $unknown = [
            'no scope for it' => self::json(403, ['error' => 'token scope does not cover GET /api/panel/info']),
            'a role that may not' => self::json(403, ['error' => 'forbidden']),
            'a development build' => self::json(200, self::info('dev')),
            'its backup readout failing' => self::json(500, ['error' => 'backup directory unreadable']),
        ];
        foreach ($unknown as $case => $answer) {
            $provider = $this->provider([self::json(200, self::me([])), $answer]);
            $provider->testConnection();
            self::assertCount(2, $this->panel->calls(), $case);
        }
    }

    public function testARefusedTokenFailsTheTestAsTheAuthenticationItIs(): void
    {
        $provider = $this->provider([self::json(401, ['error' => 'invalid token'])]);

        $this->expectException(AuthenticationException::class);
        $provider->testConnection();
    }

    public function testTheStatusIsThePanelHostsMemoryDiskAndUptimeWithoutACpuLoad(): void
    {
        $status = $this->provider([self::json(200, self::info('v0.2.1'))])->status();

        self::assertSame(['GET /api/v1/panel/info'], $this->sent());
        self::assertNull($status->cpuPercent, 'a load average is no CPU load');
        self::assertSame([3 * self::GIB, 8 * self::GIB, 20 * self::GIB, 80 * self::GIB, 86400], [$status->memoryUsedBytes, $status->memoryTotalBytes, $status->diskUsedBytes, $status->diskTotalBytes, $status->uptimeSeconds]);
        self::assertSame(CoreState::Unknown, $status->coreState, 'its cores run on its nodes');

        $this->expectException(UnsupportedOperationException::class);
        $this->provider([self::json(403, ['error' => 'token scope does not cover GET /api/panel/info'])])->status();
    }

    public function testTheInboundsAreItsTemplatesKeyedByIdAndTitledByName(): void
    {
        $provider = $this->provider([self::json(200, self::page([
            ['id' => 3, 'name' => 'Germany', 'remark' => '', 'inbounds' => [['id' => 1, 'tag' => 'vless-reality', 'type' => 'vless'], ['id' => 2, 'tag' => 'hy2', 'type' => 'hysteria2']], 'endpoints' => []],
            ['id' => 4, 'name' => '', 'remark' => 'WireGuard only', 'inbounds' => [], 'endpoints' => [['id' => 9, 'tag' => 'wg', 'type' => 'wireguard']]],
            ['id' => 5, 'name' => 'Empty', 'remark' => '', 'inbounds' => [], 'endpoints' => []],
        ]))]);

        $inbounds = $provider->listInbounds();

        self::assertSame(['GET /api/v1/templates'], $this->sent());
        self::assertSame('limit=1000&offset=0', $this->panel->request(0)->getUri()->getQuery(), 'a list answers 100 unless asked for more');
        self::assertSame(['3', '4', '5'], array_map(static fn($inbound): string => $inbound->key, $inbounds));
        [$de, $wg, $empty] = $inbounds;
        self::assertSame(['Germany', 'vless-reality, hy2', true], [$de->remark, $de->tag, $de->enabled]);
        self::assertSame(['WireGuard only', true], [$wg->remark, $wg->enabled], 'no name: its remark; an endpoint serves users too');
        self::assertFalse($empty->enabled, 'gives a user nothing');
        self::assertSame([null, null, 0], [$de->protocol, $de->port, $de->clientCount], 'what a template does not say is not made up');
    }

    public function testThePanelAlwaysServesSubscriptionsWithoutBeingAsked(): void
    {
        self::assertTrue($this->provider([])->servesSubscriptions());
        self::assertSame([], $this->panel->calls());
    }

    public function testANewUserIsPostedOnItsTemplatesNamedExplicitly(): void
    {
        $provider = $this->provider([self::json(200, self::user())]);

        $client = $provider->createClient(['3', '4', '3'], new ClientSpec(
            name: 'amir_1',
            totalBytes: 30 * self::GIB,
            expiry: Expiry::afterFirstUse(self::MONTH),
            ipLimit: 2,
            telegramId: 42,
            comment: '42 | amir',
        ));

        self::assertSame(['POST /api/v1/users'], $this->sent(), 'the answer is the user, its link included');
        self::assertSame([
            'name' => 'amir_1',
            'enable' => true,
            'volume' => 30 * self::GIB,
            'ipLimit' => 2,
            'allTemplates' => false,
            'templateIds' => [3, 4],
            'expiry' => 0,
            'duration' => self::MONTH,
            'desc' => '42 | amir',
            'contact' => ['telegram_id' => '42'],
        ], $this->panel->params(0), 'its templates named, never left out (that is every template); no credentials (the panel mints them); no remark (no note)');

        self::assertSame('amir_1', $client->name);
        self::assertTrue($client->enabled);
        self::assertSame([30 * self::GIB, 0, 0, 2], [$client->totalBytes, $client->uploadBytes, $client->downloadBytes, $client->ipLimit]);
        self::assertSame(self::MONTH, $client->expiry->pendingSeconds());
        self::assertSame('https://sub.example.com/sub/' . self::SUB_ID, $client->subscriptionUrl);
        self::assertNull($client->online);
    }

    public function testEachCreateCarriesAnIdempotencyKeyOfItsOwn(): void
    {
        $provider = $this->provider([self::json(200, self::user()), self::json(200, self::user(['id' => 8, 'name' => 'amir_2']))]);

        $provider->createClient(['3'], new ClientSpec('amir_1'));
        $provider->createClient(['3'], new ClientSpec('amir_2'));

        $first = $this->panel->request(0)->getHeaderLine('Idempotency-Key');
        $second = $this->panel->request(1)->getHeaderLine('Idempotency-Key');
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\z/', $first);
        self::assertNotSame($first, $second, 'never one of a name: the panel would replay an old answer after a delete');

        // Made again under the same name (deleted in between): a key of its own still.
        $this->panel->raw(self::json(200, self::user()));
        $provider->createClient(['3'], new ClientSpec('amir_1'));
        self::assertNotSame($first, $this->panel->request(2)->getHeaderLine('Idempotency-Key'));
    }

    public function testADeadlineIsUnixSecondsAndNoTermIsNeither(): void
    {
        $deadline = new \DateTimeImmutable('2030-01-01 00:00:00', new \DateTimeZone('UTC'));
        $provider = $this->provider([
            self::json(200, self::user(['expiry' => $deadline->getTimestamp(), 'duration' => 0])),
            self::json(200, self::user(['id' => 8, 'name' => 'amir_2', 'expiry' => 0, 'duration' => 0, 'enable' => false, 'disabledReason' => 'manual'])),
        ]);

        $fixed = $provider->createClient(['3'], new ClientSpec('amir_1', expiry: Expiry::at($deadline)));
        $never = $provider->createClient(['3'], new ClientSpec('amir_2', enabled: false));

        self::assertSame([$deadline->getTimestamp(), 0], [$this->panel->params(0)['expiry'], $this->panel->params(0)['duration']]);
        self::assertEquals($deadline, $fixed->expiry->deadline());
        self::assertSame([0, 0, false], [$this->panel->params(1)['expiry'], $this->panel->params(1)['duration'], $this->panel->params(1)['enable']], 'made switched off: NX-Panel takes either');
        self::assertArrayNotHasKey('desc', $this->panel->params(1), 'nothing to say leaves the note alone');
        self::assertArrayNotHasKey('contact', $this->panel->params(1));
        self::assertSame([null, null, false], [$never->expiry->deadline(), $never->expiry->pendingSeconds(), $never->enabled]);
    }

    public function testATermReadsBackAsThePanelHasIt(): void
    {
        $started = self::user(['duration' => self::MONTH, 'activatedAt' => strtotime('2026-12-01 10:00:00 UTC'), 'expiry' => strtotime('2026-12-31 10:00:00 UTC')]);
        $waiting = self::user(['duration' => self::MONTH, 'activatedAt' => 0, 'expiry' => strtotime('2027-01-02 10:00:00 UTC')]);
        $provider = $this->provider([self::json(200, self::page([$started])), self::json(200, $waiting), self::json(200, self::user(['expiry' => 0, 'duration' => 0]))]);

        [$started, $waiting, $never] = [$provider->findClient('amir_1')?->expiry, $provider->findClient('amir_1')?->expiry, $provider->findClient('amir_1')?->expiry];

        self::assertSame(strtotime('2026-12-31 10:00:00 UTC'), $started?->deadline()?->getTimestamp(), 'started: the deadline its first connection set');
        self::assertSame(self::MONTH, $waiting?->pendingSeconds(), 'waiting: its length, whatever its provisional date');
        self::assertSame([null, null], [$never?->deadline(), $never?->pendingSeconds()]);
    }

    public function testAnAnswerWithoutTheLinkIsReadAgainAndOneWithoutTheIdLooksTheNameUp(): void
    {
        $bare = self::user();
        unset($bare['subUrl']);
        $provider = $this->provider([self::json(200, $bare), self::json(200, self::user())]);
        self::assertSame('https://sub.example.com/sub/' . self::SUB_ID, $provider->createClient(['3'], new ClientSpec('amir_1'))->subscriptionUrl);
        self::assertSame(['POST /api/v1/users', 'GET /api/v1/users/7'], $this->sent());

        $provider = $this->provider([self::json(200, []), self::json(200, self::page([self::user(['id' => 70, 'name' => 'amin_1', 'desc' => 'a friend of amir_1']), self::user()])), self::json(200, self::user())]);
        self::assertSame('amir_1', $provider->createClient(['3'], new ClientSpec('amir_1'))->name);
        self::assertSame(['POST /api/v1/users', 'GET /api/v1/users', 'GET /api/v1/users/7'], $this->sent());
        self::assertSame('q=amir_1&sort=name&order=asc&limit=1000&offset=0', $this->panel->request(1)->getUri()->getQuery());
    }

    public function testAReadThatFailsAfterThePanelTookTheUserIsAFailureAfterTheWrite(): void
    {
        $bare = self::user();
        unset($bare['subUrl']);
        $provider = $this->provider([self::json(200, $bare), new Response(502, [], '')]);

        try {
            $provider->createClient(['3'], new ClientSpec('amir_1'));
            self::fail('the read failed');
        } catch (ProviderException $e) {
            self::assertTrue($e->mayHaveBeenDone());
        }
    }

    /** A success cut short may be the user made: whoever asked looks for it before making another (and a second, unrecorded). */
    public function testACreateAnsweredWithASuccessCutShortMayHaveBeenDone(): void
    {
        $provider = $this->provider([new Response(200, ['Content-Type' => 'application/json'], '{"id":7,"name":"amir_1","config":{"uuid":"b1c0e3f4')]);

        try {
            $provider->createClient(['3'], new ClientSpec('amir_1'));
            self::fail('the answer was cut short');
        } catch (UnexpectedResponseException $e) {
            self::assertTrue($e->mayHaveBeenDone());
            self::assertSame(['POST /api/v1/users'], $this->sent());
        }
    }

    public function testATakenNameIsTheConflictTheShopTriesTheNextNameFor(): void
    {
        $provider = $this->provider([self::json(400, ['error' => 'UNIQUE constraint failed: users.name'])]);

        try {
            $provider->createClient(['3'], new ClientSpec('amir_1'));
            self::fail('taken');
        } catch (NxPanelApiException $e) {
            self::assertSame(409, $e->httpStatus);
            self::assertFalse($e->mayHaveBeenDone());
        }
    }

    public function testATemplateKeyThatIsNoIdOrNoneIsACallerMistake(): void
    {
        foreach ([['vless'], ['0'], []] as $keys) {
            try {
                $this->provider([])->createClient($keys, new ClientSpec('amir_1'));
                self::fail('no template id: ' . json_encode($keys));
            } catch (\InvalidArgumentException) {
                self::assertSame([], $this->panel->calls());
            }
        }
    }

    public function testAnUpdateReadsTheUserThenPatchesItsSwitchLimitsTermAndContacts(): void
    {
        $deadline = new \DateTimeImmutable('2030-01-01 00:00:00', new \DateTimeZone('UTC'));
        $provider = $this->provider([
            self::json(200, self::page([self::user(['id' => 70, 'name' => 'amin_1', 'desc' => 'a friend of amir_1']), self::user(['contact' => ['telegram_id' => '41', 'phone' => '+989120000000']])])),
            self::json(200, self::user(['volume' => 50 * self::GIB, 'expiry' => $deadline->getTimestamp(), 'duration' => 0])),
        ]);

        $client = $provider->updateClient(new ClientSpec('amir_1', 50 * self::GIB, Expiry::at($deadline), ipLimit: 3, telegramId: 42, comment: '42 | amir'));

        self::assertSame(['GET /api/v1/users', 'PATCH /api/v1/users/7'], $this->sent(), 'the answer of the PATCH is the user: no read after');
        self::assertSame([
            'enable' => true,
            'volume' => 50 * self::GIB,
            'ipLimit' => 3,
            'expiry' => $deadline->getTimestamp(),
            'duration' => 0,
            'desc' => '42 | amir',
            'contact' => ['phone' => '+989120000000', 'telegram_id' => '42'],
        ], $this->panel->params(1), 'a deadline with no length (one left would be counted over it); the other contacts kept, as a PATCH replaces them whole');
        self::assertSame([50 * self::GIB, $deadline->getTimestamp()], [$client->totalBytes, $client->expiry->deadline()?->getTimestamp()]);

        // The id kept: read by it, then patched.
        $this->panel->raw(self::json(200, self::user(['contact' => ['telegram_id' => '42']])), self::json(200, self::user()));
        $this->panel->reset();
        $provider->updateClient(new ClientSpec('amir_1', enabled: false, telegramId: 42));
        self::assertSame(['GET /api/v1/users/7', 'PATCH /api/v1/users/7'], $this->sent());
        self::assertSame(['enable' => false, 'volume' => 0, 'ipLimit' => 0, 'expiry' => 0, 'duration' => 0], $this->panel->params(1), 'its contacts as they were: not sent');
    }

    public function testAnUpdateSwitchesOffAnAutomaticResetTheUserHad(): void
    {
        $provider = $this->provider([self::json(200, self::page([self::user(['autoReset' => true, 'resetDays' => 30])])), self::json(200, self::user())]);

        $provider->updateClient(new ClientSpec('amir_1', telegramId: 42));

        self::assertFalse($this->panel->params(1)['autoReset'] ?? null, 'the quota is once a term');
    }

    /** A user answered without its id is no address: user 0's 404 would read as a client gone, a delete as done. */
    public function testAUserWithoutItsIdIsNeverWrittenTo(): void
    {
        $provider = $this->provider([self::json(200, self::page([self::user(['id' => null])]))]);

        try {
            $provider->deleteClient('amir_1');
            self::fail('no id to delete by');
        } catch (UnexpectedResponseException $e) {
            self::assertFalse($e->mayHaveBeenDone());
            self::assertSame(['GET /api/v1/users'], $this->sent());
        }
    }

    public function testACustomerWithoutATelegramIdLeavesNoneOfTheOneBefore(): void
    {
        $provider = $this->provider([self::json(200, self::page([self::user(['contact' => ['telegram_id' => '41']])])), self::json(200, self::user())]);

        $provider->updateClient(new ClientSpec('amir_1'));

        self::assertSame('{}', json_encode(json_decode((string) $this->panel->request(1)->getBody())->contact), 'an empty object: the panel stores it as none');
    }

    /**
     * A length counted from the first connection is a term starting at the next one, sent to a user as the panel has it:
     * still waiting with that length, the length alone; waiting with another, the length with no date; one whose clock
     * ran — a fixed date, a length running, a service ended that a renewal starts afresh —, the length with no date and
     * its start cleared, which a length sent as it is would not.
     */
    public function testALengthFromTheFirstConnectionIsSentAsTheUsersTermLetsIt(): void
    {
        $activated = strtotime('2026-11-01 10:00:00 UTC');
        $afresh = ['expiry' => 0, 'duration' => self::MONTH, 'activatedAt' => 0];
        $cases = [
            'waiting with that length' => [self::user(['duration' => self::MONTH, 'activatedAt' => 0, 'expiry' => strtotime('2027-01-02 10:00:00 UTC')]), ['duration' => self::MONTH]],
            'waiting with another' => [self::user(['duration' => 7 * 86400, 'activatedAt' => 0]), ['expiry' => 0, 'duration' => self::MONTH]],
            'on a fixed date' => [self::user(['duration' => 0, 'activatedAt' => $activated, 'expiry' => strtotime('2026-12-10 10:00:00 UTC')]), $afresh],
            'running that length' => [self::user(['duration' => self::MONTH, 'activatedAt' => strtotime('2026-12-01 10:00:00 UTC'), 'expiry' => strtotime('2026-12-31 10:00:00 UTC')]), $afresh],
            'ended, renewed afresh' => [self::user(['duration' => 7 * 86400, 'activatedAt' => $activated, 'expiry' => $activated + 7 * 86400, 'enable' => false, 'disabledReason' => 'expiry']), $afresh],
        ];
        foreach ($cases as $case => [$user, $term]) {
            $provider = $this->provider([self::json(200, self::page([$user])), self::json(200, $user)]);

            $provider->updateClient(new ClientSpec('amir_1', 10 * self::GIB, Expiry::afterFirstUse(self::MONTH), telegramId: 42));

            self::assertSame(['enable' => true, 'volume' => 10 * self::GIB, 'ipLimit' => 0] + $term, $this->panel->params(1), $case);
        }
    }

    /**
     * A change that is no switch (a relabel, a take-back) sends the switch the shop reads — on, for a user NX-Panel
     * switched off itself —: it is left out while the new quota and term do not bring the user back within them, so the
     * panel's own off stands; once they do, the user is sent back on.
     */
    public function testAChangeThatIsNoSwitchLeavesAUserThePanelSwitchedOffAsItIs(): void
    {
        $ahead = Expiry::at(new \DateTimeImmutable('2027-01-01 00:00:00 UTC'));
        $over = ['enable' => false, 'disabledReason' => 'volume', 'up' => 10 * self::GIB, 'down' => 21 * self::GIB, 'duration' => 0, 'expiry' => strtotime('2027-01-01 00:00:00 UTC')];
        $cases = [
            'over its quota still' => [self::user($over), new ClientSpec('amir_1', 30 * self::GIB, $ahead, telegramId: 42), false],
            'past its deadline still' => [self::user(['enable' => false, 'disabledReason' => 'expiry', 'duration' => 0, 'expiry' => strtotime('2026-12-01 00:00:00 UTC')]), new ClientSpec('amir_1', 30 * self::GIB, Expiry::at(new \DateTimeImmutable('2026-12-01 00:00:00 UTC')), telegramId: 42), false],
            'its reseller out of allowance' => [self::user(['enable' => false, 'disabledReason' => 'resale-volume']), new ClientSpec('amir_1', 30 * self::GIB, Expiry::afterFirstUse(self::MONTH), telegramId: 42), false],
            'given traffic again' => [self::user($over), new ClientSpec('amir_1', 50 * self::GIB, $ahead, telegramId: 42), true],
            'given no quota at all' => [self::user($over), new ClientSpec('amir_1', 0, $ahead, telegramId: 42), true],
        ];
        foreach ($cases as $case => [$user, $spec, $on]) {
            $provider = $this->provider([self::json(200, self::page([$user])), self::json(200, $user)]);

            $provider->updateClient($spec);

            self::assertSame(['GET /api/v1/users', 'PATCH /api/v1/users/7'], $this->sent(), $case);
            self::assertSame($on ? ['enable' => true] : [], array_intersect_key($this->panel->params(1), ['enable' => true]), $case);
        }
    }

    public function testAUserThePanelSwitchedOffItselfIsSwitchedOnBeforeItIsKeptOffByHand(): void
    {
        $expired = self::user(['enable' => false, 'disabledReason' => 'expiry', 'expiry' => strtotime('2026-12-01 00:00:00 UTC'), 'duration' => 0]);
        $provider = $this->provider([self::json(200, self::page([$expired])), self::json(200, self::user(['enable' => true])), self::json(200, self::user(['enable' => false, 'disabledReason' => 'manual']))]);

        $client = $provider->updateClient(new ClientSpec('amir_1', enabled: false));

        self::assertSame(['GET /api/v1/users', 'PATCH /api/v1/users/7', 'PATCH /api/v1/users/7'], $this->sent());
        self::assertSame(['enable' => true], $this->panel->params(1), 'an off sent to one off already is no write: the panel would lift its own off once renewed');
        self::assertFalse($this->panel->params(2)['enable']);
        self::assertFalse($client->enabled);
    }

    public function testOnIsAnyButAPersonsOff(): void
    {
        $provider = $this->provider([
            self::json(200, self::page([self::user(['enable' => false, 'disabledReason' => 'volume'])])),
            self::json(200, self::user(['enable' => false, 'disabledReason' => 'manual'])),
            self::json(200, self::user(['enable' => false, 'disabledReason' => ''])),
            self::json(200, self::user(['enable' => false, 'disabledReason' => 'resale-expiry'])),
        ]);

        self::assertSame([true, false, false, true], [
            $provider->findClient('amir_1')?->enabled,
            $provider->findClient('amir_1')?->enabled,
            $provider->findClient('amir_1')?->enabled,
            $provider->findClient('amir_1')?->enabled,
        ], 'out of its traffic or time, the panel puts it back on itself once renewed: a renewal must not switch it off for good');
    }

    public function testAKeptIdThePanelNoLongerKnowsOrHasGivenAnotherIsLookedUpAfresh(): void
    {
        $provider = $this->provider([self::json(200, self::page([self::user()])), self::json(200, self::user(['enable' => false, 'disabledReason' => 'manual']))]);
        $provider->setClientEnabled('amir_1', false);

        // Deleted and made again by hand: another id under the same name.
        $this->panel->raw(self::json(404, ['error' => 'user not found']), self::json(200, self::page([self::user(['id' => 9, 'enable' => false, 'disabledReason' => 'manual'])])), self::json(200, self::user(['id' => 9])));
        $this->panel->reset();
        $provider->setClientEnabled('amir_1', true);
        self::assertSame(['GET /api/v1/users/7', 'GET /api/v1/users', 'PATCH /api/v1/users/9'], $this->sent());

        // Deleted, and its id given to another user: never written to.
        $this->panel->raw(self::json(200, self::user(['id' => 9, 'name' => 'sara_2'])), self::json(200, self::page([])));
        $this->panel->reset();
        try {
            $provider->deleteClient('amir_1');
            self::fail('no such user');
        } catch (NotFoundException) {
            self::assertSame(['GET /api/v1/users/9', 'GET /api/v1/users'], $this->sent());
        }
    }

    public function testANameIsSearchedSortedByNameUntilItIsFoundOrPassed(): void
    {
        // Matches sorting before it: names its search reaches through their notes.
        $before = static fn(int $from): array => array_map(static fn(int $i): array => self::user(['id' => $i, 'name' => sprintf('amin_%04d', $i), 'desc' => 'a friend of amir_1']), range($from, $from + 999));
        $provider = $this->provider([self::json(200, self::page($before(100), 1500)), self::json(200, self::page([self::user(), self::user(['id' => 70, 'name' => 'amir_10'])], 1500, 1000))]);

        self::assertSame('amir_1', $provider->findClient('amir_1')?->name);
        self::assertSame(['q=amir_1&sort=name&order=asc&limit=1000&offset=0', 'q=amir_1&sort=name&order=asc&limit=1000&offset=1000'], [$this->panel->request(0)->getUri()->getQuery(), $this->panel->request(1)->getUri()->getQuery()]);

        // A name it begins sorts after it in any collation: past it, the rest is not read.
        $provider = $this->provider([self::json(200, self::page([self::user(['id' => 70, 'name' => 'amir_10']), ...array_map(static fn(int $i): array => self::user(['id' => $i, 'name' => "amir_1{$i}"]), range(100, 998))], 5000))]);
        self::assertNull($provider->findClient('amir_1'));
        self::assertCount(1, $this->panel->calls(), 'however many it matches');

        self::assertNull($this->provider([self::json(200, self::page([self::user(['name' => 'amin_1', 'desc' => 'amir_1'])]))])->findClient('amir_1'), 'a search matches more than the name');

        // More matches sorting before it than a call by name may read — counted beyond what a listing reads, or not
        // counted —: a failure, never a client gone.
        $pages = [
            'counted beyond a listing' => static fn(int $from, int $offset): array => self::page($before($from), 60_000, $offset),
            'uncounted' => static fn(int $from, int $offset): array => ['items' => $before($from), 'limit' => 1000, 'offset' => $offset],
        ];
        foreach ($pages as $case => $page) {
            $provider = $this->provider([self::json(200, $page(100, 0)), self::json(200, $page(1100, 1000)), self::json(200, $page(2100, 2000))]);
            try {
                $provider->findClient('amir_1');
                self::fail("{$case}: not read to its end");
            } catch (ProviderException $e) {
                self::assertNotInstanceOf(NotFoundException::class, $e, $case);
                self::assertCount(3, $this->panel->calls(), $case);
            }
        }
    }

    /**
     * A name of a digit or two — one of `{n}`'s before names were padded, or a client made by hand — matches most users'
     * notes ("<telegram id> | <username>"): its matches counted within what a listing reads, all of them are read to it.
     */
    public function testAShortNameIsReadPastTheSearchsPagesWhileItsMatchesAreCounted(): void
    {
        $before = static fn(int $page): array => array_map(static fn(int $i): array => self::user(['id' => $i, 'name' => (string) (100_000 + $i), 'desc' => "7{$i} | user"]), range($page * 1000 + 1, $page * 1000 + 1000));
        $answers = array_map(static fn(int $page): Response => self::json(200, self::page($before($page), 6500, $page * 1000)), range(0, 5));
        $answers[] = self::json(200, self::page([self::user(['id' => 7, 'name' => '7']), self::user(['id' => 70, 'name' => '70'])], 6500, 6000));
        $provider = $this->provider($answers);

        self::assertSame('7', $provider->findClient('7')?->name);
        self::assertCount(7, $this->panel->calls(), 'past the three pages of a search by name, to the one it is on');
        self::assertSame('q=7&sort=name&order=asc&limit=1000&offset=6000', $this->panel->request(6)->getUri()->getQuery());

        // Found: its id is kept, so the next call by its name reads by it.
        $this->panel->raw(self::json(200, self::user(['id' => 7, 'name' => '7'])), self::json(200, self::user(['id' => 7, 'name' => '7', 'enable' => false, 'disabledReason' => 'manual'])));
        $this->panel->reset();
        $provider->setClientEnabled('7', false);
        self::assertSame(['GET /api/v1/users/7', 'PATCH /api/v1/users/7'], $this->sent());
    }

    public function testAListAnswerWithoutItsItemsIsNoListOfNoUsers(): void
    {
        foreach (['a bare array (the unversioned API)' => [self::user()], 'an object of something else' => ['users' => [self::user()]]] as $case => $answer) {
            try {
                $this->provider([self::json(200, $answer)])->findClient('amir_1');
                self::fail("{$case}: read as no user, the service would count as deleted");
            } catch (UnexpectedResponseException $e) {
                self::assertSame(200, $e->httpStatus, $case);
            }
        }

        $this->expectException(UnexpectedResponseException::class);
        $this->provider([self::json(200, ['total' => 0])])->listClients();
    }

    public function testRotationGivesANewLinkFirstThenNewCredentialsKeepingTheRestOfTheConfig(): void
    {
        $config = ['uuid' => self::UUID, 'password' => 'Tr0jan-Pass-0123456789', 'ss16' => base64_encode('0123456789abcdef'), 'ss32' => base64_encode(str_repeat('k', 32)), 'flow' => 'xtls-rprx-vision', 'method' => '2022-blake3-aes-128-gcm', 'wgPrivateKey' => 'cGFpcmVkLXdpdGgtdGhlLW5vZGUtb24tdGhlLXBhbmVs'];
        $moved = ['subId' => self::NEW_SUB_ID, 'subUrl' => 'https://sub.example.com/sub/' . self::NEW_SUB_ID];
        $provider = $this->provider([
            self::json(200, self::page([self::user(['config' => $config])])),
            self::json(200, self::user($moved + ['config' => $config])),
            self::json(200, self::user($moved + ['config' => ['uuid' => '0f0e0d0c-0b0a-4908-8706-050403020100'] + $config])),
        ]);

        $client = $provider->rotateClientCredentials('amir_1');

        self::assertSame(['GET /api/v1/users', 'PATCH /api/v1/users/7', 'PATCH /api/v1/users/7'], $this->sent(), 'the link first: credentials changed under the old link would reach whoever holds it');
        $subId = $this->panel->params(1)['subId'];
        self::assertSame(['subId'], array_keys($this->panel->params(1)));
        self::assertMatchesRegularExpression('/^[0-9a-f]{24}\z/', $subId);

        $sent = $this->panel->params(2)['config'];
        self::assertSame(['config'], array_keys($this->panel->params(2)));
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $sent['uuid']);
        self::assertNotSame(self::UUID, $sent['uuid']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\z/', $sent['password']);
        self::assertSame([16, 32], [strlen((string) base64_decode($sent['ss16'], true)), strlen((string) base64_decode($sent['ss32'], true))], 'Shadowsocks 2022 keys of their own lengths');
        self::assertNotSame([$config['ss16'], $config['ss32']], [$sent['ss16'], $sent['ss32']]);
        $wireGuard = (string) base64_decode($sent['wgPrivateKey'], true);
        self::assertNotSame($config['wgPrivateKey'], $sent['wgPrivateKey'], 'a WireGuard config handed out stops working too');
        self::assertSame([32, 0, 64], [strlen($wireGuard), ord($wireGuard[0]) & 7, ord($wireGuard[31]) & 192], 'an X25519 private key, clamped as wg genkey makes one');
        self::assertSame([$config['flow'], $config['method']], [$sent['flow'], $sent['method']], 'the config is replaced whole: what is not renewed rides along');

        // A user the panel keeps no WireGuard key of its own for is given one all the same: its configs may derive one.
        $provider = $this->provider([self::json(200, self::page([self::user()])), self::json(200, self::user($moved)), self::json(200, self::user($moved))]);
        $provider->rotateClientCredentials('amir_1');
        self::assertArrayHasKey('wgPrivateKey', $this->panel->params(2)['config']);

        self::assertSame("https://sub.example.com/sub/{$subId}", $client->subscriptionUrl);
    }

    public function testALinkThatDoesNotFollowTheNewIdPutsTheOldIdBackAndChangesNothing(): void
    {
        $provider = $this->provider([
            self::json(200, self::page([self::user(['subUrl' => 'https://sub.example.com/sub/' . self::SUB_TOKEN])])),
            self::json(200, self::user(['subId' => 'whatever', 'subUrl' => 'https://sub.example.com/sub/' . self::SUB_TOKEN])),
            self::json(200, self::user(['subUrl' => 'https://sub.example.com/sub/' . self::SUB_TOKEN])),
        ]);

        try {
            $provider->rotateClientCredentials('amir_1');
            self::fail('the panel kept the link');
        } catch (UnsupportedOperationException $e) {
            self::assertFalse($e->mayHaveBeenDone(), 'nothing changed');
            self::assertSame(['GET /api/v1/users', 'PATCH /api/v1/users/7', 'PATCH /api/v1/users/7'], $this->sent(), 'no credentials changed');
            self::assertSame(['subId' => self::SUB_ID], $this->panel->params(2), 'the old id put back');
        }
    }

    /** New credentials the panel refuses have the old id put back: a refusal leaves the user as it was, link and all. */
    public function testCredentialsThePanelRefusesPutTheOldIdBackAndChangeNothing(): void
    {
        $moved = static fn(): Response => self::json(200, self::user(['subId' => self::NEW_SUB_ID, 'subUrl' => 'https://sub.example.com/sub/' . self::NEW_SUB_ID]));
        foreach ([400 => 'config.ss16 must be 16 bytes', 402 => 'the user is outside the licence cap'] as $status => $said) {
            $provider = $this->provider([self::json(200, self::page([self::user()])), $moved(), self::json($status, ['error' => $said]), self::json(200, self::user())]);

            try {
                $provider->rotateClientCredentials('amir_1');
                self::fail("{$status}: the credentials were refused");
            } catch (NxPanelApiException $e) {
                self::assertSame($status, $e->httpStatus, 'the refusal, as the panel said it');
                self::assertFalse($e->mayHaveBeenDone(), "{$status}: nothing changed");
                self::assertSame(['GET /api/v1/users', 'PATCH /api/v1/users/7', 'PATCH /api/v1/users/7', 'PATCH /api/v1/users/7'], $this->sent());
                self::assertSame(['subId' => self::SUB_ID], $this->panel->params(3), "{$status}: the old id put back, with the old credentials it works with");
            }
        }
    }

    public function testCredentialsThatFailPastTheLinksChangeAreAFailureAfterTheWrite(): void
    {
        $moved = static fn(): Response => self::json(200, self::user(['subId' => self::NEW_SUB_ID, 'subUrl' => 'https://sub.example.com/sub/' . self::NEW_SUB_ID]));

        // Refused, and the old id not taken back either: the new link stays.
        $provider = $this->provider([self::json(200, self::page([self::user()])), $moved(), self::json(400, ['error' => 'config.ss16 must be 16 bytes']), self::json(500, ['error' => 'database is locked'])]);
        try {
            $provider->rotateClientCredentials('amir_1');
            self::fail('the old id was not put back');
        } catch (NxPanelApiException $e) {
            self::assertTrue($e->mayHaveBeenDone(), 'the link changed already: whoever asked reads the panel');
        }

        // An answer that is no refusal may have been taken, and the user read after it does not answer: nothing is put back over it.
        foreach (['an error of its own' => new Response(500, ['Content-Type' => 'application/json'], '{"error":"database is locked"}'), 'a success cut short' => new Response(200, ['Content-Type' => 'application/json'], '{"id":7,"name":"amir_1","config":{"uuid":"0f0e0d0c')] as $case => $answer) {
            $provider = $this->provider([self::json(200, self::page([self::user()])), $moved(), $answer]);
            $this->panel->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
            try {
                $provider->rotateClientCredentials('amir_1');
                self::fail("{$case}: no clear answer");
            } catch (ProviderException $e) {
                self::assertTrue($e->mayHaveBeenDone(), $case);
                self::assertSame(['GET /api/v1/users', 'PATCH /api/v1/users/7', 'PATCH /api/v1/users/7', 'GET /api/v1/users/7'], $this->sent(), "{$case}: no id put back");
            }
        }

        // The user deleted meanwhile: none to put the old id back on.
        $provider = $this->provider([self::json(200, self::page([self::user()])), $moved(), self::json(404, ['error' => 'user not found'])]);
        try {
            $provider->rotateClientCredentials('amir_1');
            self::fail('the user is gone');
        } catch (NotFoundException) {
            self::assertCount(3, $this->panel->calls());
        }
    }

    public function testAnOldIdThePanelWillNotTakeBackIsAFailureAfterTheWrite(): void
    {
        $kept = 'https://sub.example.com/sub/' . self::SUB_TOKEN;
        $provider = $this->provider([
            self::json(200, self::page([self::user(['subUrl' => $kept])])),
            self::json(200, self::user(['subId' => 'whatever', 'subUrl' => $kept])),
            self::json(500, ['error' => 'database is locked']),
        ]);

        try {
            $provider->rotateClientCredentials('amir_1');
            self::fail('the old id was not put back');
        } catch (NxPanelApiException $e) {
            self::assertTrue($e->mayHaveBeenDone(), 'its subscription id is the new one: whoever asked reads the panel');
            self::assertSame(['GET /api/v1/users', 'PATCH /api/v1/users/7', 'PATCH /api/v1/users/7'], $this->sent(), 'no credentials changed');
        }
    }

    public function testAUserWithoutItsConfigIsNotRotatedAtAll(): void
    {
        $user = self::user();
        unset($user['config']);
        $provider = $this->provider([self::json(200, self::page([$user]))]);

        try {
            $provider->rotateClientCredentials('amir_1');
            self::fail('nothing to keep the rest of');
        } catch (UnexpectedResponseException) {
            self::assertSame(['GET /api/v1/users'], $this->sent(), 'refused before any write');
        }
    }

    public function testSwitchingIsAPatchOnlyWhenTheUserIsNotAsAskedAlready(): void
    {
        $provider = $this->provider([self::json(200, self::page([self::user()])), self::json(200, self::user(['enable' => false, 'disabledReason' => 'manual']))]);
        $provider->setClientEnabled('amir_1', false);
        self::assertSame(['GET /api/v1/users', 'PATCH /api/v1/users/7'], $this->sent());
        self::assertSame(['enable' => false], $this->panel->params(1));

        $this->panel->raw(self::json(200, self::user(['enable' => false, 'disabledReason' => 'manual'])));
        $this->panel->reset();
        $provider->setClientEnabled('amir_1', false);
        self::assertSame(['GET /api/v1/users/7'], $this->sent(), 'off already');

        // Off for its traffic: on to the shop, left to the panel to put back on.
        $this->panel->raw(self::json(200, self::user(['enable' => false, 'disabledReason' => 'volume'])));
        $this->panel->reset();
        $provider->setClientEnabled('amir_1', true);
        self::assertSame(['GET /api/v1/users/7'], $this->sent());

        // Switched off by hand while it was off for its traffic: switched on first, so the off is a person's.
        $this->panel->raw(self::json(200, self::user(['enable' => false, 'disabledReason' => 'volume'])), self::json(200, self::user()), self::json(200, self::user(['enable' => false, 'disabledReason' => 'manual'])));
        $this->panel->reset();
        $provider->setClientEnabled('amir_1', false);
        self::assertSame(['GET /api/v1/users/7', 'PATCH /api/v1/users/7', 'PATCH /api/v1/users/7'], $this->sent());
        self::assertSame([['enable' => true], ['enable' => false]], [$this->panel->params(1), $this->panel->params(2)]);
    }

    /** Switched on first so the off would be a person's, a failing off leaves the user changed: a failure after a write. */
    public function testAnOffThatFailsAfterTheUserWasSwitchedOnIsAFailureAfterTheWrite(): void
    {
        $over = self::user(['enable' => false, 'disabledReason' => 'volume']);

        $provider = $this->provider([self::json(200, self::page([$over])), self::json(200, self::user()), self::json(400, ['error' => 'reseller is read-only'])]);
        try {
            $provider->setClientEnabled('amir_1', false);
            self::fail('the off was refused');
        } catch (NxPanelApiException $e) {
            self::assertTrue($e->mayHaveBeenDone());
        }

        $provider = $this->provider([self::json(200, self::page([$over])), self::json(200, self::user()), self::json(402, ['error' => 'the user is outside the licence cap'])]);
        try {
            $provider->updateClient(new ClientSpec('amir_1', enabled: false, telegramId: 42));
            self::fail('the update was refused');
        } catch (NxPanelApiException $e) {
            self::assertTrue($e->mayHaveBeenDone());
        }

        // Nothing switched first: a refusal is no write.
        $provider = $this->provider([self::json(200, self::page([self::user()])), self::json(400, ['error' => 'reseller is read-only'])]);
        try {
            $provider->setClientEnabled('amir_1', false);
            self::fail('the off was refused');
        } catch (NxPanelApiException $e) {
            self::assertFalse($e->mayHaveBeenDone());
        }
    }

    /** A user deleted between its read and the write: no such client — for a delete, gone already. */
    public function testAUserGoneBetweenItsReadAndTheWriteIsNotFound(): void
    {
        $gone = static fn(): Response => self::json(404, ['error' => 'user not found']);
        $calls = [
            'updateClient' => static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1', telegramId: 42)),
            'setClientEnabled' => static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false),
            'deleteClient' => static fn(ProviderInterface $p) => $p->deleteClient('amir_1'),
        ];
        foreach ($calls as $case => $call) {
            $provider = $this->provider([self::json(200, self::page([self::user()])), $gone()]);
            try {
                $call($provider);
                self::fail("{$case}: the user is gone");
            } catch (NotFoundException $e) {
                self::assertFalse($e->mayHaveBeenDone(), $case);
                self::assertCount(2, $this->panel->calls(), "{$case}: not written again");
            }
        }
    }

    /**
     * Every write, met by every failure: whether it may have been done is said right, and it is never sent twice. A page
     * answering a write counts as maybe done for NX-Panel alone (NxPanelClient::decode()); new credentials that certainly
     * did not go in are followed by the old subscription id put back. A rotation's write maybe done is looked for once —
     * here the look goes unanswered too (NxPanelLostRotationTest has the ones that are answered).
     */
    public function testEveryWriteThatFailsSaysWhetherItMayHaveBeenDoneAndIsSentOnce(): void
    {
        $user = self::page([self::user()]);
        $moved = self::user(['subId' => self::NEW_SUB_ID, 'subUrl' => 'https://sub.example.com/sub/' . self::NEW_SUB_ID]);
        $writes = [
            'create' => [[], static fn(ProviderInterface $p) => $p->createClient(['3'], new ClientSpec('amir_1'))],
            'update' => [[$user], static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1'))],
            'a new link' => [[$user], static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1')],
            'new credentials' => [[$user, $moved], static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1')],
            'switch' => [[$user], static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false)],
            'delete' => [[$user], static fn(ProviderInterface $p) => $p->deleteClient('amir_1')],
            'reset' => [[$user], static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1')],
        ];
        foreach ($writes as $write => [$before, $call]) {
            foreach (PanelFailures::all() as $case => [$failure, $mayHave]) {
                $mayHave = $mayHave || ($failure instanceof Response && $failure->getStatusCode() === 200);
                $putBack = $write === 'new credentials' && !$mayHave ? 1 : 0;
                $provider = $this->provider(array_map(static fn(array $answer): Response => self::json(200, $answer), $before));
                PanelFailures::queue($this->panel, $failure);
                $this->panel->raw(...array_fill(0, $putBack, self::json(200, self::user())));
                $look = $mayHave && in_array($write, ['a new link', 'new credentials'], true) ? ['GET /api/v1/users/7'] : [];
                if ($look !== []) {
                    $this->panel->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
                }

                self::assertSame($mayHave, self::failure(static fn() => $call($provider), "{$write}: {$case}")->mayHaveBeenDone(), "{$write}: {$case}");
                self::assertCount(count($before) + 1 + $putBack, array_diff($this->sent(), $look), "{$write}: {$case}: sent once");
                self::assertCount(count($before) + 1 + $putBack + count($look), $this->sent(), "{$write}: {$case}: looked for once at most");
            }
        }
    }

    /** A read that fails is thrown, whatever failed it: never "no such user", nor an empty panel; nor is a kept id searched for anew. */
    public function testAReadThatFailsIsNeverNothingThere(): void
    {
        $user = self::page([self::user()]);
        $reads = [
            'the connection test' => [[], static fn(ProviderInterface $p) => $p->testConnection()],
            'the status' => [[], static fn(ProviderInterface $p) => $p->status()],
            'the templates' => [[], static fn(ProviderInterface $p) => $p->listInbounds()],
            'a user' => [[], static fn(ProviderInterface $p) => $p->findClient('amir_1')],
            'a user by its kept id' => [[$user], static fn(ProviderInterface $p) => [$p->findClient('amir_1'), $p->findClient('amir_1')]],
            'every user' => [[], static fn(ProviderInterface $p) => $p->listClients()],
            'a link\'s' => [[], static fn(ProviderInterface $p) => $p->findClientByLink(self::link('https://sub.example.com/sub/' . self::SUB_ID))],
            'a config\'s' => [[], static fn(ProviderInterface $p) => $p->findClientByLink(self::link('trojan://Tr0jan-Pass-0123456789@de1.example.com:443'))],
            'the configs' => [[$user], static fn(ProviderInterface $p) => $p->configsOf('amir_1')],
        ];
        foreach ($reads as $read => [$before, $call]) {
            foreach (PanelFailures::all() as $case => [$failure]) {
                $provider = $this->provider(array_map(static fn(array $answer): Response => self::json(200, $answer), $before));
                PanelFailures::queue($this->panel, $failure);

                self::assertNotInstanceOf(NotFoundException::class, self::failure(static fn() => $call($provider), "{$read}: {$case}"), "{$read}: {$case}");
                self::assertCount(count($before) + 1, $this->sent(), "{$read}: {$case}: asked once");
            }
        }
    }

    /** Bytes and seconds as they are, at the smallest and the largest a plan has: a byte left is never the 0 of no limit. */
    public function testAQuotaAndATermGoAndComeBackUnchangedAtTheirEdges(): void
    {
        foreach ([1, (int) (1.5 * self::GIB), 1_000_000 * self::GIB] as $bytes) {
            foreach ([1, 3600, 3650 * 86400] as $seconds) {
                $user = self::user(['volume' => $bytes, 'duration' => $seconds]);
                $provider = $this->provider([self::json(200, $user), self::json(200, self::user(['volume' => 5, 'duration' => 5])), self::json(200, $user)]);
                $spec = new ClientSpec('amir_1', $bytes, Expiry::afterFirstUse($seconds), ipLimit: 1);

                foreach ([0 => $provider->createClient(['3'], $spec), 2 => $provider->updateClient($spec)] as $write => $client) {
                    self::assertSame([$bytes, $seconds, 0, 1], [$this->panel->params($write)['volume'], $this->panel->params($write)['duration'], $this->panel->params($write)['expiry'], $this->panel->params($write)['ipLimit']]);
                    self::assertSame([$bytes, $seconds], [$client->totalBytes, $client->expiry->pendingSeconds()]);
                }
            }
        }
    }

    public function testDeletingAndResettingAddressTheUserByItsId(): void
    {
        $provider = $this->provider([
            self::json(200, self::page([self::user()])),
            self::json(200, ['op' => 'reset-traffic', 'matched' => 1, 'affected' => 1, 'blocked' => 0, 'failed' => 0]),
            self::json(200, self::user()),
            new Response(200),
        ]);

        $provider->resetClientTraffic('amir_1');
        $provider->deleteClient('amir_1');

        self::assertSame(['GET /api/v1/users', 'POST /api/v1/users/bulk/reset-traffic', 'GET /api/v1/users/7', 'DELETE /api/v1/users/7'], $this->sent());
        self::assertSame(['ids' => [7]], $this->panel->params(1), 'this user alone: no body would be a 400, a filter everyone');

        // Deleted: its id is forgotten, so the next call by its name searches again.
        $this->panel->raw(self::json(200, self::page([])));
        $this->panel->reset();
        try {
            $provider->deleteClient('amir_1');
            self::fail('gone already');
        } catch (NotFoundException) {
            self::assertSame(['GET /api/v1/users'], $this->sent());
        }
    }

    public function testAResetThatMatchesNoUserIsAUserGoneAndOneThatStoppedIsAFailure(): void
    {
        $provider = $this->provider([self::json(200, self::page([self::user()])), self::json(200, ['op' => 'reset-traffic', 'matched' => 0, 'affected' => 0, 'blocked' => 0, 'failed' => 0])]);
        try {
            $provider->resetClientTraffic('amir_1');
            self::fail('a reseller\'s token sees its own users only');
        } catch (NotFoundException) {
            self::assertCount(2, $this->panel->calls());
        }

        $provider = $this->provider([self::json(200, self::page([self::user()])), self::json(200, ['op' => 'reset-traffic', 'matched' => 1, 'affected' => 0, 'blocked' => 0, 'failed' => 1, 'error' => 'database is locked'])]);
        $this->expectException(NxPanelApiException::class);
        $provider->resetClientTraffic('amir_1');
    }

    public function testFindClientReadsTheCountersAndPresenceOnlyWhenAsked(): void
    {
        $seen = Carbon::now()->getTimestamp() - 30;
        $provider = $this->provider([
            self::json(200, self::page([self::user(['up' => 1024, 'down' => 4096, 'onlineAt' => $seen, 'ipLimit' => 0])])),
            self::json(200, self::user(['onlineAt' => Carbon::now()->getTimestamp() - 600])),
            self::json(200, self::user(['onlineAt' => $seen])),
        ]);

        $client = $provider->findClient('amir_1', presence: true);
        self::assertSame([1024, 4096, 0, true], [$client?->uploadBytes, $client?->downloadBytes, $client?->ipLimit, $client?->online]);
        self::assertSame($seen, $client?->lastOnlineAt?->getTimestamp());
        self::assertFalse($provider->findClient('amir_1', presence: true)?->online, 'traffic ten minutes ago: not within NX-Panel\'s 90 seconds');
        self::assertNull($provider->findClient('amir_1')?->online, 'not asked');
    }

    public function testOnlineIsTrafficSeenInTheLast90Seconds(): void
    {
        foreach ([[90, true], [91, false]] as [$ago, $online]) {
            $provider = $this->provider([self::json(200, self::page([self::user(['onlineAt' => Carbon::now()->getTimestamp() - $ago])]))]);

            self::assertSame($online, $provider->findClient('amir_1', presence: true)?->online, "{$ago} seconds ago");
        }
        self::assertFalse($this->provider([self::json(200, self::page([self::user()]))])->findClient('amir_1', presence: true)?->online, 'never seen');
    }

    public function testFindClientIsNullForAMissingUserButARateLimitIsNoAnswer(): void
    {
        self::assertNull($this->provider([self::json(200, self::page([]))])->findClient('amir_1'));

        try {
            $this->provider([new Response(429, ['Content-Type' => 'application/json'], '{"error":"rate limit exceeded"}')])->findClient('amir_1');
            self::fail('the panel refused the call');
        } catch (NxPanelApiException $e) {
            self::assertSame(429, $e->httpStatus);
            self::assertTrue($e->unavailable());
        }
    }

    public function testListClientsPagesThroughEveryUser1000AtATime(): void
    {
        $page = static fn(int $from, int $count, int $total, int $offset): Response => self::json(200, self::page(array_map(static fn(int $i): array => self::user(['id' => $i, 'name' => "user_{$i}"]), range($from, $from + $count - 1)), $total, $offset));
        $provider = $this->provider([$page(1, 1000, 2001, 0), $page(1000, 1000, 2001, 1000), $page(2000, 2, 2001, 2000)]);

        $clients = $provider->listClients();

        self::assertSame(['limit=1000&offset=0', 'limit=1000&offset=1000', 'limit=1000&offset=2000'], array_map(fn(int $i): string => $this->panel->request($i)->getUri()->getQuery(), [0, 1, 2]));
        self::assertCount(2001, $clients, 'a name answered twice is one client');

        // Every name now has its id: a call by name reads by it.
        $this->panel->raw(self::json(200, self::user(['id' => 7, 'name' => 'user_7'])), self::json(200, self::user(['id' => 7, 'name' => 'user_7', 'enable' => false, 'disabledReason' => 'manual'])));
        $this->panel->reset();
        $provider->setClientEnabled('user_7', false);
        self::assertSame(['GET /api/v1/users/7', 'PATCH /api/v1/users/7'], $this->sent());
    }

    public function testAPanelAnsweringFewerAPageThanAskedIsReadOnToItsTotal(): void
    {
        $page = static fn(int $from, int $offset): Response => self::json(200, ['items' => array_map(static fn(int $i): array => self::user(['id' => $i, 'name' => "user_{$i}"]), range($from, $from + 99)), 'total' => 150, 'limit' => 100, 'offset' => $offset]);
        $provider = $this->provider([$page(1, 0), self::json(200, ['items' => array_map(static fn(int $i): array => self::user(['id' => $i, 'name' => "user_{$i}"]), range(101, 150)), 'total' => 150, 'limit' => 100, 'offset' => 100])]);

        self::assertCount(150, $provider->listClients());
        self::assertSame('limit=1000&offset=100', $this->panel->request(1)->getUri()->getQuery());
    }

    public function testAPanelThatNeverStopsAnsweringFullPagesIsNotListedAtOnce(): void
    {
        $full = self::json(200, ['items' => array_map(static fn(int $i): array => self::user(['id' => $i, 'name' => "user_{$i}"]), range(1, 1000)), 'limit' => 1000, 'offset' => 0]);
        $provider = $this->provider(array_fill(0, 50, $full));

        $this->expectException(UnsupportedOperationException::class);
        $provider->listClients();
    }

    public function testASubscriptionLinksIdIsSearchedForAndHeldToTheUsersOwn(): void
    {
        $provider = $this->provider([self::json(200, self::page([self::user(['id' => 70, 'name' => 'amir_10', 'subId' => '9e8d7c6b5a493827', 'subToken' => 'Qw3rTy5uI7oP9aS1', 'desc' => 'friend of ' . self::SUB_ID]), self::user()]))]);

        $client = $provider->findClientByLink(self::link('سرویسم https://sub.example.com/sub/' . self::SUB_ID . '/clash'));

        self::assertSame('amir_1', $client?->name);
        self::assertSame(['GET /api/v1/users'], $this->sent(), 'the format part is no token, "sub" too short to be one');
        self::assertSame('q=' . self::SUB_ID . '&limit=1000', $this->panel->request(0)->getUri()->getQuery());

        // Found by its link: a call by its name reads by its id.
        $this->panel->raw(self::json(200, self::user()), self::json(200, ['op' => 'reset-traffic', 'matched' => 1, 'affected' => 1, 'blocked' => 0, 'failed' => 0]));
        $this->panel->reset();
        $provider->resetClientTraffic('amir_1');
        self::assertSame(['GET /api/v1/users/7', 'POST /api/v1/users/bulk/reset-traffic'], $this->sent());
    }

    public function testALinksPartsAreSearchedForAloneAndAConfigsCredentialsAreMatchedAgainstTheUsers(): void
    {
        $everyone = static fn(): Response => self::json(200, self::page([self::user(['id' => 70, 'name' => 'sara_2', 'subId' => 'ffffffffffffffff', 'subToken' => 'ZZZZZZZZZZZZZZZZ', 'config' => ['uuid' => '0f0e0d0c-0b0a-4908-8706-050403020100']]), self::user()]));

        // A part the search does not match is no one's: a web link of any site has parts shaped like a token, and a
        // listing of the whole panel for each would spend the token's calls a minute.
        $provider = $this->provider([self::json(200, self::page([]))]);
        self::assertNull($provider->findClientByLink(self::link('https://sub.example.com/sub/' . self::SUB_TOKEN)));
        self::assertSame(['GET /api/v1/users'], $this->sent());

        // One the search answers by the user's token counts as well as by its subscription id.
        $provider = $this->provider([self::json(200, self::page([self::user()]))]);
        self::assertSame('amir_1', $provider->findClientByLink(self::link('https://sub.example.com/sub/' . self::SUB_TOKEN))?->name);

        $configs = [
            'vless' => 'vless://' . strtoupper(self::UUID) . '@de1.example.com:443?security=reality#amir',
            'trojan' => 'trojan://Tr0jan-Pass-0123456789@de1.example.com:443#amir',
            'shadowsocks 2022' => 'ss://' . base64_encode('2022-blake3-aes-256-gcm:c2VydmVyLWtleS1vZi10aGUtaW5ib3VuZC0zMi1i:' . base64_encode(str_repeat('k', 32))) . '@de1.example.com:8388#amir',
        ];
        foreach ($configs as $case => $config) {
            $provider = $this->provider([$everyone()]);
            self::assertSame('amir_1', $provider->findClientByLink(self::link($config))?->name, $case);
            self::assertSame(['GET /api/v1/users'], $this->sent(), "{$case}: no search for a config");
        }
    }

    /** A config's credentials are matched against the first 3,000 users alone: a claim never lists the whole panel. */
    public function testAConfigsCredentialsAreMatchedAgainstTheFirstUsersAlone(): void
    {
        $page = static fn(int $page): Response => self::json(200, self::page(array_map(static fn(int $i): array => self::user(['id' => $i, 'name' => "user_{$i}", 'subId' => sprintf('%016x', $i), 'config' => ['uuid' => sprintf('00000000-0000-4000-8000-%012x', $i)]]), range($page * 1000 + 1, $page * 1000 + 1000)), 10_000, $page * 1000));

        $provider = $this->provider([$page(0), $page(1), $page(2)]);
        self::assertNull($provider->findClientByLink(self::link('vless://' . self::UUID . '@de1.example.com:443#amir')), 'a user past them is not found');
        self::assertSame(['limit=1000&offset=0', 'limit=1000&offset=1000', 'limit=1000&offset=2000'], array_map(fn(int $i): string => $this->panel->request($i)->getUri()->getQuery(), [0, 1, 2]));
        self::assertCount(3, $this->panel->calls(), 'three calls of a panel of 10,000 users');

        $provider = $this->provider([$page(0), $page(1), $page(2)]);
        self::assertSame('user_2500', $provider->findClientByLink(self::link('vless://00000000-0000-4000-8000-0000000009c4@de1.example.com:443#x'))?->name, 'one within them is');
    }

    /** The token's calls a minute run out during a claim: a failure of the claim alone, never the server out of use. */
    public function testARateLimitDuringAClaimFailsItWithoutLeavingTheServerOutOfUse(): void
    {
        $limited = static fn(): Response => new Response(429, ['Content-Type' => 'application/json', 'Retry-After' => '12'], '{"error":"rate limit exceeded"}');
        $cases = [
            'a subscription link\'s search' => [[$limited()], 'https://sub.example.com/sub/' . self::SUB_ID],
            'a config\'s scan' => [[self::json(200, self::page([self::user(['id' => 70, 'name' => 'sara_2', 'config' => ['uuid' => '0f0e0d0c-0b0a-4908-8706-050403020100']])], 2500)), $limited()], 'vless://' . self::UUID . '@de1.example.com:443#amir'],
        ];
        foreach ($cases as $case => [$answers, $text]) {
            try {
                $this->provider($answers)->findClientByLink(self::link($text));
                self::fail("{$case}: the panel refused the call");
            } catch (ProviderException $e) {
                self::assertNotInstanceOf(NxPanelApiException::class, $e, $case);
                self::assertFalse($e->unavailable(), "{$case}: customers' claims put no server in backoff");
                self::assertFalse($e->mayHaveBeenDone(), $case);
                $limit = $e->getPrevious();
                self::assertInstanceOf(NxPanelApiException::class, $limit, $case);
                self::assertSame(429, $limit->httpStatus, $case);
                self::assertCount(count($answers), $this->panel->calls(), $case);
            }
        }

        // A panel that refuses the token is out of use all the same.
        try {
            $this->provider([self::json(401, ['error' => 'invalid or expired token'])])->findClientByLink(self::link('https://sub.example.com/sub/' . self::SUB_ID));
            self::fail('the token was refused');
        } catch (AuthenticationException $e) {
            self::assertTrue($e->unavailable());
        }
    }

    /** A subscription id shaped like a UUID is matched however its letters are cased: a link's are read in lower case. */
    public function testASubscriptionIdShapedLikeAUuidIsMatchedInEitherCase(): void
    {
        $upper = strtoupper(self::UUID);
        $provider = $this->provider([self::json(200, self::page([self::user(['subId' => $upper, 'subUrl' => "https://sub.example.com/sub/{$upper}"])]))]);

        self::assertSame('amir_1', $provider->findClientByLink(self::link("https://sub.example.com/sub/{$upper}"))?->name);
        self::assertSame('q=' . self::UUID . '&limit=1000', $this->panel->request(0)->getUri()->getQuery());
    }

    public function testANameIsNoSecretSoALinkCarryingOneClaimsNothing(): void
    {
        // A made-up link whose last part is a user's (guessable) name: the search answers that user by its name.
        $provider = $this->provider([self::json(200, self::page([self::user(['name' => 'amir_1234'])]))]);
        self::assertNull($provider->findClientByLink(self::link('https://anything.example/sub/amir_1234')));

        // Nor a subscription id or password someone set to the user's own name.
        $provider = $this->provider([self::json(200, self::page([self::user(['name' => 'amir_1234', 'subId' => 'amir_1234', 'config' => ['password' => 'AMIR_1234']])])), self::json(200, self::page([self::user(['name' => 'amir_1234', 'subId' => 'amir_1234', 'config' => ['password' => 'AMIR_1234']])]))]);
        self::assertNull($provider->findClientByLink(self::link('https://anything.example/sub/amir_1234 trojan://amir_1234@a.example:443')));
    }

    public function testALinkNoUserHasIsNoneAndOnlyAFewOfItsPartsAreSearched(): void
    {
        $empty = static fn(): Response => self::json(200, self::page([]));
        $provider = $this->provider([$empty(), $empty(), $empty(), $empty(), $empty()]);

        $text = 'https://a.example/sub/aaaaaaaaaa https://b.example/sub/bbbbbbbbbb https://c.example/sub/cccccccccc https://d.example/sub/dddddddddd https://e.example/sub/eeeeeeeeee';

        self::assertNull($provider->findClientByLink(self::link($text)));
        self::assertCount(4, $this->panel->calls(), 'four searches, and no listing of the whole panel for a web link');
    }

    public function testTheServersPrefixGoesBeforeTheSubscriptionId(): void
    {
        $provider = $this->provider([self::json(200, self::page([self::user()]))], ['subscription_url' => 'https://cdn.example.com/s']);

        self::assertSame('https://cdn.example.com/s/' . self::SUB_ID, $provider->findClient('amir_1')?->subscriptionUrl);
    }

    public function testALinkThePanelWritesAsAPathIsMadeAbsoluteWithoutTheSecretPath(): void
    {
        $provider = $this->provider([self::json(200, self::page([self::user(['subUrl' => '/sub/' . self::SUB_ID])])), self::json(200, self::user(['subUrl' => '']))]);

        [$path, $none] = [$provider->findClient('amir_1'), $provider->findClient('amir_1')];

        self::assertSame('https://nx.example:28431/sub/' . self::SUB_ID, $path?->subscriptionUrl, 'the panel\'s secret path is no customer\'s to see');
        self::assertNull($none?->subscriptionUrl);
    }

    /**
     * GET /api/v1/users/{id}/links: the share links its plain subscription carries, by the id the connector keeps — read
     * and held to the name first —, cleaned: an empty line, a web address, a pseudo-config (0.0.0.0, port 1) and a
     * duplicate left out, every other scheme (WireGuard's, Hysteria's) kept as the panel wrote it.
     */
    public function testConfigsAreTheUsersShareLinksByItsId(): void
    {
        $links = [
            'vless://' . self::UUID . '@de1.example.com:443?security=reality&type=tcp&flow=xtls-rprx-vision&sni=www.example.org#DE-Reality',
            'trojan://Tr0jan-Pass-0123456789@de1.example.com:8443?security=tls&type=ws&host=cdn.example.com#DE-Trojan',
            'hysteria2://Tr0jan-Pass-0123456789@de2.example.com:8444/?sni=de2.example.com#DE-Hysteria',
            'wireguard://cHJpdmF0ZS1rZXk=@de3.example.com:51820?publickey=cHVibGljLWtleQ%3D%3D&address=10.7.0.2%2F32#DE-WireGuard',
        ];
        $provider = $this->provider([
            self::json(200, self::page([self::user()])),
            self::json(200, ['links' => [$links[0], '', 'https://sub.example.com/sub/' . self::SUB_ID, $links[1], $links[0], 'vless://' . self::UUID . '@0.0.0.0:1?encryption=none#No%20node', $links[2], $links[3]]]),
        ]);

        self::assertSame($links, $provider->configsOf('amir_1'));
        self::assertSame(['GET /api/v1/users', 'GET /api/v1/users/7/links'], $this->sent(), 'the name looked up once, then the links by its id');
        self::assertSame('Bearer ' . self::TOKEN, $this->panel->request(1)->getHeaderLine('Authorization'));

        // The id kept: read and held to the name, then its links. None where its templates reach no node.
        $this->panel->raw(self::json(200, self::user()), self::json(200, ['links' => []]));
        $this->panel->reset();
        self::assertSame([], $provider->configsOf('amir_1'));
        self::assertSame(['GET /api/v1/users/7', 'GET /api/v1/users/7/links'], $this->sent());
    }

    /**
     * A release without the route answers it with Go's own plain-text 404 right after the user was read — or with a 404
     * in JSON while the user, read again by its id, is still there —: that panel gives no configs — said so, with a word
     * to update it, and nothing against the server; the user's id is kept.
     */
    public function testAReleaseWithoutTheLinksRouteGivesNoConfigs(): void
    {
        $answers = [
            'Go\'s own 404' => [[new Response(404, ['Content-Type' => 'text/plain; charset=utf-8'], '404 page not found')], ['GET /api/v1/users', 'GET /api/v1/users/7/links']],
            'a 404 in JSON, the user there' => [[self::json(404, ['error' => 'not found']), self::json(200, self::user())], ['GET /api/v1/users', 'GET /api/v1/users/7/links', 'GET /api/v1/users/7']],
        ];
        foreach ($answers as $case => [$after, $sent]) {
            $provider = $this->provider([self::json(200, self::page([self::user()])), ...$after]);

            try {
                $provider->configsOf('amir_1');
                self::fail("{$case}: no such route");
            } catch (UnsupportedOperationException $e) {
                self::assertStringContainsString('Update NX-Panel', $e->getMessage(), $case);
                self::assertFalse($e->unavailable(), $case);
                self::assertSame($sent, $this->sent(), $case);
            }

            // The id kept: the next read goes by it.
            $this->panel->raw(self::json(200, self::user()), self::json(200, ['links' => []]));
            $this->panel->reset();
            self::assertSame([], $provider->configsOf('amir_1'), $case);
            self::assertSame(['GET /api/v1/users/7', 'GET /api/v1/users/7/links'], $this->sent(), $case);
        }
    }

    /**
     * A list the panel wrote as null (Go's list never filled) is an empty one only beside a total of 0; rows missing beside
     * any other total, or a user's 404 in none of the panel's words, are no word that the user is gone.
     */
    public function testAUserIsGoneOnlyWhenThePanelsListAndItsTotalSaySo(): void
    {
        self::assertNull($this->provider([self::json(200, ['items' => null, 'total' => 0])])->findClient('amir_1'));
        self::assertNull($this->provider([self::json(200, self::page([]))])->findClient('amir_1'));

        foreach (['null beside a total' => ['items' => null, 'total' => 3], 'null without one' => ['items' => null], 'no rows beside a total' => ['items' => [], 'total' => 3]] as $case => $answer) {
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(fn() => $this->provider([self::json(200, $answer)])->findClient('amir_1'), $case), $case);
        }

        // Deleted by hand between the read and the delete: the panel's own 404. A gateway's says nothing of the user.
        foreach (['the panel\'s' => [['error' => 'user not found'], NotFoundException::class], 'a gateway\'s' => [['status' => 404, 'message' => 'no route'], UnexpectedResponseException::class]] as $case => [$body, $kind]) {
            self::assertInstanceOf($kind, self::failure(fn() => $this->provider([self::json(200, self::page([self::user()])), self::json(404, $body)])->deleteClient('amir_1'), $case), $case);
        }
    }

    /** Go may write no links as null: none. An answer without the field is no answer of the panel's. */
    public function testConfigsOfNoneAndAnAnswerWithoutTheLinks(): void
    {
        $provider = $this->provider([self::json(200, self::page([self::user()])), self::json(200, ['links' => null])]);
        self::assertSame([], $provider->configsOf('amir_1'));

        foreach (['another list' => ['items' => []], 'a word in place of the links' => ['links' => 'none']] as $case => $answer) {
            $provider = $this->provider([self::json(200, self::page([self::user()])), self::json(200, $answer)]);
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->configsOf('amir_1'), $case), $case);
        }

        // A 404 of the links, and the user read again answered by something else: no word that the user is gone.
        $provider = $this->provider([self::json(200, self::page([self::user()])), self::json(404, ['error' => 'not found']), self::json(200, ['status' => 'ok'])]);
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->configsOf('amir_1')));
    }

    /**
     * A user the panel does not have is not found, and one deleted between its read and its links (404 on the links,
     * a user's own route, and on the user read again by its id) too — its id dropped, so the next call looks its name up
     * afresh. A kept id that is another user's now never hands that one's configs over.
     */
    public function testConfigsOfAUserThePanelDoesNotHaveAreNotFound(): void
    {
        $provider = $this->provider([self::json(200, self::page([]))]);
        try {
            $provider->configsOf('amir_1');
            self::fail('no such user');
        } catch (NotFoundException) {
            self::assertSame(['GET /api/v1/users'], $this->sent());
        }

        $provider = $this->provider([self::json(200, self::page([self::user()])), self::json(404, ['error' => 'user not found']), self::json(404, ['error' => 'user not found'])]);
        try {
            $provider->configsOf('amir_1');
            self::fail('deleted meanwhile');
        } catch (NotFoundException) {
            self::assertSame(['GET /api/v1/users', 'GET /api/v1/users/7/links', 'GET /api/v1/users/7'], $this->sent());
        }
        $this->panel->raw(self::json(200, self::page([])));
        $this->panel->reset();
        try {
            $provider->configsOf('amir_1');
            self::fail('gone');
        } catch (NotFoundException) {
            self::assertSame(['GET /api/v1/users'], $this->sent(), 'its id dropped: looked up by its name again');
        }

        // Its id given to another user since: that user's links are never asked.
        $provider = $this->provider([self::json(200, self::page([self::user()])), self::json(200, ['links' => []])]);
        $provider->configsOf('amir_1');
        $this->panel->raw(self::json(200, self::user(['name' => 'sara_2'])), self::json(200, self::page([])));
        $this->panel->reset();
        try {
            $provider->configsOf('amir_1');
            self::fail('another user\'s id');
        } catch (NotFoundException) {
            self::assertSame(['GET /api/v1/users/7', 'GET /api/v1/users'], $this->sent());
        }
    }

    /**
     * The client of a panel answering `$responses` in order — NEW_SUB_ID in them standing for the last subscription id
     * sent, which a rotation draws at random.
     *
     * @param list<Response> $responses
     * @param array<string, mixed> $meta
     */
    private function provider(array $responses, array $meta = []): ProviderInterface
    {
        $this->app(); // registers the encrypter the Server casts need

        $this->panel = new FakePanel();
        $this->panel->raw(...$responses);
        $sent = null;
        $handler = function (RequestInterface $request, array $options) use (&$sent): PromiseInterface {
            $body = json_decode((string) $request->getBody(), true);
            if (is_array($body) && is_string($body['subId'] ?? null)) {
                $sent = $body['subId'];
            }

            return ($this->panel)($request, $options)->then(static fn(ResponseInterface $response): ResponseInterface => $sent === null ? $response : $response->withBody(Utils::streamFor(str_replace(self::NEW_SUB_ID, $sent, (string) $response->getBody()))));
        };

        $server = new Server([
            'name' => 'NX',
            'driver' => 'nxpanel',
            'base_url' => 'https://nx.example:28431/k3Yp9',
            'api_token' => self::TOKEN,
            'meta' => $meta,
        ]);

        return (new NxPanelDriver())->connect($server, new PanelHttp(new Client(['handler' => HandlerStack::create($handler)]), new NullLogger()));
    }

    /** @return list<string> The requests sent, "METHOD /path" under the panel's secret path. */
    private function sent(): array
    {
        return array_map(static fn(string $call): string => str_replace(' /k3Yp9/', ' /', $call), $this->panel->calls());
    }

    /**
     * A user as NX-Panel answers one: its term waiting a month for its first connection.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function user(array $overrides = []): array
    {
        return $overrides + [
            'id' => 7,
            'name' => 'amir_1',
            'enable' => true,
            'disabledReason' => '',
            'config' => ['uuid' => self::UUID, 'password' => 'Tr0jan-Pass-0123456789', 'ss16' => base64_encode('0123456789abcdef'), 'ss32' => base64_encode(str_repeat('k', 32)), 'flow' => 'xtls-rprx-vision'],
            'desc' => '42 | amir',
            'contact' => ['telegram_id' => '42'],
            'subToken' => self::SUB_TOKEN,
            'subId' => self::SUB_ID,
            'remark' => '',
            'volume' => 30 * self::GIB,
            'speedLimit' => 0,
            'ipLimit' => 2,
            'deviceLimit' => 0,
            'expiry' => 0,
            'duration' => self::MONTH,
            'activatedAt' => 0,
            'up' => 0,
            'down' => 0,
            'onlineAt' => 0,
            'totalUp' => 0,
            'totalDown' => 0,
            'group' => '',
            'adminId' => 0,
            'allTemplates' => false,
            'templateIds' => [3],
            'subUrl' => 'https://sub.example.com/sub/' . self::SUB_ID,
            'licensed' => true,
            'createdAt' => 1796292000,
            'updatedAt' => 1796292000,
        ];
    }

    /**
     * A page of a /api/v1 list.
     *
     * @param list<array<string, mixed>> $items
     * @return array{items: list<array<string, mixed>>, total: int, limit: int, offset: int}
     */
    private static function page(array $items, ?int $total = null, int $offset = 0): array
    {
        return ['items' => $items, 'total' => $total ?? count($items), 'limit' => 1000, 'offset' => $offset];
    }

    /**
     * GET /me for a token.
     *
     * @param list<string> $scopes
     * @return array<string, mixed>
     */
    private static function me(array $scopes): array
    {
        return ['id' => 1, 'username' => 'token:AmoBot', 'role' => 'sudo', 'base' => 'sudo', 'token' => true, 'scopes' => $scopes];
    }

    /** @return array<string, mixed> GET /panel/info. */
    private static function info(string $version): array
    {
        return ['version' => $version, 'go_version' => 'go1.25.4', 'uptime' => 86400, 'arch' => 'amd64', 'setup' => 'linux', 'num_cpu' => 4, 'sys_mem_total' => 8 * self::GIB, 'sys_mem_used' => 3 * self::GIB, 'load_avg_1' => 0.42, 'disk_total' => 80 * self::GIB, 'disk_used' => 20 * self::GIB, 'db_driver' => 'sqlite'];
    }

    private static function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    private static function link(string $text): ClientLink
    {
        return ClientLink::find($text) ?? self::fail("No link in {$text}.");
    }
}
