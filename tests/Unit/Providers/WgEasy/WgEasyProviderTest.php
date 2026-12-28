<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\WgEasy;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\WgEasy\WgEasyApiException;
use App\Modules\Providers\Drivers\WgEasy\WgEasyClient;
use App\Modules\Providers\Drivers\WgEasy\WgEasyProvider;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\ConfigFile;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;

/**
 * The generic ProviderInterface on wg-easy: clients found by a name the panel does not keep unique and written by their
 * id, every write read back since the panel says yes to one on a client it does not have; no traffic limit; a term as a
 * deadline, and what the panel does by itself when it passes; a client posted back whole; its file; and the list in
 * pages, as the panel's next release gives it.
 */
final class WgEasyProviderTest extends TestCase
{
    use CatchesPanelFailures;

    private const NOW = '2026-12-28 12:00:00';
    private const DAY = 86400;
    private const LATER = '2027-01-27T12:00:00.000Z';
    private const PAST = '2026-12-27T00:00:00.000Z';

    private FakePanel $panel;
    private Logger $logger;
    private TestHandler $log;

    protected function setUp(): void
    {
        Carbon::setTestNow(new Carbon(self::NOW, 'UTC'));
        $this->log = new TestHandler();
        $this->logger = new Logger('test', [$this->log], [new PsrLogMessageProcessor()]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    // --- the connection --------------------------------------------------------------------------------------------

    public function testTheConnectionTestProvesThePanelItsAdminAndItsRelease(): void
    {
        foreach ([[], self::page([])] as $list) {
            $this->provider([self::interface(), $list, self::defaults()])->testConnection();
            self::assertSame(['GET /api/admin/interface', 'GET /api/client', 'GET /api/admin/userconfig'], $this->panel->calls(), 'never what asks GitHub first');
        }

        $old = self::interface();
        unset($old['jC']);
        $provider = $this->provider([$old]);
        $failure = self::failure(static fn() => $provider->testConnection());
        self::assertInstanceOf(WgEasyApiException::class, $failure);
        self::assertTrue($failure->unavailable(), '15.0 and 15.1');
        self::assertStringContainsString(WgEasyClient::FLOOR, $failure->hint);
    }

    public function testAnotherSitesJsonIsNoConnection(): void
    {
        foreach ([[['status' => 'ok']], [[['id' => 1, 'name' => 'x']]], [self::interface(), ['status' => 'ok']]] as $answers) {
            $provider = $this->provider($answers);
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->testConnection()));
        }
    }

    public function testWhatThePanelDoesNotHaveIsSaidWithoutAskingIt(): void
    {
        $provider = $this->provider([]);

        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->status()));
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->rotateClientCredentials('amir_1')));
        self::assertSame([[], false], [$provider->listInbounds(), $provider->servesSubscriptions()]);
        $link = ClientLink::find('https://vpn.test/cnf/1a2b3c4d');
        self::assertNotNull($link);
        self::assertNull($provider->findClientByLink($link));
        self::assertSame([], $this->panel->calls());
    }

    // --- a new client ----------------------------------------------------------------------------------------------

    public function testAClientIsMadeOnceItsNameIsFreeAndReadBack(): void
    {
        $client = $this->provider([[], ...self::roomy(), self::made(7), [self::client(['transferRx' => 0, 'transferTx' => 0])]])->createClient([], self::spec());

        self::assertSame(['GET /api/client', 'GET /api/admin/interface', 'GET /api/client', 'POST /api/client', 'GET /api/client'], $this->panel->calls());
        parse_str($this->panel->request(0)->getUri()->getQuery(), $query);
        self::assertSame(['filter' => 'amir_1', 'sortBy' => 'createdAt', 'sort' => 'asc', 'page' => '1', 'pageSize' => '100'], $query);
        self::assertSame(['name' => 'amir_1', 'expiresAt' => self::LATER], $this->panel->params(3), 'all the panel takes');
        self::assertSame(['amir_1', true, 0, 0], [$client->name, $client->enabled, $client->usedBytes(), $client->totalBytes]);
        self::assertSame(1801051200, $client->expiry->deadline()?->getTimestamp());
        self::assertSame([null, null], [$client->subscriptionUrl, $client->ipLimit], 'neither a link nor a limit of devices');
    }

    public function testATrafficLimitIsRefusedBeforeAnythingIsSent(): void
    {
        $spec = new ClientSpec('amir_1', 1);
        foreach ([static fn(ProviderInterface $p) => $p->createClient([], $spec), static fn(ProviderInterface $p) => $p->updateClient($spec)] as $call) {
            $provider = $this->provider([]);
            $failure = self::failure(static fn() => $call($provider));
            self::assertInstanceOf(WgEasyApiException::class, $failure);
            self::assertStringContainsString('حجم نامحدود', $failure->hint);
            self::assertSame([false, false, false], [$failure->mayHaveBeenDone(), $failure->unavailable(), $failure->httpStatus === 409]);
            self::assertSame([], $this->panel->calls());
        }
    }

    public function testATermIsADeadlineAndOneGoneByIsPutJustAhead(): void
    {
        foreach ([
            [Expiry::never(), null],
            [Expiry::afterFirstUse(self::DAY), '2026-12-29T12:00:00.000Z'],
            [Expiry::at(new \DateTimeImmutable('2027-01-27 15:30:00 +03:30')), self::LATER],
            [Expiry::at(new \DateTimeImmutable('2026-12-01 00:00:00 UTC')), '2026-12-28T12:02:00.000Z'],
        ] as [$expiry, $sent]) {
            $this->provider([[], ...self::roomy(), self::made(7), [self::client(['expiresAt' => $sent])]])->createClient([], new ClientSpec('amir_1', expiry: $expiry));
            self::assertSame(['name' => 'amir_1', 'expiresAt' => $sent], $this->panel->params(3));
        }
    }

    public function testATakenNameIsRefusedBeforeAnythingIsSentAndOneThatHoldsItIsNot(): void
    {
        foreach ([[self::client()], [self::client(), self::client(['id' => 9])]] as $there) {
            $provider = $this->provider([$there]);
            $failure = self::failure(static fn() => $provider->createClient([], self::spec()));
            self::assertInstanceOf(WgEasyApiException::class, $failure);
            self::assertSame(409, $failure->httpStatus);
            self::assertSame(['GET /api/client'], $this->panel->calls());
        }

        $others = [self::client(['id' => 3, 'name' => 'amir_10']), self::client(['id' => 4, 'name' => 'AMIR_1'])];
        $this->provider([$others, ...self::roomy(), self::made(7), [...$others, self::client()]])->createClient([], self::spec());
        self::assertCount(5, $this->panel->calls());
    }

    public function testAClientWantedOffIsSwitchedOffAndTakenBackWhenThatIsRefused(): void
    {
        $spec = new ClientSpec('amir_1', enabled: false);

        $client = $this->provider([[], ...self::roomy(), self::made(7), self::YES, [self::client(['enabled' => false, 'expiresAt' => null])]])->createClient([], $spec);
        self::assertSame(['POST /api/client', 'POST /api/client/7/disable', 'GET /api/client'], array_slice($this->panel->calls(), 3));
        self::assertFalse($client->enabled);

        $provider = $this->provider([[], ...self::roomy(), self::made(7), self::refusal(500), self::YES]);
        self::assertFalse(self::failure(static fn() => $provider->createClient([], $spec))->mayHaveBeenDone(), 'taken back: nothing is left');
        self::assertSame('DELETE /api/client/7', $this->panel->calls()[5]);

        $provider = $this->provider([[], ...self::roomy(), self::made(7), self::refusal(500), self::refusal(500), [self::client()]]);
        self::assertTrue(self::failure(static fn() => $provider->createClient([], $spec))->mayHaveBeenDone(), 'there still, switched on');
    }

    public function testOfTwoClientsMadeAtOnceTheFirstKeepsTheName(): void
    {
        $both = [self::client(['id' => 7]), self::client(['id' => 8])];

        self::assertSame('amir_1', $this->provider([[], ...self::roomy(), self::made(7), $both])->createClient([], self::spec())->name);

        $provider = $this->provider([[], ...self::roomy(), self::made(8), $both, self::YES]);
        $failure = self::failure(static fn() => $provider->createClient([], self::spec()));
        self::assertInstanceOf(WgEasyApiException::class, $failure);
        self::assertSame([409, false], [$failure->httpStatus, $failure->mayHaveBeenDone()]);
        self::assertSame('DELETE /api/client/8', $this->panel->calls()[5], 'its own, by its id');

        $provider = $this->provider([[], ...self::roomy(), self::made(8), $both, self::refusal(500), $both]);
        self::assertTrue(self::failure(static fn() => $provider->createClient([], self::spec()))->mayHaveBeenDone());
    }

    public function testAClientMadeOtherwiseThanAskedIsTakenBack(): void
    {
        foreach ([['expiresAt' => null], ['enabled' => false]] as $otherwise) {
            $provider = $this->provider([[], ...self::roomy(), self::made(7), [self::client($otherwise)], self::YES]);
            $failure = self::failure(static fn() => $provider->createClient([], self::spec()));
            self::assertInstanceOf(WgEasyApiException::class, $failure);
            self::assertFalse($failure->mayHaveBeenDone());
            self::assertSame('DELETE /api/client/7', $this->panel->calls()[5]);

            $provider = $this->provider([[], ...self::roomy(), self::made(7), [self::client($otherwise)], self::refusal(500), [self::client($otherwise)]]);
            self::assertTrue(self::failure(static fn() => $provider->createClient([], self::spec()))->mayHaveBeenDone(), 'there still');
        }
    }

    /** While WireGuard takes no change, the panel deletes the row and then answers a 500: nothing is left to look for. */
    public function testAClientTakenBackThoughThePanelAnsweredAnErrorIsNotLeft(): void
    {
        $spec = self::spec();
        $dead = self::client(['transferRx' => null, 'transferTx' => null]);
        $first = self::client(['id' => 3]);
        foreach ([
            'never handed to WireGuard' => [[self::made(7), [$dead], self::refusal(500), []], $spec],
            'not switched off' => [[self::made(7), self::refusal(500), self::refusal(500), []], new ClientSpec('amir_1', enabled: false)],
            'second by its name' => [[self::made(7), [$first, self::client()], self::refusal(500), [$first]], $spec],
        ] as $case => [$answers, $asked]) {
            $provider = $this->provider([[], ...self::roomy(), ...$answers]);
            self::assertFalse(self::failure(static fn() => $provider->createClient([], $asked), $case)->mayHaveBeenDone(), $case);
            self::assertSame(['DELETE /api/client/7', 'GET /api/client'], array_slice($this->panel->calls(), -2), $case);
        }
    }

    public function testACreateThatCannotBeReadBackMayHaveBeenDone(): void
    {
        foreach ([[[], ...self::roomy(), self::YES], [[], ...self::roomy(), self::made(7), self::refusal(500)], [[], ...self::roomy(), self::made(7), []], [[], ...self::roomy(), self::made(7), PanelFailures::curl(PanelFailures::TIMEOUT)]] as $answers) {
            $provider = $this->provider($answers);
            self::assertTrue(self::failure(static fn() => $provider->createClient([], self::spec()))->mayHaveBeenDone());
        }
    }

    // --- a change --------------------------------------------------------------------------------------------------

    /** The panel takes no part of a client: all of it goes back as it was read, a field of a later release too. */
    public function testAnUpdatePostsTheClientBackWholeWithItsEndAndSwitchChanged(): void
    {
        $whole = self::whole(['expiresAt' => self::PAST, 'enabled' => false, 'dns' => ['1.1.1.1'], 'aFieldOfTheNextRelease' => ['x' => 1], 'privateKey' => 'secret-1', 'preSharedKey' => 'secret-2']);
        $client = $this->provider([[self::client(['expiresAt' => self::PAST, 'enabled' => false])], $whole, self::YES, [self::client()]])->updateClient(self::spec());

        self::assertSame(['GET /api/client', 'GET /api/client/7', 'POST /api/client/7', 'GET /api/client'], $this->panel->calls());
        $sent = $this->panel->params(2);
        unset($whole['privateKey'], $whole['preSharedKey']);
        self::assertEquals(['expiresAt' => self::LATER, 'enabled' => true] + $whole, $sent, 'an ended client renewed is switched on by the same change; its keys are not sent');
        self::assertStringContainsString('"serverAllowedIps":[]', (string) $this->panel->request(2)->getBody(), 'an empty list stays a list');
        self::assertSame([true, 300, 1801051200], [$client->enabled, $client->usedBytes(), $client->expiry->deadline()?->getTimestamp()]);
    }

    public function testAnUpdateLeavesTheSwitchAsAskedAndSendsAnEndedClientOff(): void
    {
        $this->provider([[self::client()], self::whole(), self::YES, [self::client(['enabled' => false])]])->updateClient(self::spec(enabled: false));
        self::assertFalse($this->panel->params(2)['enabled']);

        // A refund that ends the service now: the panel would switch it off within the minute, and its master refuses it on.
        $ended = new ClientSpec('amir_1', expiry: Expiry::at(new \DateTimeImmutable(self::NOW . ' UTC')));
        $client = $this->provider([[self::client()], self::whole(), self::YES, [self::client(['enabled' => false, 'expiresAt' => '2026-12-28T12:00:00.000Z'])]])->updateClient($ended);
        self::assertSame([false, '2026-12-28T12:00:00.000Z'], [$this->panel->params(2)['enabled'], $this->panel->params(2)['expiresAt']]);
        self::assertFalse($client->enabled);
    }

    public function testAnUpdateIsHeldToWhatItSent(): void
    {
        foreach ([['expiresAt' => null], ['enabled' => false]] as $otherwise) {
            $provider = $this->provider([[self::client()], self::whole(), self::YES, [self::client($otherwise)]]);
            $failure = self::failure(static fn() => $provider->updateClient(self::spec()));
            self::assertInstanceOf(WgEasyApiException::class, $failure);
            self::assertTrue($failure->mayHaveBeenDone());
            self::assertNotSame('', $failure->hint);
        }

        $provider = $this->provider([[self::client()], self::whole(['name' => 'reza'])]);
        self::assertFalse(self::failure(static fn() => $provider->updateClient(self::spec()))->mayHaveBeenDone(), 'renamed meanwhile: nothing sent');
    }

    public function testASwitchIsSentOnlyWhenNotAsAsked(): void
    {
        $this->provider([[self::client()], self::YES, [self::client(['enabled' => false])]])->setClientEnabled('amir_1', false);
        self::assertSame(['GET /api/client', 'POST /api/client/7/disable', 'GET /api/client'], $this->panel->calls());

        $this->provider([[self::client(['enabled' => false])], self::YES, [self::client()]])->setClientEnabled('amir_1', true);
        self::assertSame('POST /api/client/7/enable', $this->panel->calls()[1]);

        foreach ([[[], true], [['enabled' => false], false], [['enabled' => false, 'expiresAt' => self::PAST], true]] as [$there, $enabled]) {
            $this->provider([[self::client($there)]])->setClientEnabled('amir_1', $enabled);
            self::assertCount(1, $this->panel->calls(), 'as asked already, or ended: its renewal switches it on');
        }

        $provider = $this->provider([[self::client()], self::YES, [self::client()], self::YES]);
        self::assertTrue(self::failure(static fn() => $provider->setClientEnabled('amir_1', false))->mayHaveBeenDone(), 'a yes that switched nothing');
    }

    /**
     * The panel writes a switch down before it hands it to WireGuard. Left in the row, one that failed takes effect with
     * the next change that gets through, long after the shop said that nothing changed.
     */
    public function testASwitchThatFailsPutsTheClientsRowBackAsItWas(): void
    {
        $on = self::client();
        $off = self::client(['enabled' => false]);
        $left = self::client(['enabled' => false, 'transferRx' => 5, 'transferTx' => 5]);
        $dead = self::client(['transferRx' => null, 'transferTx' => null]);
        $timeout = PanelFailures::curl(PanelFailures::TIMEOUT);
        $switch = static fn(bool $enabled): \Closure => static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', $enabled);
        $delete = static fn(ProviderInterface $p) => $p->deleteClient('amir_1');

        foreach ([
            'off, an error' => [$switch(false), $on, [self::refusal(500), [$left]], '/enable'],
            'off, a yes' => [$switch(false), $on, [self::YES, [$left]], '/enable'],
            'off, no answer to it nor to the look after' => [$switch(false), $on, [$timeout, $timeout], '/enable'],
            'on, an error' => [$switch(true), $off, [self::refusal(500), [$dead]], '/disable'],
            'a delete, an error' => [$delete, $on, [self::refusal(500), [$left]], '/enable'],
            'a delete, a yes' => [$delete, $on, [self::YES, [$left]], '/enable'],
        ] as $case => [$call, $before, $answers, $back]) {
            // The switch back is written down too before the panel fails at it: its row says so.
            foreach (['taken' => [self::YES], 'written down' => [self::refusal(500), [$before]]] as $how => $backAgain) {
                $provider = $this->provider([[$before], ...$answers, ...$backAgain]);
                self::assertTrue(self::failure(static fn() => $call($provider), $case)->mayHaveBeenDone(), $case);
                self::assertSame("POST /api/client/7{$back}", array_values(preg_grep('/^GET /', $this->panel->calls(), PREG_GREP_INVERT) ?: [])[1], "{$case}, {$how}");
                self::assertCount(count($answers) + count($backAgain) + 1, $this->panel->calls(), "{$case}, {$how}");
                self::assertSame([], $this->log->getRecords(), "{$case}, {$how}");
            }

            $provider = $this->provider([[$before], ...$answers, self::refusal(500), $timeout]);
            self::failure(static fn() => $call($provider), $case);
            self::assertTrue($this->log->hasErrorThatContains('amir_1'), "{$case}: nobody can say that it is back");
            $this->log->clear();
        }

        // WireGuard took the switch, unseen, and not the switch back: only the row is as it was.
        foreach (['off' => [$switch(false), $on, $dead], 'on' => [$switch(true), $off, $left], 'a delete' => [$delete, $on, $dead]] as $case => [$call, $before, $apart]) {
            $provider = $this->provider([[$before], $timeout, $timeout, self::refusal(500), [$apart]]);
            self::failure(static fn() => $call($provider), $case);
            self::assertTrue($this->log->hasErrorThatContains('amir_1'), "{$case}: the row is back, WireGuard is not");
            $this->log->clear();
        }
    }

    public function testARowIsPutBackOnlyWhereItsClientHadIt(): void
    {
        $left = self::client(['enabled' => false, 'transferRx' => 5, 'transferTx' => 5]);
        $ended = self::client(['expiresAt' => self::PAST]);
        foreach (['off already' => [$left, [$left]], 'ended: the panel switches it off itself' => [$ended, [['enabled' => false] + $ended]], 'refused: nothing was written' => [self::client(), null]] as $case => [$before, $after]) {
            $provider = $this->provider($after === null ? [[$before], self::refusal(400)] : [[$before], self::refusal(500), $after]);
            self::failure(static fn() => $provider->setClientEnabled('amir_1', false), $case);
            self::assertSame(['POST /api/client/7/disable'], array_values(preg_grep('/^POST /', $this->panel->calls()) ?: []), $case);
        }
    }

    /** The panel fails after WireGuard took the change (its firewall's rules): what the list says is what was done. */
    public function testASwitchThatWasMadeIsDoneThoughThePanelAnsweredAnError(): void
    {
        $off = self::client(['enabled' => false]);
        $this->provider([[self::client()], self::refusal(500), [$off]])->setClientEnabled('amir_1', false);
        self::assertSame(['GET /api/client', 'POST /api/client/7/disable', 'GET /api/client'], $this->panel->calls());

        $this->provider([[self::client()], self::refusal(500), [$off], self::refusal(500), []])->deleteClient('amir_1');
        self::assertSame(['DELETE /api/client/7', 'GET /api/client'], array_slice($this->panel->calls(), 3));
    }

    public function testADeleteThatFailedIsDoneOnceTheClientIsGoneFromTheList(): void
    {
        $dead = self::client(['transferRx' => null, 'transferTx' => null]);
        foreach ([self::refusal(500), PanelFailures::curl(PanelFailures::TIMEOUT)] as $failure) {
            $this->provider([[$dead], $failure, [self::client(['id' => 9, 'name' => 'amir_10'])]])->deleteClient('amir_1');
            self::assertSame(['GET /api/client', 'DELETE /api/client/7', 'GET /api/client'], $this->panel->calls());

            foreach (['there still' => [$dead], 'not said' => self::refusal(500)] as $case => $look) {
                $provider = $this->provider([[$dead], $failure, $look]);
                self::assertTrue(self::failure(static fn() => $provider->deleteClient('amir_1'), $case)->mayHaveBeenDone(), $case);
            }
        }

        $provider = $this->provider([[$dead], self::refusal(400)]);
        self::assertFalse(self::failure(static fn() => $provider->deleteClient('amir_1'))->mayHaveBeenDone(), 'refused: nothing to look for');
    }

    public function testADeleteGoesByTheClientsId(): void
    {
        $this->provider([[self::client(['id' => 6, 'name' => 'amir_10']), self::client(['enabled' => false])], self::YES])->deleteClient('amir_1');

        self::assertSame(['GET /api/client', 'DELETE /api/client/7'], $this->panel->calls(), 'one WireGuard has not');

        $dead = self::client(['transferRx' => null, 'transferTx' => null]);
        $this->provider([[$dead], self::YES])->deleteClient('amir_1');
        self::assertSame('DELETE /api/client/7', $this->panel->calls()[1], 'nor one it never got');
    }

    /** Deleted at once on a panel that fails to tell WireGuard, a client would stay connected with no row to see it by. */
    public function testAClientWireGuardHasIsSwitchedOffAndSeenGoneBeforeItIsDeleted(): void
    {
        $left = self::client(['enabled' => false, 'transferRx' => 5, 'transferTx' => 5]);
        foreach ([self::client(), $left, self::client(['expiresAt' => self::PAST])] as $there) {
            $this->provider([[$there], self::YES, [['enabled' => false, 'transferRx' => null, 'transferTx' => null] + $there], self::YES])->deleteClient('amir_1');
            self::assertSame(['GET /api/client', 'POST /api/client/7/disable', 'GET /api/client', 'DELETE /api/client/7'], $this->panel->calls());
        }

        foreach ([self::refusal(500), self::YES] as $answer) {
            $provider = $this->provider([[self::client()], $answer, [$left], self::YES]);
            $failure = self::failure(static fn() => $provider->deleteClient('amir_1'));
            self::assertInstanceOf(WgEasyApiException::class, $failure);
            self::assertStringContainsString('Server Allowed IPs', $failure->hint);
            self::assertTrue($failure->mayHaveBeenDone());
            self::assertSame([], preg_grep('/^DELETE /', $this->panel->calls()), 'not deleted while it is connected');
        }

        $provider = $this->provider([[self::client()], self::YES, []]);
        self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $provider->deleteClient('amir_1')), 'deleted by hand meanwhile');
    }

    /** The panel zeroes no count, and none holds a client to anything here: a renewal goes on, nobody is cut off for it. */
    public function testAResetLeavesTheClientAlone(): void
    {
        $this->provider([[self::client()]])->resetClientTraffic('amir_1');

        self::assertSame(['GET /api/client'], $this->panel->calls());
    }

    // --- what WireGuard has ----------------------------------------------------------------------------------------

    /** The panel's row says what was written, its count whether WireGuard took it: a client is on when WireGuard has it. */
    public function testAClientIsOnWhenWireGuardHasItWhateverItsRowSays(): void
    {
        $written = $this->provider([[self::client(['transferRx' => null, 'transferTx' => null])]])->findClient('amir_1', presence: true);
        self::assertSame([false, false], [$written?->enabled, $written?->online], 'switched on in the panel, and never handed to WireGuard');
        self::assertTrue($this->provider([[self::client(['transferRx' => 0, 'transferTx' => 0])]])->findClient('amir_1')?->enabled, 'a new one counts from 0');

        $left = self::client(['enabled' => false, 'transferRx' => 5, 'transferTx' => 5]);
        self::assertSame([true, true], [$this->provider([[$left]])->findClient('amir_1')?->enabled, $this->provider([[$left]])->listClients()[0]->enabled], 'switched off in the panel, and connected still');
    }

    public function testAReadThatFindsThePanelAndWireGuardApartWarnsOfTheClientsByName(): void
    {
        $dead = self::client(['transferRx' => null, 'transferTx' => null]);
        $left = self::client(['id' => 8, 'name' => 'reza_1', 'enabled' => false, 'transferRx' => 5, 'transferTx' => 5]);

        $this->provider([[$dead, $left, self::client(['id' => 9, 'name' => 'sara_1']), self::client(['id' => 10, 'name' => 'mina_1', 'enabled' => false])]])->listClients();
        self::assertCount(2, $this->log->getRecords());
        self::assertTrue($this->log->hasWarningThatContains('WireGuard does not have them: they cannot connect (amir_1)'));
        self::assertTrue($this->log->hasWarningThatContains('WireGuard has them still: they stay connected (reza_1)'));

        $this->log->clear();
        $this->provider([[$dead]])->findClient('amir_1');
        self::assertTrue($this->log->hasWarningThatContains('(amir_1)'));

        $this->log->clear();
        $this->provider([[self::client()]])->findClient('amir_1');
        self::assertSame([], $this->log->getRecords());
    }

    public function testAWriteThePanelKeptAndWireGuardDidNotIsNotDone(): void
    {
        $dead = self::client(['transferRx' => null, 'transferTx' => null]);
        $left = self::client(['enabled' => false, 'transferRx' => 5, 'transferTx' => 5]);
        foreach ([
            'create' => [[[], ...self::roomy(), self::made(7), [$dead], self::YES], static fn(ProviderInterface $p) => $p->createClient([], self::spec()), false],
            'create, not taken back' => [[[], ...self::roomy(), self::made(7), [$dead], self::refusal(500), [$dead]], static fn(ProviderInterface $p) => $p->createClient([], self::spec()), true],
            'update' => [[[self::client()], self::whole(), self::YES, [$dead]], static fn(ProviderInterface $p) => $p->updateClient(self::spec()), true],
            'switch off' => [[[self::client()], self::YES, [$left], self::YES], static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false), true],
            'switch on' => [[[self::client(['enabled' => false])], self::YES, [$dead], self::YES], static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true), true],
        ] as $case => [$answers, $call, $mayHave]) {
            $provider = $this->provider($answers);
            $failure = self::failure(static fn() => $call($provider), $case);
            self::assertInstanceOf(WgEasyApiException::class, $failure);
            self::assertStringContainsString('Server Allowed IPs', $failure->hint, $case);
            self::assertSame($mayHave, $failure->mayHaveBeenDone(), $case);
        }
    }

    /** A switch the panel kept and never applied: its row says so already, and only the same switch again tries once more. */
    public function testASwitchWireGuardDidNotTakeIsSentAgain(): void
    {
        $this->provider([[self::client(['enabled' => false, 'transferRx' => 5, 'transferTx' => 5])], self::YES, [self::client(['enabled' => false])]])->setClientEnabled('amir_1', false);
        self::assertSame('POST /api/client/7/disable', $this->panel->calls()[1]);

        $this->provider([[self::client(['transferRx' => null, 'transferTx' => null])], self::YES, [self::client()]])->setClientEnabled('amir_1', true);
        self::assertSame('POST /api/client/7/enable', $this->panel->calls()[1]);
    }

    /** Read as off, such a client's next change is asked for switched off — though nobody switched it off. */
    public function testAChangeOfAClientNeverAppliedLeavesItOn(): void
    {
        $dead = self::client(['transferRx' => null, 'transferTx' => null]);
        self::assertTrue($this->provider([[$dead], self::whole(), self::YES, [self::client()]])->updateClient(self::spec(enabled: false))->enabled);
        self::assertTrue($this->panel->params(2)['enabled']);

        $off = self::client(['enabled' => false]);
        $this->provider([[$off], self::whole(['enabled' => false]), self::YES, [$off]])->updateClient(self::spec(enabled: false));
        self::assertFalse($this->panel->params(2)['enabled'], 'one support switched off stays off');
    }

    // --- what cannot be sold ---------------------------------------------------------------------------------------

    public function testANewClientIsRefusedOnAFullNetworkBeforeItIsSent(): void
    {
        $clients = array_map(static fn(int $id): array => self::client(['id' => $id, 'name' => "other_{$id}"]), range(1, 13));
        foreach ([['ipv4Cidr' => '10.8.0.0/28'], ['ipv6Cidr' => 'fdcc::/124']] as $network) {
            foreach ([$clients, self::page([$clients[0]], 13)] as $list) {
                $provider = $this->provider([[], $network + self::interface(), $list]);
                $failure = self::failure(static fn() => $provider->createClient([], self::spec()));
                self::assertInstanceOf(WgEasyApiException::class, $failure);
                self::assertStringContainsString('برای 13 کلاینت', $failure->hint);
                self::assertStringContainsString('«ظرفیت»', $failure->hint);
                self::assertSame([false, false], [$failure->mayHaveBeenDone(), $failure->httpStatus === 409]);
                self::assertCount(3, $this->panel->calls());
            }

            $this->provider([[], $network + self::interface(), array_slice($clients, 0, 12), self::made(7), [self::client()]])->createClient([], self::spec());
            self::assertCount(5, $this->panel->calls(), 'the last address is sold');
        }
    }

    public function testANameThePanelTakesForNoClientIsRefusedBeforeItIsSent(): void
    {
        foreach (['constructor', 'prototype', '__proto__'] as $name) {
            $provider = $this->provider([[]]);
            $failure = self::failure(static fn() => $provider->createClient([], new ClientSpec($name)));
            self::assertInstanceOf(WgEasyApiException::class, $failure);
            self::assertStringContainsString('نام دیگری', $failure->hint);
            self::assertSame(['GET /api/client'], $this->panel->calls());
            self::assertStringNotContainsString('filter', $this->panel->request(0)->getUri()->getQuery(), 'its filter refuses the word too');
        }
    }

    public function testDefaultsThatMakeEveryFileTooLongAreNoConnection(): void
    {
        $long = '<b 0x' . str_repeat('ab', 1400) . '>';
        foreach ([['defaultI1' => $long], ['defaultI1' => substr($long, 0, 1300), 'defaultI5' => substr($long, 0, 1300)], ['defaultAllowedIps' => array_fill(0, 200, '203.0.113.0/24')]] as $defaults) {
            // It runs AmneziaWG; or v15 does not say, unable to reach GitHub.
            foreach ([['isAwg' => true], self::refusal(500)] as $information) {
                $provider = $this->provider([self::interface(), [], self::defaults($defaults), $information]);
                self::assertInstanceOf(WgEasyApiException::class, self::failure(static fn() => $provider->testConnection()));
            }
            $provider = $this->provider([self::interface(), [], self::defaults($defaults), ['isAwg' => true]]);
            $failure = self::failure(static fn() => $provider->testConnection());
            self::assertInstanceOf(WgEasyApiException::class, $failure);
            self::assertTrue($failure->unavailable());
            self::assertStringContainsString((string) ConfigFile::TEXT_MOST, $failure->hint);
        }
        $this->provider([self::interface(), [], self::defaults(['defaultI1' => substr($long, 0, 2000)])])->testConnection();
        self::assertCount(3, $this->panel->calls(), 'long, and it fits');

        // Plain WireGuard: the panel keeps the old values, shows them nowhere, and writes them into no file.
        $this->provider([self::interface(), [], self::defaults(['defaultI1' => $long]), ['isAwg' => false]])->testConnection();
        self::assertSame('GET /api/information', $this->panel->calls()[3]);
        $provider = $this->provider([self::interface(), [], self::defaults(['defaultAllowedIps' => array_fill(0, 200, '203.0.113.0/24')]), ['isAwg' => false]]);
        self::assertInstanceOf(WgEasyApiException::class, self::failure(static fn() => $provider->testConnection()), 'its Allowed IPs are in every file');
    }

    // --- failures --------------------------------------------------------------------------------------------------

    public function testEveryWriteThatFailsSaysWhetherItMayHaveBeenDoneAndIsSentOnce(): void
    {
        foreach (self::writes() as $write => [$before, $call, $after]) {
            foreach (PanelFailures::all() as $case => [$failure, $mayHave]) {
                $provider = $this->provider([...$before, $failure, ...($mayHave ? $after : [])]);

                self::assertSame($mayHave, self::failure(static fn() => $call($provider), "{$write}: {$case}")->mayHaveBeenDone(), "{$write}: {$case}");
                $calls = $this->panel->calls();
                self::assertCount(count($before) + 1 + ($mayHave ? count($after) : 0), $calls, "{$write}: {$case}");
                self::assertCount(1, array_keys($calls, $calls[count($before)], true), "{$write}: {$case}: sent once");
            }
        }
    }

    public function testAReadThatFailsIsNeverNothingThere(): void
    {
        $one = [self::client()];
        $reads = [
            'a client' => [[], static fn(ProviderInterface $p) => $p->findClient('amir_1')],
            'every client' => [[], static fn(ProviderInterface $p) => $p->listClients()],
            'the client whose file it is' => [[], static fn(ProviderInterface $p) => $p->configsOf('amir_1')],
            'its file' => [[$one], static fn(ProviderInterface $p) => $p->configsOf('amir_1')],
            'the test\'s interface' => [[], static fn(ProviderInterface $p) => $p->testConnection()],
            'the test\'s list' => [[self::interface()], static fn(ProviderInterface $p) => $p->testConnection()],
            'the test\'s settings' => [[self::interface(), []], static fn(ProviderInterface $p) => $p->testConnection()],
        ];
        foreach ($reads as $read => [$before, $call]) {
            foreach (PanelFailures::all() as $case => [$failure]) {
                $provider = $this->provider([...$before, $failure]);
                self::assertNotInstanceOf(NotFoundException::class, self::failure(static fn() => $call($provider), "{$read}: {$case}"), "{$read}: {$case}");
                self::assertCount(count($before) + 1, $this->panel->calls(), "{$read}: {$case}");
            }
        }
    }

    /** A released panel gives its whole list whatever page is asked: one past the host's memory stops only what needs it whole. */
    public function testAListTooLargeForTheHostsMemoryStopsNeitherASaleNorTheConnectionTestNorTheSync(): void
    {
        $large = new Response(200, ['Content-Length' => (string) (PanelHttp::ANSWER_MOST + 1)], '[]');

        self::assertSame('amir_1', $this->provider([[], self::interface(), $large, self::made(7), [self::client()]])->createClient([], self::spec())->name);
        self::assertSame('POST /api/client', $this->panel->calls()[3], 'the panel refuses a full network itself');

        $this->provider([self::interface(), [], self::defaults()])->testConnection();
        parse_str($this->panel->request(1)->getUri()->getQuery(), $query);
        self::assertArrayHasKey('filter', $query, 'asks for no more clients than match, which is none');

        $provider = $this->provider([$large, $large, [self::client()]]);
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->listClients()));
        self::assertSame('amir_1', $provider->findClient('amir_1')?->name, 'then each on its own');
    }

    public function testAReadBeforeAWriteThatFailsSentNoWrite(): void
    {
        foreach (self::writes() + ['reset' => [[[]], static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1')]] as $write => [$before, $call]) {
            foreach (array_keys($before) as $read) {
                $provider = $this->provider([...array_slice($before, 0, $read), PanelFailures::curl(PanelFailures::TIMEOUT)]);
                $failure = self::failure(static fn() => $call($provider), $write);
                self::assertSame([false, true], [$failure->mayHaveBeenDone(), $failure->unavailable()], "{$write}: read {$read}");
            }
        }
    }

    /** To a write on a client it does not have the panel answers an admin "success": it is never sent. */
    public function testEveryWriteOnAClientThePanelDoesNotHaveIsNotFound(): void
    {
        $calls = [
            'update' => static fn(ProviderInterface $p) => $p->updateClient(self::spec()),
            'switch' => static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false),
            'delete' => static fn(ProviderInterface $p) => $p->deleteClient('amir_1'),
            'reset' => static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'),
            'configs' => static fn(ProviderInterface $p) => $p->configsOf('amir_1'),
        ];
        foreach ($calls as $case => $call) {
            $provider = $this->provider([[]]);
            self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $call($provider), $case), $case);
            self::assertSame(['GET /api/client'], $this->panel->calls(), $case);
        }

        // Deleted by hand between the read and the write: gone, whatever the panel said of the write.
        foreach (['update' => [[self::client()], self::whole(), self::YES, []], 'switch' => [[self::client()], self::YES, []]] as $case => $answers) {
            $provider = $this->provider($answers);
            self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $calls[$case]($provider), $case), $case);
        }
    }

    public function testAWriteWhoseReadBackFailsMayHaveBeenDone(): void
    {
        foreach (['update' => [[self::client()], self::whole(), self::YES], 'switch' => [[self::client()], self::YES]] as $case => $answers) {
            $provider = $this->provider([...$answers, PanelFailures::curl('cURL error 7: Failed to connect to vpn.test port 443: Connection refused'), self::YES]);
            self::assertTrue(self::failure(static fn() => $case === 'update' ? $provider->updateClient(self::spec()) : $provider->setClientEnabled('amir_1', false))->mayHaveBeenDone(), $case);
        }
    }

    public function testTwoClientsByOneNameAreNeverGuessedBetween(): void
    {
        $two = [self::client(['id' => 7]), self::client(['id' => 9]), self::client(['id' => 11, 'name' => 'reza'])];
        foreach ([static fn(ProviderInterface $p) => $p->findClient('amir_1'), static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), static fn(ProviderInterface $p) => $p->configsOf('amir_1')] as $call) {
            $provider = $this->provider([$two]);
            $failure = self::failure(static fn() => $call($provider));
            self::assertInstanceOf(WgEasyApiException::class, $failure);
            self::assertStringContainsString('دو کلاینت', $failure->hint);
        }

        self::assertSame(['reza'], array_map(static fn($client): string => $client->name, $this->provider([$two])->listClients()), 'the sync asks for the two on their own, and is told');
    }

    // --- reading ---------------------------------------------------------------------------------------------------

    public function testAClientIsReadWithItsCountItsEndAndItsPresence(): void
    {
        $client = $this->provider([[self::client()]])->findClient('amir_1', presence: true);
        self::assertSame([100, 200, true], [$client?->uploadBytes, $client?->downloadBytes, $client?->online], 'what the panel received is what the customer sent');
        self::assertSame('2026-12-28 11:58:00', $client?->lastOnlineAt?->format('Y-m-d H:i:s'));

        self::assertNull($this->provider([[self::client()]])->findClient('amir_1')?->online, 'not asked');
        self::assertFalse($this->provider([[self::client(['latestHandshakeAt' => '2026-12-28T11:56:59.000Z'])]])->findClient('amir_1', presence: true)?->online);
        self::assertFalse($this->provider([[self::client(['latestHandshakeAt' => null])]])->findClient('amir_1', presence: true)?->online);

        // Switched off, or ended: WireGuard has no such peer, and the panel no count of it.
        $off = $this->provider([[self::client(['enabled' => false, 'transferRx' => null, 'transferTx' => null, 'expiresAt' => '2026-12-27'])]])->findClient('amir_1', presence: true);
        self::assertSame([false, 0, false, '2026-12-27 00:00:00'], [$off?->enabled, $off?->usedBytes(), $off?->online, $off?->expiry->deadline()?->format('Y-m-d H:i:s')], 'a day alone is its start in UTC');

        self::assertNull($this->provider([[self::client(['name' => 'amir_10'])]])->findClient('amir_1'));
    }

    /** The panel's filter folds the case of Latin letters alone: such a name looked for by it would seem gone. */
    public function testANameInAnotherScriptIsLookedForAmongThemAll(): void
    {
        self::assertNotNull($this->provider([[self::client(['name' => 'Émir'])]])->findClient('Émir'));
        self::assertStringNotContainsString('filter', $this->panel->request(0)->getUri()->getQuery());
    }

    public function testEveryClientIsListedInEitherShape(): void
    {
        $rows = array_map(static fn(int $id): array => self::client(['id' => $id, 'name' => "amir_{$id}"]), range(1, 230));

        self::assertCount(230, $this->provider([$rows])->listClients());
        self::assertCount(1, $this->panel->calls(), 'all at once');

        $pages = array_map(static fn(array $page): array => self::page($page, 230), array_chunk($rows, 100));
        self::assertCount(230, $this->provider($pages)->listClients());
        self::assertSame(['1', '2', '3'], array_map(static function (array $entry): string {
            parse_str($entry['request']->getUri()->getQuery(), $query);

            return is_string($query['page'] ?? null) ? $query['page'] : '';
        }, $this->panel->history));
    }

    public function testARowThatIsNoClientIsAFailureNeverOneThatIsOffOrGone(): void
    {
        foreach ([['id' => 0], ['id' => null], ['enabled' => null], ['name' => null]] as $broken) {
            $provider = $this->provider([[$broken + self::client()]]);
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->listClients()));
        }
        foreach (['expiresAt', 'transferRx'] as $field) {
            $row = self::client();
            unset($row[$field]);
            $provider = $this->provider([[$row]]);
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->findClient('amir_1')), $field);
        }
    }

    // --- the file --------------------------------------------------------------------------------------------------

    public function testAClientsConfigIsItsFileAsThePanelWroteIt(): void
    {
        $awg = str_replace('MTU = 1420', "MTU = 1420\nJc = 7\nH1 = 5-90", self::FILE);
        foreach ([self::FILE, $awg] as $text) {
            $configs = $this->provider([[self::client()], new Response(200, ['Content-Type' => 'application/octet-stream'], $text)])->configsOf('amir_1');

            self::assertSame(['GET /api/client', 'GET /api/client/7/configuration'], $this->panel->calls());
            self::assertCount(1, $configs);
            $file = ConfigFile::read($configs[0]);
            self::assertSame(['amir_1.conf', $text . "\n"], [$file?->name, $file?->text]);
        }
    }

    public function testAFileThatWouldNotConnectOrCannotBeCarriedIsNeverHandedOver(): void
    {
        $template = (string) preg_replace('/^PrivateKey.*$/m', "# Configuration template: on the device, uncomment the next line and enter its private key.\n# PrivateKey = <device private key>", self::FILE);
        $long = str_replace('MTU = 1420', 'I1 = <b 0x' . str_repeat('ab', 1400) . '>', self::FILE);
        foreach ([[$template, 'کلید خصوصی'], [$long, 'I1']] as [$text, $says]) {
            $provider = $this->provider([[self::client()], new Response(200, [], $text)]);
            $failure = self::failure(static fn() => $provider->configsOf('amir_1'));
            self::assertInstanceOf(WgEasyApiException::class, $failure);
            self::assertStringContainsString($says, $failure->hint);
            self::assertSame([false, false], [$failure->mayHaveBeenDone(), $failure->unavailable()]);
        }
    }

    // --- the panel's answers ---------------------------------------------------------------------------------------

    private const YES = ['success' => true];

    private const FILE = "[Interface]\nPrivateKey = AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=\nAddress = 10.8.0.2/32, fdcc:ad94:bacf:61a4::cafe:2/128\nMTU = 1420\nDNS = 1.1.1.1\n\n[Peer]\nPublicKey = BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBA=\nPresharedKey = CCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCA=\nAllowedIPs = 0.0.0.0/0, ::/0\nPersistentKeepalive = 0\nEndpoint = vpn.test:51820";

    /**
     * Each write: the answers to what is read before it, the call, and the answers to what follows one that may have been
     * done and was not — the client as it was, and a switch put back.
     *
     * @return array<string, array{list<array<mixed>>, \Closure(ProviderInterface): mixed, list<array<mixed>>}>
     */
    private static function writes(): array
    {
        $on = [self::client()];
        $off = [self::client(['enabled' => false])];

        return [
            'create' => [[[], ...self::roomy()], static fn(ProviderInterface $p) => $p->createClient([], self::spec()), []],
            'update' => [[$on, self::whole()], static fn(ProviderInterface $p) => $p->updateClient(self::spec()), []],
            'switch off' => [[$on], static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false), [$on, self::YES]],
            'switch on' => [[$off], static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true), [$off, self::YES]],
            'delete, its switch first' => [[$on], static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), [$on, self::YES]],
            'delete' => [[$off], static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), [$off]],
        ];
    }

    private static function spec(bool $enabled = true): ClientSpec
    {
        return new ClientSpec('amir_1', expiry: Expiry::afterFirstUse(30 * self::DAY), enabled: $enabled);
    }

    /** @param list<array<mixed>|Response|NetworkException> $answers */
    private function provider(array $answers): WgEasyProvider
    {
        $this->panel = new FakePanel();
        foreach ($answers as $answer) {
            PanelFailures::queue($this->panel, is_array($answer) ? new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($answer)) : $answer);
        }

        return new WgEasyProvider(new WgEasyClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection('https://vpn.test'), new PanelCredentials(AuthMode::Password, username: 'admin', password: 'pw')), $this->logger);
    }

    /** @return array{success: true, clientId: int} */
    private static function made(int $id): array
    {
        return ['success' => true, 'clientId' => $id];
    }

    private static function refusal(int $status): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode(['error' => true, 'statusCode' => $status, 'statusMessage' => 'Server Error', 'message' => 'Server Error']));
    }

    /**
     * @param list<array<string, mixed>> $clients
     * @return array<string, mixed>
     */
    private static function page(array $clients, ?int $total = null): array
    {
        return ['clients' => $clients, 'total' => $total ?? count($clients), 'page' => 1, 'pageSize' => 100];
    }

    /** @return list<array<mixed>> The answers to a look for a free address: the network, and its clients so far */
    private static function roomy(): array
    {
        return [self::interface(), []];
    }

    /**
     * What a new client starts with, as the panel's settings give it.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function defaults(array $overrides = []): array
    {
        return $overrides + ['id' => 'wg0', 'defaultMtu' => 1420, 'defaultPersistentKeepalive' => 0, 'defaultDns' => ['1.1.1.1'], 'defaultAllowedIps' => ['0.0.0.0/0', '::/0'], 'defaultJC' => 7, 'defaultJMin' => 10, 'defaultJMax' => 1000, 'defaultI1' => null, 'defaultI2' => null, 'defaultI3' => null, 'defaultI4' => null, 'defaultI5' => null, 'host' => 'vpn.test', 'port' => 51820];
    }

    /** @return array<string, mixed> */
    private static function interface(): array
    {
        return ['name' => 'wg0', 'device' => 'eth0', 'port' => 51820, 'publicKey' => 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBA=', 'ipv4Cidr' => '10.8.0.0/24', 'ipv6Cidr' => 'fdcc:ad94:bacf:61a4::cafe:0/112', 'mtu' => 1420, 'jC' => 7, 'enabled' => true, 'firewallEnabled' => false];
    }

    /**
     * A client as the panel's route of one gives it.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function whole(array $overrides = []): array
    {
        return $overrides + [
            'id' => 7, 'userId' => 1, 'interfaceId' => 'wg0', 'name' => 'amir_1', 'ipv4Address' => '10.8.0.2', 'ipv6Address' => 'fdcc:ad94:bacf:61a4::cafe:2',
            'preUp' => '', 'postUp' => '', 'preDown' => '', 'postDown' => '', 'publicKey' => 'DDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDDA=',
            'expiresAt' => self::LATER, 'allowedIps' => null, 'serverAllowedIps' => [], 'firewallIps' => null, 'persistentKeepalive' => 0, 'mtu' => 1420,
            'jC' => 7, 'jMin' => 10, 'jMax' => 1000, 'i1' => null, 'i2' => null, 'i3' => null, 'i4' => null, 'i5' => null, 'dns' => null, 'serverEndpoint' => null,
            'enabled' => true, 'createdAt' => '2026-12-01 00:00:00', 'updatedAt' => '2026-12-01 00:00:00',
        ];
    }

    /**
     * A client as the panel lists it: with its last handshake, and its count while WireGuard has it.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function client(array $overrides = []): array
    {
        $counts = ($overrides['enabled'] ?? true) === false ? ['transferRx' => null, 'transferTx' => null] : ['transferRx' => 100, 'transferTx' => 200];

        return $overrides + ['oneTimeLink' => null, 'latestHandshakeAt' => '2026-12-28T11:58:00.000Z', 'endpoint' => '203.0.113.9:40000'] + $counts + self::whole();
    }
}
