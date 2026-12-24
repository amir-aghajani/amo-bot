<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Guard;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Guard\GuardApiException;
use App\Modules\Providers\Drivers\Guard\GuardClient;
use App\Modules\Providers\Drivers\Guard\GuardDriver;
use App\Modules\Providers\Drivers\Guard\GuardProvider;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;
use Tests\TestCase;

/**
 * The generic ProviderInterface on Guard: its subscriptions by name through the list's filter — held to the one name,
 * never guessed from —, read before each write and written by the bulk routes; its services, several at once; its term
 * three ways (a deadline, none, on hold for the first use); a subscription kept off switched off right after it is made;
 * an update held to the limits it sent; its links absolute against the panel's origin; and a link claimed by its access
 * key or its config's key in one pass of the list.
 */
final class GuardProviderTest extends TestCase
{
    use CatchesPanelFailures;

    private const KEY = 'gk_3f9a1c7e2b8d6a3f5e0c9b7a1d2e4f6a';
    private const NOW = '2026-12-06 10:00:00';
    private const MONTH = 30 * 86400;
    private const GIB = 1024 ** 3;
    private const ACCESS_KEY = '0123456789abcdef0123456789abcdef';
    private const SERVER_KEY = 'b1c0e3f4-1234-4abc-8def-0123456789ab';
    private const LOOKUP = 'usernames=amir_1&limit=100&sort_by=username&sort_dir=asc';

    private FakePanel $panel;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(new Carbon(self::NOW, 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function testTheConnectionTestReadsTheAdminTheKeyIs(): void
    {
        $this->provider([self::json(200, ['id' => 2, 'username' => 'seller1', 'role' => 'seller', 'api_key' => self::KEY])])->testConnection();
        self::assertSame(['GET /api/admins/current'], $this->panel->calls());

        $provider = $this->provider([self::json(403, ['message' => 'admin is disabled'])]);
        $failure = self::failure(static fn() => $provider->testConnection());
        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Scope, $failure->failure);
        self::assertSame('admin is disabled', $failure->panelMessage);
        self::assertStringContainsString('غیرفعال', $failure->hint);

        // JSON that is no admin: something else at that address.
        $provider = $this->provider([self::json(200, ['status' => 'ok'])]);
        $failure = self::failure(static fn() => $provider->testConnection());
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertStringContainsString('GuardCore', $failure->hint);

        $provider = $this->provider([new Response(401, ['Content-Type' => 'text/plain'], 'Invalid or expired credentials')]);
        self::assertInstanceOf(AuthenticationException::class, self::failure(static fn() => $provider->testConnection()));
    }

    public function testThereIsNoHostStatus(): void
    {
        $provider = $this->provider([]);

        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->status()));
        self::assertSame([], $this->panel->calls());
    }

    public function testTheServicesArePagedToTheTotalAndKeyedByTheirIds(): void
    {
        // A panel that answers fewer rows a page than asked: read on to its total.
        $provider = $this->provider([
            self::json(200, self::page([self::serviceRow(3, 'Germany'), self::serviceRow(4, 'Netherlands')], 3)),
            self::json(200, self::page([self::serviceRow(5, '')], 3, 2)),
        ]);

        $inbounds = $provider->listInbounds();

        self::assertSame(['GET /api/services', 'GET /api/services'], $this->panel->calls());
        self::assertSame(['page=1&limit=100', 'page=2&limit=100'], [$this->query(0), $this->query(1)]);
        self::assertSame(['3', '4', '5'], array_map(static fn($i) => $i->key, $inbounds));
        self::assertSame(['Germany', 'Netherlands', '#5'], array_map(static fn($i) => $i->remark, $inbounds));
        self::assertSame(['Germany', 'Netherlands', '#5'], array_map(static fn($i) => $i->tag, $inbounds));
        self::assertSame([true, true, true], array_map(static fn($i) => $i->enabled, $inbounds));
        self::assertNull($inbounds[0]->protocol);
        self::assertTrue($provider->servesSubscriptions());
        self::assertCount(2, $this->panel->calls(), 'it always serves its links: nothing asked');
    }

    /** Go writes an empty list as null: beside a total of 0 it is none — a free name, a new seller's empty panel. */
    public function testGosNullListBesideATotalOfZeroIsNone(): void
    {
        $empty = static fn(int $limit): Response => self::json(200, ['items' => null, 'page' => 1, 'limit' => $limit, 'total' => 0]);

        self::assertNull($this->provider([$empty(10)])->findClient('amir_1'));
        self::assertSame([], $this->provider([$empty(100)])->listClients());
        self::assertSame([], $this->provider([$empty(100)])->listInbounds());
        $provider = $this->provider([$empty(10)]);
        self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $provider->deleteClient('amir_1')), 'gone already');
    }

    public function testAListWithoutItsItemsIsNoListNeverNone(): void
    {
        foreach (['a bare list (GuardCore\'s)' => [self::subscription()], 'no total' => ['items' => []], 'no items at all' => ['total' => 0]] as $case => $answer) {
            $provider = $this->provider([self::json(200, $answer)]);
            $failure = self::failure(static fn() => $provider->listClients());
            self::assertInstanceOf(UnexpectedResponseException::class, $failure, $case);
            self::assertStringContainsString('GuardCore', $failure->hint, $case);
        }
    }

    /**
     * Go's null list past the last page is the end of the list, whatever total the page says. A first page without rows
     * beside a total is no list read as none — that would disable every service, or count every client gone —, nor a
     * server down: the list is not read at once. A lookup's is a failure about that answer, never none.
     */
    public function testANullListPastTheLastPageEndsTheListAndNoneOfItMarksTheServerDown(): void
    {
        $hundred = array_map(static fn(int $i): array => self::subscription(['id' => $i, 'username' => "user_{$i}"]), range(1, 100));
        $provider = $this->provider([self::json(200, self::page($hundred, 101)), self::json(200, ['items' => null, 'page' => 2, 'limit' => 100, 'total' => 100])]);
        self::assertCount(100, $provider->listClients(), 'one deleted meanwhile: the next page is past the last');
        self::assertCount(2, $this->panel->calls());

        $firstPage = static fn(?array $items): Response => self::json(200, ['items' => $items, 'page' => 1, 'limit' => 100, 'total' => 3]);
        foreach (['null' => null, 'empty' => []] as $case => $items) {
            foreach (['listClients' => static fn(ProviderInterface $p) => $p->listClients(), 'listInbounds' => static fn(ProviderInterface $p) => $p->listInbounds()] as $method => $call) {
                $provider = $this->provider([$firstPage($items)]);
                $failure = self::failure(static fn() => $call($provider));
                self::assertInstanceOf(UnsupportedOperationException::class, $failure, "{$method}, {$case}");
                self::assertFalse($failure->unavailable(), "{$method}, {$case}");
            }
        }

        $provider = $this->provider([self::json(200, ['items' => null, 'page' => 1, 'limit' => 100, 'total' => 3])]);
        $failure = self::failure(static fn() => $provider->findClient('amir_1'));
        self::assertInstanceOf(GuardApiException::class, $failure, 'a lookup answered without its rows: never "none", which would count it deleted');
        self::assertFalse($failure->unavailable());
    }

    public function testASubscriptionIsMadeWithOneObjectOfItsServicesTermQuotaAndContact(): void
    {
        $deadline = new \DateTimeImmutable('2027-01-05 10:00:00 UTC');
        $made = self::subscription(['services' => [3, 4], 'limit_expire' => $deadline->getTimestamp(), 'activated' => true, 'total_usage' => 0, 'reset_usage' => 0]);
        $provider = $this->provider([self::json(201, [$made])]);

        $client = $provider->createClient(['3', '4', '3'], new ClientSpec('amir_1', 30 * self::GIB, Expiry::at($deadline), 2, 42, '42 | amir'));

        self::assertSame(['POST /api/subscriptions'], $this->panel->calls());
        self::assertSame([
            'username' => 'amir_1',
            'services' => [3, 4],
            'limit_usage' => 30 * self::GIB,
            'limit_expire' => $deadline->getTimestamp(),
            'telegram_id' => '42',
            'note' => '42 | amir',
        ], $this->panel->params(0), 'one object, no device limit: Guard keeps none');
        self::assertSame(['amir_1', true, 30 * self::GIB, 0], [$client->name, $client->enabled, $client->totalBytes, $client->downloadBytes]);
        self::assertEquals($deadline, $client->expiry->deadline());
        self::assertSame('https://sub.example.com/guard/' . self::ACCESS_KEY, $client->subscriptionUrl);
        self::assertNull($client->ipLimit, 'the panel keeps no such limit');
    }

    public function testUnlimitedAndEndlessAreLeftOutAndATermFromTheFirstUseIsNegative(): void
    {
        $provider = $this->provider([self::json(201, [self::subscription(['limit_usage' => 0, 'limit_expire' => 0])])]);
        $client = $provider->createClient(['3'], new ClientSpec('amir_1'));
        self::assertSame(['username' => 'amir_1', 'services' => [3]], $this->panel->params(0), 'no quota, no end, no contact');
        self::assertSame([0, null, null], [$client->totalBytes, $client->expiry->deadline(), $client->expiry->pendingSeconds()]);

        $provider = $this->provider([self::json(201, [self::subscription(['limit_usage' => self::GIB])])]);
        $client = $provider->createClient(['3'], new ClientSpec('amir_1', self::GIB, Expiry::afterFirstUse(self::MONTH), comment: 'web#5 | USER'));
        self::assertSame(['username' => 'amir_1', 'services' => [3], 'limit_usage' => self::GIB, 'limit_expire' => -self::MONTH, 'note' => 'web#5 | USER'], $this->panel->params(0));
        self::assertSame(self::MONTH, $client->expiry->pendingSeconds(), 'on hold: the term waits for the first use');
    }

    public function testOneKeptOffIsSwitchedOffRightAfterItIsMade(): void
    {
        $made = self::subscription(['limit_usage' => 0, 'limit_expire' => 0]);
        $provider = $this->provider([self::json(201, [$made]), self::json(200, [['enabled' => false] + $made])]);

        $client = $provider->createClient(['3'], new ClientSpec('amir_1', enabled: false));

        self::assertSame(['POST /api/subscriptions', 'POST /api/subscriptions/disable'], $this->panel->calls());
        self::assertArrayNotHasKey('enabled', $this->panel->params(0), 'its create takes no switch');
        self::assertSame(['usernames' => ['amir_1']], $this->panel->params(1));
        self::assertFalse($client->enabled);

        // Made, but the switch-off failed: made all the same, on — the shop asks the panel and takes it back.
        foreach (['refused' => self::json(400, ['message' => 'bad request']), 'left on' => self::json(200, [$made]), 'answered without it' => self::json(200, [])] as $case => $answer) {
            $provider = $this->provider([self::json(201, [$made]), $answer]);
            $failure = self::failure(static fn() => $provider->createClient(['3'], new ClientSpec('amir_1', enabled: false)));
            self::assertTrue($failure->mayHaveBeenDone(), $case);
        }
    }

    public function testAMadeAnswerWithoutTheNameAskedIsAFailureAfterTheWrite(): void
    {
        foreach (['another' => [self::subscription(['username' => 'sara_2'])], 'none' => []] as $case => $answer) {
            $provider = $this->provider([self::json(201, $answer)]);
            $failure = self::failure(static fn() => $provider->createClient(['3'], new ClientSpec('amir_1')));
            self::assertInstanceOf(UnexpectedResponseException::class, $failure, $case);
            self::assertTrue($failure->mayHaveBeenDone(), "{$case}: the panel took the write");
        }
    }

    /** A seller's cap: a new subscription with less than was sent is less than its customer paid for. It is taken back. */
    public function testANewSubscriptionIsHeldToTheLimitsSentAndTakenBackOtherwise(): void
    {
        $deadline = new \DateTimeImmutable('2027-01-05 10:00:00 UTC');
        $spec = new ClientSpec('amir_1', 50 * self::GIB, Expiry::at($deadline));
        $asSent = ['limit_usage' => 50 * self::GIB, 'limit_expire' => $deadline->getTimestamp()];
        $cuts = [
            'less traffic' => ['limit_usage' => 20 * self::GIB],
            'fewer days' => ['limit_expire' => $deadline->getTimestamp() - 86400],
            'no end' => ['limit_expire' => 0],
        ];
        foreach ($cuts as $case => $cut) {
            $made = self::json(201, [self::subscription($cut + $asSent)]);
            $provider = $this->provider([$made, self::json(200, [])]);
            $failure = self::failure(static fn() => $provider->createClient(['3'], $spec));
            self::assertInstanceOf(GuardApiException::class, $failure, $case);
            self::assertSame(['POST /api/subscriptions', 'DELETE /api/subscriptions'], $this->panel->calls(), $case);
            self::assertSame(['usernames' => ['amir_1']], $this->panel->params(1), $case);
            self::assertFalse($failure->mayHaveBeenDone(), "{$case}: nothing of it is left");
            self::assertStringContainsString('سقف‌های فروشنده', $failure->hint, $case);

            $provider = $this->provider([$made, self::json(403, ['message' => 'forbidden'])]);
            self::assertTrue(self::failure(static fn() => $provider->createClient(['3'], $spec))->mayHaveBeenDone(), "{$case}: not deleted, it is there still");
        }
    }

    public function testAServicesKeyIsItsId(): void
    {
        $provider = $this->provider([]);

        foreach ([['abc'], ['0'], []] as $keys) {
            try {
                $provider->createClient($keys, new ClientSpec('amir_1'));
                self::fail('refused before anything is sent: ' . json_encode($keys));
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame([], $this->panel->calls());
    }

    public function testAnUpdateReadsThenPutsItsLimitsSwitchAndCommentAndNeverItsNameKeyServicesOrOwner(): void
    {
        $deadline = new \DateTimeImmutable('2027-02-05 10:00:00 UTC');
        $after = self::subscription(['limit_usage' => 50 * self::GIB, 'limit_expire' => $deadline->getTimestamp(), 'enabled' => false]);
        $provider = $this->provider([self::json(200, self::lookup([self::subscription()])), self::json(200, [$after])]);

        $client = $provider->updateClient(new ClientSpec('amir_1', 50 * self::GIB, Expiry::at($deadline), 2, 42, '42 | amir', enabled: false));

        self::assertSame(['GET /api/subscriptions', 'PUT /api/subscriptions'], $this->panel->calls());
        self::assertSame(self::LOOKUP, $this->query(0));
        self::assertSame([
            'usernames' => ['amir_1'],
            'limit_usage' => 50 * self::GIB,
            'limit_expire' => $deadline->getTimestamp(),
            'enabled' => false,
            'note' => '42 | amir',
        ], $this->panel->params(1), 'its Telegram id unchanged: not sent');
        self::assertSame([false, 50 * self::GIB], [$client->enabled, $client->totalBytes]);
    }

    public function testAnUpdateSendsNoneAsZeroAndPutsAStartedTermBackOnHold(): void
    {
        $provider = $this->provider([self::json(200, self::lookup([self::subscription(['activated' => true, 'limit_expire' => 1798000000])])), self::json(200, [self::subscription(['limit_usage' => 0, 'limit_expire' => 0])])]);
        $provider->updateClient(new ClientSpec('amir_1', telegramId: 42));
        self::assertSame(['usernames' => ['amir_1'], 'limit_usage' => 0, 'limit_expire' => 0, 'enabled' => true], $this->panel->params(1), '0 is none on an update');

        $provider = $this->provider([self::json(200, self::lookup([self::subscription(['activated' => true, 'limit_expire' => 1798000000])])), self::json(200, [self::subscription(['limit_usage' => self::GIB, 'limit_expire' => -self::MONTH])])]);
        $client = $provider->updateClient(new ClientSpec('amir_1', self::GIB, Expiry::afterFirstUse(self::MONTH), telegramId: 42));
        self::assertSame(-self::MONTH, $this->panel->params(1)['limit_expire'], 'a renewal of an ended term waits for the next first use');
        self::assertSame(self::MONTH, $client->expiry->pendingSeconds());
    }

    public function testATelegramIdIsSentWhereItChangesAndClearedOnlyWhereThereIsOne(): void
    {
        $cases = [
            'another customer' => [self::subscription(['telegram_id' => '41']), 42, ['telegram_id' => '42']],
            'none now, one before' => [self::subscription(['telegram_id' => '42']), null, ['telegram_id' => '']],
            'none either way' => [self::subscription(['telegram_id' => '']), null, []],
        ];
        foreach ($cases as $case => [$before, $telegram, $sent]) {
            $provider = $this->provider([self::json(200, self::lookup([$before])), self::json(200, [self::subscription(['limit_usage' => 0, 'limit_expire' => 0])])]);
            $provider->updateClient(new ClientSpec('amir_1', telegramId: $telegram));
            self::assertSame($sent, array_intersect_key($this->panel->params(1), ['telegram_id' => true]), $case);
        }
    }

    public function testAnUpdateIsHeldToTheLimitsItSent(): void
    {
        $spec = new ClientSpec('amir_1', 50 * self::GIB, Expiry::afterFirstUse(self::MONTH));
        $provider = $this->provider([self::json(200, self::lookup([self::subscription()])), self::json(200, [self::subscription(['limit_usage' => 20 * self::GIB])])]);
        $failure = self::failure(static fn() => $provider->updateClient($spec));
        self::assertInstanceOf(GuardApiException::class, $failure);
        self::assertTrue($failure->mayHaveBeenDone(), 'the panel took a write: the shop asks how it stands');
        self::assertFalse($failure->unavailable());
        self::assertStringContainsString('فروشنده', $failure->hint);

        // Its term too: one kept without an end would be a service for ever.
        $deadline = new \DateTimeImmutable('2027-01-05 10:00:00 UTC');
        foreach (['no end' => 0, 'a day more' => $deadline->getTimestamp() + 86400, 'ended now' => Carbon::now()->getTimestamp()] as $case => $kept) {
            $provider = $this->provider([self::json(200, self::lookup([self::subscription()])), self::json(200, [self::subscription(['limit_expire' => $kept])])]);
            $failure = self::failure(static fn() => $provider->updateClient(new ClientSpec('amir_1', 30 * self::GIB, Expiry::at($deadline))));
            self::assertInstanceOf(GuardApiException::class, $failure, $case);
            self::assertTrue($failure->mayHaveBeenDone(), $case);
        }

        // Unlimited answered as null is the 0 sent; a deadline already past answered as the moment it was written is kept.
        $past = new \DateTimeImmutable('2026-12-01 00:00:00 UTC');
        $provider = $this->provider([self::json(200, self::lookup([self::subscription()])), self::json(200, [self::subscription(['limit_usage' => null, 'limit_expire' => Carbon::now()->getTimestamp()])])]);
        $client = $provider->updateClient(new ClientSpec('amir_1', 0, Expiry::at($past)));
        self::assertSame(0, $client->totalBytes);

        $provider = $this->provider([self::json(200, self::lookup([self::subscription()])), self::json(200, [self::subscription(['username' => 'sara_2'])])]);
        self::assertTrue(self::failure(static fn() => $provider->updateClient($spec))->mayHaveBeenDone(), 'an answer without it');
    }

    public function testEveryWriteOnAMissingSubscriptionIsNotFoundAndSendsNoWrite(): void
    {
        $writes = [
            'update' => static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1')),
            'rotate' => static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'),
            'switch' => static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false),
            'delete' => static fn(ProviderInterface $p) => $p->deleteClient('amir_1'),
            'reset' => static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'),
        ];
        foreach ($writes as $case => $write) {
            $provider = $this->provider([self::json(200, self::lookup([], 0))]);
            self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $write($provider)), $case);
            self::assertSame(['GET /api/subscriptions'], $this->panel->calls(), "{$case}: the read alone");
        }
    }

    /** Every write, met by every failure: whether it may have been done is said right, and it is never sent twice. */
    public function testEveryWriteThatFailsSaysWhetherItMayHaveBeenDoneAndIsSentOnce(): void
    {
        $writes = [
            'create' => [[], static fn(ProviderInterface $p) => $p->createClient(['3'], new ClientSpec('amir_1'))],
            'update' => [[self::lookup([self::subscription()])], static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1'))],
            'rotate' => [[self::lookup([self::subscription()])], static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1')],
            'switch' => [[self::lookup([self::subscription()])], static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false)],
            'delete' => [[self::lookup([self::subscription()])], static fn(ProviderInterface $p) => $p->deleteClient('amir_1')],
            'reset' => [[self::lookup([self::subscription()])], static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1')],
        ];
        foreach ($writes as $write => [$before, $call]) {
            foreach (PanelFailures::all() as $case => [$failure, $mayHave]) {
                $provider = $this->provider(array_map(static fn(array $answer): Response => self::json(200, $answer), $before));
                PanelFailures::queue($this->panel, $failure);

                self::assertSame($mayHave, self::failure(static fn() => $call($provider))->mayHaveBeenDone(), "{$write}: {$case}");
                self::assertCount(count($before) + 1, $this->panel->calls(), "{$write}: {$case}: sent once");
            }
        }
    }

    /** A read that fails is thrown, whatever failed it: never "no such client", nor an empty panel. */
    public function testAReadThatFailsIsNeverNothingThere(): void
    {
        $reads = [
            'a client' => static fn(ProviderInterface $p) => $p->findClient('amir_1'),
            'every client' => static fn(ProviderInterface $p) => $p->listClients(),
            'the services' => static fn(ProviderInterface $p) => $p->listInbounds(),
            'the configs' => static fn(ProviderInterface $p) => $p->configsOf('amir_1'),
        ];
        foreach ($reads as $read => $call) {
            foreach (PanelFailures::all() as $case => [$failure]) {
                $provider = $this->provider([]);
                PanelFailures::queue($this->panel, $failure);

                self::assertNotInstanceOf(NotFoundException::class, self::failure(static fn() => $call($provider)), "{$read}: {$case}");
            }
        }
    }

    /** Bytes and seconds as they are, a term from the first use negative: at the smallest and the largest a plan has. */
    public function testAQuotaAndATermGoAndComeBackUnchangedAtTheirEdges(): void
    {
        foreach ([1, (int) (1.5 * self::GIB), 1_000_000 * self::GIB] as $bytes) {
            foreach ([1, 3600, 3650 * 86400] as $seconds) {
                $kept = self::subscription(['limit_usage' => $bytes, 'limit_expire' => -$seconds]);
                $provider = $this->provider([self::json(201, [$kept]), self::json(200, self::lookup([$kept])), self::json(200, [$kept])]);
                $spec = new ClientSpec('amir_1', $bytes, Expiry::afterFirstUse($seconds));

                $made = $provider->createClient(['3'], $spec);
                $updated = $provider->updateClient($spec);

                foreach ([0, 2] as $write) {
                    self::assertSame([$bytes, -$seconds], [$this->panel->params($write)['limit_usage'], $this->panel->params($write)['limit_expire']]);
                }
                foreach ([$made, $updated] as $client) {
                    self::assertSame([$bytes, $seconds], [$client->totalBytes, $client->expiry->pendingSeconds()]);
                }
            }
        }
    }

    public function testARevokeGivesANewAccessKeyAndLink(): void
    {
        $fresh = 'fedcba9876543210fedcba9876543210';
        $provider = $this->provider([self::json(200, self::lookup([self::subscription()])), self::json(200, [self::subscription(['access_key' => $fresh, 'subscription_link' => "https://sub.example.com/guard/{$fresh}"])])]);

        $client = $provider->rotateClientCredentials('amir_1');

        self::assertSame(['GET /api/subscriptions', 'POST /api/subscriptions/revoke'], $this->panel->calls());
        self::assertSame(['usernames' => ['amir_1']], $this->panel->params(1));
        self::assertSame("https://sub.example.com/guard/{$fresh}", $client->subscriptionUrl);

        $provider = $this->provider([self::json(200, self::lookup([self::subscription()])), self::json(200, [self::subscription()])]);
        $failure = self::failure(static fn() => $provider->rotateClientCredentials('amir_1'));
        self::assertInstanceOf(GuardApiException::class, $failure, 'the same key: no new link');
        self::assertTrue($failure->mayHaveBeenDone());
    }

    public function testASwitchIsSentOnlyWhenNotAsAskedAndHeldToItsAnswer(): void
    {
        $provider = $this->provider([self::json(200, self::lookup([self::subscription(['enabled' => false])]))]);
        $provider->setClientEnabled('amir_1', false);
        self::assertSame(['GET /api/subscriptions'], $this->panel->calls(), 'off already');

        $provider = $this->provider([self::json(200, self::lookup([self::subscription(['enabled' => false])])), self::json(200, [self::subscription()])]);
        $provider->setClientEnabled('amir_1', true);
        self::assertSame(['GET /api/subscriptions', 'POST /api/subscriptions/enable'], $this->panel->calls());
        self::assertSame(['usernames' => ['amir_1']], $this->panel->params(1));

        $provider = $this->provider([self::json(200, self::lookup([self::subscription()])), self::json(200, [self::subscription()])]);
        self::assertTrue(self::failure(static fn() => $provider->setClientEnabled('amir_1', false))->mayHaveBeenDone(), 'answered still on');

        $provider = $this->provider([self::json(200, self::lookup([self::subscription()])), self::json(200, [])]);
        self::assertTrue(self::failure(static fn() => $provider->setClientEnabled('amir_1', false))->mayHaveBeenDone(), 'answered without it');
    }

    public function testADeleteReadsThenNamesItInItsBody(): void
    {
        $provider = $this->provider([self::json(200, self::lookup([self::subscription()])), self::json(200, ['message' => '1 subscription(s) deleted'])]);

        $provider->deleteClient('amir_1');

        self::assertSame(['GET /api/subscriptions', 'DELETE /api/subscriptions'], $this->panel->calls());
        self::assertSame(['usernames' => ['amir_1']], $this->panel->params(1));
    }

    public function testAResetReadsThenPostsIt(): void
    {
        $provider = $this->provider([self::json(200, self::lookup([self::subscription()])), self::json(200, [self::subscription(['reset_usage' => 5 * self::GIB])])]);

        $provider->resetClientTraffic('amir_1');

        self::assertSame(['GET /api/subscriptions', 'POST /api/subscriptions/reset'], $this->panel->calls());
        self::assertSame(['usernames' => ['amir_1']], $this->panel->params(1));

        // Nothing used: nothing to reset, and no answer to read the subscription from.
        $provider = $this->provider([self::json(200, self::lookup([self::subscription(['total_usage' => 2 * self::GIB, 'reset_usage' => 2 * self::GIB])]))]);
        $provider->resetClientTraffic('amir_1');
        self::assertSame(['GET /api/subscriptions'], $this->panel->calls());
    }

    public function testASubscriptionIsFoundByItsExactNameAndNoneIsNull(): void
    {
        $provider = $this->provider([self::json(200, self::lookup([self::subscription()]))]);
        $client = $provider->findClient('amir_1');
        self::assertSame(self::LOOKUP, $this->query(0));
        self::assertNotNull($client);
        self::assertSame(['amir_1', 4 * self::GIB, 0, 30 * self::GIB], [$client->name, $client->downloadBytes, $client->uploadBytes, $client->totalBytes], 'used: the lifetime less what resets wiped');
        self::assertNull($client->online, 'not asked');

        self::assertNull($this->provider([self::json(200, self::lookup([], 0))])->findClient('amir_1'));
    }

    /** A filter that matches part of a name brings the one asked for among others: it is that one; every row the filter matched, none it — none. */
    public function testAFilterMatchingPartOfANameStillFindsTheOneAskedFor(): void
    {
        $others = [self::subscription(['id' => 8, 'username' => 'amir_10']), self::subscription(['id' => 9, 'username' => 'amir_11'])];

        $client = $this->provider([self::json(200, self::lookup([$others[0], self::subscription(), $others[1]], 3))])->findClient('amir_1');
        self::assertSame('amir_1', $client?->name);
        self::assertNull($this->provider([self::json(200, self::lookup($others, 2))])->findClient('amir_1'), 'every row seen, none by the name');
    }

    /**
     * The filter not applied — a page short of the rows it matched, none of them the name — or two by the name, is a
     * failure, never a guess, nor a client gone; one about that answer alone, which marks no server down.
     */
    public function testAFilterThePanelDidNotApplyIsAFailureNeverAGuess(): void
    {
        $answers = [
            'a page short, the name not on it' => [self::lookup([self::subscription(['id' => 8, 'username' => 'sara_2'])], 140), 'GuardCore'],
            'two by the name' => [self::lookup([self::subscription(), self::subscription(['id' => 8])], 2), 'دو اشتراک'],
        ];
        foreach ($answers as $case => [$answer, $hint]) {
            $provider = $this->provider([self::json(200, $answer)]);
            $failure = self::failure(static fn() => $provider->findClient('amir_1'));
            self::assertInstanceOf(GuardApiException::class, $failure, $case);
            self::assertFalse($failure->unavailable(), "{$case}: the panel answered");
            self::assertFalse($failure->mayHaveBeenDone(), $case);
            self::assertStringContainsString($hint, $failure->hint, $case);
        }
        $provider = $this->provider([self::json(200, self::lookup([self::subscription(), self::subscription(['id' => 8])], 2))]);
        $failure = self::failure(static fn() => $provider->findClient('amir_1'));
        self::assertInstanceOf(GuardApiException::class, $failure);
        self::assertStringNotContainsString('GuardCore', $failure->hint, 'two by the name blames no older panel');

        // The same subscription twice is one.
        self::assertSame('amir_1', $this->provider([self::json(200, self::lookup([self::subscription(), self::subscription()], 2))])->findClient('amir_1')?->name);
    }

    public function testPresenceIsTrafficWithinTwoMinutesAndZeroTimesAreNone(): void
    {
        $now = Carbon::now()->getTimestamp();
        $cases = [
            'a minute ago' => [gmdate('Y-m-d\TH:i:s\Z', $now - 60), true],
            'a minute ago, in Go\'s nanoseconds' => [gmdate('Y-m-d\TH:i:s', $now - 60) . '.123456789Z', true],
            'a minute ago, in Tehran\'s offset' => [gmdate('Y-m-d\TH:i:s', $now - 60 + 12_600) . '.5+03:30', true],
            'two minutes ago' => [gmdate('Y-m-d\TH:i:s\Z', $now - 120), true],
            'a second more' => [gmdate('Y-m-d\TH:i:s\Z', $now - 121), false],
            'Go\'s zero time' => ['0001-01-01T00:00:00Z', false],
            'empty' => ['', false],
            'null' => [null, false],
        ];
        foreach ($cases as $case => [$seen, $online]) {
            $client = $this->provider([self::json(200, self::lookup([self::subscription(['last_online_at' => $seen])]))])->findClient('amir_1', presence: true);
            self::assertNotNull($client, $case);
            self::assertSame($online, $client->online, $case);
            self::assertSame($online || $case === 'a second more', $client->lastOnlineAt !== null, "{$case}: last seen");
        }
    }

    public function testTheTermIsReadThreeWaysAndUsageNeverBelowZero(): void
    {
        $deadline = 1798000000;
        $cases = [
            'a deadline' => [['limit_expire' => $deadline], $deadline, null],
            'none' => [['limit_expire' => 0], null, null],
            'on hold' => [['limit_expire' => -self::MONTH], null, self::MONTH],
        ];
        foreach ($cases as $case => [$fields, $at, $pending]) {
            $client = $this->provider([self::json(200, self::lookup([self::subscription($fields)]))])->findClient('amir_1');
            self::assertSame([$at, $pending], [$client?->expiry->deadline()?->getTimestamp(), $client?->expiry->pendingSeconds()], $case);
        }

        $client = $this->provider([self::json(200, self::lookup([self::subscription(['total_usage' => self::GIB, 'reset_usage' => 2 * self::GIB, 'limit_usage' => null])]))])->findClient('amir_1');
        self::assertSame([0, 0], [$client?->downloadBytes, $client?->totalBytes], 'null is unlimited');
    }

    public function testALinkIsMadeAbsoluteAgainstThePanelsOriginOrTheServersPrefix(): void
    {
        $cases = [
            'absolute' => ['https://sub.example.com/guard/' . self::ACCESS_KEY, [], 'https://sub.example.com/guard/' . self::ACCESS_KEY],
            'a path' => ['/guard/' . self::ACCESS_KEY, [], 'https://guard.example:8443/guard/' . self::ACCESS_KEY],
            'a path without its slash' => ['guard/' . self::ACCESS_KEY, [], 'https://guard.example:8443/guard/' . self::ACCESS_KEY],
            'the server\'s prefix' => ['https://sub.example.com/guard/' . self::ACCESS_KEY, ['subscription_url' => 'https://cdn.example.net/s'], 'https://cdn.example.net/s/' . self::ACCESS_KEY],
            'none' => ['', [], null],
        ];
        foreach ($cases as $case => [$link, $meta, $expected]) {
            $client = $this->provider([self::json(200, self::lookup([self::subscription(['subscription_link' => $link])]))], $meta, 'https://guard.example:8443/panel')->findClient('amir_1');
            self::assertSame($expected, $client?->subscriptionUrl, $case);
        }
    }

    /** Oldest first, read until as many subscriptions as the total were given: a row shifted onto the next page is not counted twice. */
    public function testEverySubscriptionIsListedPagedToTheTotal(): void
    {
        $provider = $this->provider([
            self::json(200, self::page([self::subscription(), self::subscription(['id' => 8, 'username' => 'sara_2'])], 4)),
            self::json(200, self::page([self::subscription(['id' => 8, 'username' => 'sara_2']), self::subscription(['id' => 9, 'username' => 'reza_3'])], 4, 2)),
            self::json(200, self::page([self::subscription(['id' => 10, 'username' => 'nima_4'])], 4, 3)),
        ]);

        $clients = $provider->listClients();

        self::assertSame(['page=1&limit=100&sort_by=created_at&sort_dir=asc', 'page=2&limit=100&sort_by=created_at&sort_dir=asc', 'page=3&limit=100&sort_by=created_at&sort_dir=asc'], [$this->query(0), $this->query(1), $this->query(2)]);
        self::assertSame(['amir_1', 'sara_2', 'reza_3', 'nima_4'], array_map(static fn($c) => $c->name, $clients), 'one shifted onto the next page comes once, and the fourth is read');
    }

    public function testAPanelThatDoesNotPageIsNotListedAtOnce(): void
    {
        $first = self::page([self::subscription(), self::subscription(['id' => 8, 'username' => 'sara_2'])], 500);
        $provider = $this->provider([self::json(200, $first), self::json(200, $first)]);

        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->listClients()));
        self::assertCount(2, $this->panel->calls(), 'stopped at the page it had already');
    }

    public function testAPanelThatNeverStopsAnsweringPagesIsNotListedAtOnce(): void
    {
        $provider = $this->provider(array_map(static fn(int $i): Response => self::json(200, self::page([self::subscription(['id' => $i, 'username' => "user_{$i}"])], 1_000_000, $i)), range(1, 501)));

        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->listClients()));
        self::assertCount(500, $this->panel->calls());
    }

    public function testALinkIsClaimedByItsAccessKeyOrItsConfigsKeyInOnePass(): void
    {
        $others = self::page([self::subscription(['id' => 8, 'username' => 'sara_2', 'access_key' => 'ffffffffffffffffffffffffffffffff', 'server_key' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d'])], 2);
        $mine = self::page([self::subscription()], 2, 2);
        $links = [
            'its link' => 'https://sub.example.com/guard/' . self::ACCESS_KEY,
            'its link\'s info' => 'https://sub.example.com/guard/' . strtoupper(self::ACCESS_KEY) . '/info',
            'a config' => 'vless://' . self::SERVER_KEY . '@de1.example.com:443?security=reality#amir_1',
        ];
        foreach ($links as $case => $text) {
            $provider = $this->provider([self::json(200, $others), self::json(200, $mine)]);
            self::assertSame('amir_1', $provider->findClientByLink(self::link($text))?->name, $case);
            self::assertSame(['GET /api/subscriptions', 'GET /api/subscriptions'], $this->panel->calls(), "{$case}: the list, never the link's own address");
        }

        // A server key of 32 hex digits is matched as the UUID a config carries.
        $provider = $this->provider([self::json(200, self::page([self::subscription(['server_key' => 'b1c0e3f412344abc8def0123456789ab'])]))]);
        self::assertSame('amir_1', $provider->findClientByLink(self::link('vless://' . self::SERVER_KEY . '@de1.example.com:443#x'))?->name);

        $provider = $this->provider([self::json(200, $others), self::json(200, self::page([], 2, 2))]);
        self::assertNull($provider->findClientByLink(self::link('https://sub.example.com/guard/' . self::ACCESS_KEY)));

        $provider = $this->provider([]);
        self::assertNull($provider->findClientByLink(self::link('https://example.com/some/page-of-a-site')), 'no access key, no config');
        self::assertSame([], $this->panel->calls());
    }

    /** Every match is gathered: an access key wins over a config's key, and two at the same strength claim nothing. */
    public function testALinkTwoSubscriptionsMatchAtTheSameStrengthClaimsNone(): void
    {
        $other = self::subscription(['id' => 8, 'username' => 'other_9', 'access_key' => 'ffffffffffffffffffffffffffffffff']);
        $config = self::link('vless://' . self::SERVER_KEY . '@de1.example.com:443#x');

        $provider = $this->provider([self::json(200, self::page([$other, self::subscription()]))]);
        self::assertNull($provider->findClientByLink($config), 'a config key two subscriptions share hands over neither');

        // A link carrying the access key of one and the config key of another: the access key's.
        $both = self::link('https://sub.example.com/guard/' . self::ACCESS_KEY . "\nvless://0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d@de1.example.com:443#x");
        $provider = $this->provider([self::json(200, self::page([self::subscription(['id' => 8, 'username' => 'other_9', 'access_key' => 'ffffffffffffffffffffffffffffffff', 'server_key' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d']), self::subscription()]))]);
        self::assertSame('amir_1', $provider->findClientByLink($both)?->name);

        // The same subscription on two pages is one match.
        $provider = $this->provider([self::json(200, self::page([self::subscription()], 2)), self::json(200, self::page([self::subscription(), self::subscription(['id' => 8, 'username' => 'sara_2', 'access_key' => 'ffffffffffffffffffffffffffffffff', 'server_key' => 'k2'])], 2, 2))]);
        self::assertSame('amir_1', $provider->findClientByLink($config)?->name);
    }

    /**
     * A sign-in that fails before a create — or again after the panel refused the key it had — sent no create: the shop
     * neither looks for one nor counts it as maybe made. One that fails before the switch-off after a create is one after
     * that create.
     */
    public function testAFailedSignInBeforeACreateSentNoCreate(): void
    {
        $failures = [
            'its 502 in JSON' => self::json(502, ['message' => 'bad gateway']),
            'a proxy\'s 502 page' => new Response(502, ['Content-Type' => 'text/html'], '<html><body>Bad Gateway</body></html>'),
            'its answer cut short' => new Response(200, ['Content-Type' => 'application/json'], '{"token":"ey'),
        ];
        foreach ($failures as $case => $answer) {
            $provider = $this->signingIn([$answer]);
            $failure = self::failure(static fn() => $provider->createClient(['3'], new ClientSpec('amir_1')));
            self::assertFalse($failure->mayHaveBeenDone(), $case);
            self::assertSame(['POST /api/admins/token'], $this->panel->calls(), "{$case}: no create sent");
        }

        $refused = new Response(401, ['Content-Type' => 'text/plain'], 'Invalid or expired credentials');
        $provider = $this->signingIn([self::json(200, self::signedIn()), self::json(200, self::lookup([], 0)), $refused, self::json(502, ['message' => 'bad gateway'])]);
        self::assertNull($provider->findClient('amir_1'));
        $failure = self::failure(static fn() => $provider->createClient(['3'], new ClientSpec('amir_1')));
        self::assertFalse($failure->mayHaveBeenDone(), 'the create was refused with the key, and the sign-in again failed');
        self::assertSame(['POST /api/admins/token', 'GET /api/subscriptions', 'POST /api/subscriptions', 'POST /api/admins/token'], $this->panel->calls());

        $provider = $this->signingIn([self::json(200, self::signedIn()), self::json(201, [self::subscription(['limit_usage' => 0, 'limit_expire' => 0])]), $refused, self::json(502, ['message' => 'bad gateway'])]);
        $failure = self::failure(static fn() => $provider->createClient(['3'], new ClientSpec('amir_1', enabled: false)));
        self::assertTrue($failure->mayHaveBeenDone(), 'made: the switch-off\'s sign-in again failed after the create');
        self::assertSame(['POST /api/admins/token', 'POST /api/subscriptions', 'POST /api/subscriptions/disable', 'POST /api/admins/token'], $this->panel->calls());
    }

    /**
     * GET /api/subscriptions/{username}/links (doc.json: SubcriptionLinksResponse): each item's `link`, kept only when it
     * carries the subscription's `server_key` — an owner's statistic configs (1.1.1.1 under a random id) are mixed in —,
     * then cleaned. The key is looked for in the link whatever its scheme — a scheme ClientLink does not read, a key in
     * its query, a vmess config's JSON —, and among a Shadowsocks config's credentials inside its base64.
     */
    public function testConfigsAreTheLinksThatCarryTheSubscriptionsServerKey(): void
    {
        $vless = 'vless://' . self::SERVER_KEY . '@de1.example.com:443?security=reality&type=tcp&sni=www.example.org#Germany';
        $trojan = 'trojan://' . self::SERVER_KEY . '@de2.example.com:8443?security=tls&type=ws#Germany%20Trojan';
        $vmess = 'vmess://' . base64_encode((string) json_encode(['v' => '2', 'ps' => 'Germany VMess', 'add' => 'de1.example.com', 'port' => '2083', 'id' => self::SERVER_KEY, 'net' => 'ws', 'tls' => 'tls']));
        $anytls = 'anytls://' . self::SERVER_KEY . '@de4.example.com:443#Germany%20AnyTLS';
        $ss = 'ss://' . base64_encode('chacha20-ietf-poly1305:' . self::SERVER_KEY) . '@de3.example.com:8388#Germany%20SS';
        $wireguard = 'wireguard://de5.example.com:51820?publickey=' . rawurlencode('kLm+NoPq/' . self::SERVER_KEY) . '#Germany%20WG';
        $item = static fn(string $link, string $label = 'Germany'): array => ['label' => $label, 'link' => $link, 'link_name' => $label];
        $provider = $this->provider([self::json(200, self::lookup([self::subscription()])), self::json(200, ['username' => 'amir_1', 'links' => [
            $item('vless://5d1e4c2a-8b7f-4e3d-9a1c-2f6b8e0d4a71@1.1.1.1:443?security=none#%F0%9F%93%85%20Days%20left%3A%2012', 'statistic'),
            $item($vless),
            $item($trojan),
            $item('vless://' . self::SERVER_KEY . '@127.0.0.1:443#Info'),
            $item($vmess),
            $item($anytls),
            $item('anytls://0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d@de4.example.com:443#Another'),
            $item($ss),
            $item($wireguard),
            ['label' => 'empty', 'link_name' => 'empty'],
            $item($vless),
        ]])]);

        self::assertSame([$vless, $trojan, $vmess, $anytls, $ss, $wireguard], $provider->configsOf('amir_1'));
        self::assertSame(['GET /api/subscriptions', 'GET /api/subscriptions/amir_1/links'], $this->panel->calls(), 'the subscription for its key, then its links by the admin API — never its public link');
        self::assertSame(self::LOOKUP, $this->query(0));
        self::assertSame(self::KEY, $this->panel->request(1)->getHeaderLine('X-API-Key'));

        // A server key of 32 hex digits: its configs carry it as a UUID.
        $provider = $this->provider([self::json(200, self::lookup([self::subscription(['server_key' => 'b1c0e3f412344abc8def0123456789ab'])])), self::json(200, ['username' => 'amir_1', 'links' => [$item($vless)]])]);
        self::assertSame([$vless], $provider->configsOf('amir_1'));

        // A key of a panel's own alphabet, percent-encoded in a link no reader of the shop's parses.
        $encoded = 'wireguard://de5.example.com:51820?privatekey=Wg%2BKey%2F0123456789abc%3D#Germany%20WG';
        $provider = $this->provider([self::json(200, self::lookup([self::subscription(['server_key' => 'Wg+Key/0123456789abc='])])), self::json(200, ['username' => 'amir_1', 'links' => [$item($encoded), $item($vless)]])]);
        self::assertSame([$encoded], $provider->configsOf('amir_1'));

        // No server key — or one too short to be minted — is in every config: none is taken for the subscription's.
        foreach (['', 'abc'] as $key) {
            $provider = $this->provider([self::json(200, self::lookup([self::subscription(['server_key' => $key])])), self::json(200, ['username' => 'amir_1', 'links' => [$item('vless://5d1e4c2a-8b7f-4e3d-9a1c-2f6b8e0d4a71@1.1.1.1:443#abc', 'statistic'), $item($vless)]])]);
            self::assertSame([], $provider->configsOf('amir_1'), "server key \"{$key}\"");
        }

        // Go's null list, and an answer without the list.
        $provider = $this->provider([self::json(200, self::lookup([self::subscription()])), self::json(200, ['username' => 'amir_1', 'links' => null])]);
        self::assertSame([], $provider->configsOf('amir_1'));
        $provider = $this->provider([self::json(200, self::lookup([self::subscription()])), self::json(200, ['username' => 'amir_1'])]);
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->configsOf('amir_1')));
    }

    public function testConfigsOfASubscriptionThePanelDoesNotHaveAreNotFound(): void
    {
        $provider = $this->provider([self::json(200, self::lookup([]))]);
        self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $provider->configsOf('amir_1')));
        self::assertSame(['GET /api/subscriptions'], $this->panel->calls());

        // Deleted between the two reads: Guard's 404 there, and the list without it.
        $gone = self::json(404, ['message' => 'subscription not found']);
        $provider = $this->provider([self::json(200, self::lookup([self::subscription()])), $gone, self::json(200, self::lookup([]))]);
        self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $provider->configsOf('amir_1')));

        // Still in the list: the 404 is the route's.
        $provider = $this->provider([self::json(200, self::lookup([self::subscription()])), $gone, self::json(200, self::lookup([self::subscription()]))]);
        self::assertInstanceOf(GuardApiException::class, self::failure(static fn() => $provider->configsOf('amir_1')));
    }

    /**
     * An older Guard has no such route and answers it with its dashboard and a 200: that panel gives no configs — said
     * so, with a word to update it, and nothing against the server. A proxy's error page is still the server's failure.
     */
    public function testAnOlderGuardAnsweringWithItsDashboardGivesNoConfigs(): void
    {
        $provider = $this->provider([self::json(200, self::lookup([self::subscription()])), new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], '<!doctype html><html><head><title>Guard</title></head><body><div id="root"></div></body></html>')]);
        $failure = self::failure(static fn() => $provider->configsOf('amir_1'));
        self::assertInstanceOf(UnsupportedOperationException::class, $failure);
        self::assertStringContainsString('Update Guard', $failure->getMessage());
        self::assertFalse($failure->unavailable(), 'the server is not left alone for it');

        $provider = $this->provider([self::json(200, self::lookup([self::subscription()])), new Response(502, ['Content-Type' => 'text/html'], '<html><body>Bad Gateway</body></html>')]);
        $failure = self::failure(static fn() => $provider->configsOf('amir_1'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertTrue($failure->unavailable());
    }

    /**
     * The client of a panel answering `$responses` in order, at `$base`.
     *
     * @param list<Response> $responses
     * @param array<string, mixed> $meta
     */
    private function provider(array $responses, array $meta = [], string $base = 'https://guard.example'): ProviderInterface
    {
        $this->app(); // registers the encrypter the Server casts need

        $this->panel = new FakePanel();
        $this->panel->raw(...$responses);
        $server = new Server(['name' => 'GD', 'driver' => 'guard', 'base_url' => $base, 'api_token' => self::KEY, 'meta' => $meta]);

        return $this->service(GuardDriver::class)->connect($server, new PanelHttp($this->panel->client(), new NullLogger()));
    }

    /**
     * The client of a panel answering `$responses` in order, signing in with an admin's username and password.
     *
     * @param list<Response> $responses
     */
    private function signingIn(array $responses): ProviderInterface
    {
        $this->panel = new FakePanel();
        $this->panel->raw(...$responses);
        $connection = new PanelConnection('https://guard.example');

        return new GuardProvider(new GuardClient(new PanelHttp($this->panel->client(), new NullLogger()), $connection, new PanelCredentials(AuthMode::Password, username: 'admin', password: 'Adm1n-Pass-0123')), $connection);
    }

    /** @return array<string, mixed> POST /api/admins/token's answer, the admin's own key in it. */
    private static function signedIn(): array
    {
        return ['token' => 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJhZG1pbiJ9.c2lnbmF0dXJl', 'type' => 'bearer', 'admin' => ['id' => 1, 'username' => 'admin', 'role' => 'owner', 'api_key' => 'b7a1d2e4f6a8c0b3d5e3f9a1c7e2b8d6']];
    }

    private function query(int $index): string
    {
        return $this->panel->request($index)->getUri()->getQuery();
    }

    /**
     * A subscription as Guard answers one (SubcriptionResponse): on hold for a month, 4 GiB of its 30 used.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function subscription(array $overrides = []): array
    {
        return $overrides + [
            'id' => 7,
            'username' => 'amir_1',
            'owner_id' => 2,
            'owner_username' => 'seller1',
            'enabled' => true,
            'activated' => false,
            'access_key' => self::ACCESS_KEY,
            'server_key' => self::SERVER_KEY,
            'subscription_link' => 'https://sub.example.com/guard/' . self::ACCESS_KEY,
            'services' => [3],
            'limit_usage' => 30 * self::GIB,
            'limit_expire' => -self::MONTH,
            'total_usage' => 5 * self::GIB,
            'reset_usage' => self::GIB,
            'on_hold_since' => '2026-12-01T10:00:00Z',
            'on_hold_timeout_days' => 0,
            'created_at' => '2026-12-01T10:00:00Z',
            'updated_at' => '2026-12-01T10:00:00Z',
            'expired_at' => '0001-01-01T00:00:00Z',
            'first_online_at' => '0001-01-01T00:00:00Z',
            'last_online_at' => '0001-01-01T00:00:00Z',
            'note' => '42 | amir',
            'telegram_id' => '42',
            'renewals' => [],
        ];
    }

    /** @return array<string, mixed> A service as GET /api/services lists it to a seller (ServiceResponse). */
    private static function serviceRow(int $id, string $name): array
    {
        return ['id' => $id, 'name' => $name, 'nodes' => [], 'admin_ids' => [], 'auto_node_ids' => [], 'created_at' => '2026-11-01T10:00:00Z', 'updated_at' => '2026-11-01T10:00:00Z'];
    }

    /**
     * A page of a list (PaginatedResponse).
     *
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private static function page(array $items, ?int $total = null, int $page = 1): array
    {
        return ['items' => $items, 'page' => $page, 'limit' => 100, 'total' => $total ?? count($items)];
    }

    /**
     * The list filtered to one name, as a lookup asks it.
     *
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private static function lookup(array $items, ?int $total = null): array
    {
        return ['items' => $items, 'page' => 1, 'limit' => 100, 'total' => $total ?? count($items)];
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
