<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\XPanel;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\XPanel\XPanelApiException;
use App\Modules\Providers\Drivers\XPanel\XPanelProvider;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\PanelFailures;

/**
 * The X-Panel connector's client against a panel that keeps what it is sent (FakeXPanel): what each method sends, what
 * the panel is left with, and what the shop reads of it — a date for an end, a wait it cannot change, an edit that
 * empties what it is not sent, a delete without a word —; and every write against every way a call fails.
 */
final class XPanelProviderTest extends TestCase
{
    use CatchesPanelFailures;

    /** 15:30 in Tehran, 28 December. */
    private const NOW = '2026-12-28 12:00:00 UTC';

    /** A delete alone, its user stopped by the panel: an active one is edited first. */
    private const ROWS = ['delete' => ['status' => 'expired']];

    private const DAY = 86400;
    private const GB = 1 << 30;
    private const READ = 'GET /api/{token}/user/amir_1';
    private const MADE = 'GET /api/{token}/user/xp_amir_1';

    private FakeXPanel $panel;

    protected function setUp(): void
    {
        Carbon::setTestNow(self::NOW);
        $this->panel = new FakeXPanel();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    public function testANewClientIsMadeWithAPasswordOfTheShopsAndReadBack(): void
    {
        $deadline = new \DateTimeImmutable('2027-01-27 12:00:00 UTC');

        $client = $this->panel->provider()->createClient([], new ClientSpec('xp_amir_1', 30 * self::GB, Expiry::at($deadline), 2, 42, '42 | amir'));

        self::assertSame(['POST /api/adduser', self::MADE], $this->panel->calls());
        $form = $this->panel->form(0);
        $password = $form['password'];
        unset($form['password']);
        self::assertSame(['username' => 'xp_amir_1', 'multiuser' => '2', 'traffic' => '30720', 'type_traffic' => 'mb', 'expdate' => '2027-01-28', 'desc' => '42 | amir'], $form);
        self::assertMatchesRegularExpression('/^[2-9A-Z]{16}$/', $password);
        self::assertSame(['xp_amir_1', $password], [$client->credentials?->username, $client->credentials?->password]);
        self::assertSame([true, 30 * self::GB, 0, 2], [$client->enabled, $client->totalBytes, $client->usedBytes(), $client->ipLimit]);
        self::assertSame('2027-01-27 20:30:00', self::end($client), 'the midnight in Tehran after the end asked for');
        self::assertNull($client->subscriptionUrl);
        self::assertNull($client->online);

        $other = new FakeXPanel();
        $other->provider()->createClient([], new ClientSpec('xp_amir_1'));
        self::assertNotSame($password, $other->form(0)['password'], 'drawn anew each time');
    }

    public function testAClientWithoutLimitsIsSentZeroesAndNoEnd(): void
    {
        $client = $this->panel->provider()->createClient([], new ClientSpec('xp_amir_1', telegramId: 42));

        self::assertSame(['0', '0', '42'], [$this->panel->form(0)['multiuser'], $this->panel->form(0)['traffic'], $this->panel->form(0)['desc']]);
        self::assertArrayNotHasKey('expdate', $this->panel->form(0));
        self::assertArrayNotHasKey('connection_start', $this->panel->form(0));
        self::assertSame([0, 0, null, null], [$client->totalBytes, $client->ipLimit, $client->expiry->deadline(), $client->expiry->pendingSeconds()]);
    }

    public function testATrafficThatIsNoWholeMegabyteComesBackToTheByte(): void
    {
        foreach ([1, 1_048_575, 1_048_577, 7_654_321_987, 50 * self::GB + 3] as $i => $bytes) {
            self::assertSame($bytes, $this->panel->provider()->createClient([], new ClientSpec("xp_amir_{$i}", $bytes))->totalBytes);
        }
    }

    /** The panel counts the day of the first connection as a whole one: a day more is sent, and one less read. */
    public function testATermFromTheFirstConnectionWaitsAndIsNeverShorterThanSold(): void
    {
        foreach (['Asia/Tehran' => 0, 'UTC' => 12_600] as $zone => $slack) {
            Carbon::setTestNow(self::NOW);
            $panel = new FakeXPanel();
            $panel->zone = $zone;
            $client = $panel->provider()->createClient([], new ClientSpec('xp_amir_1', expiry: Expiry::afterFirstUse(30 * self::DAY)));

            self::assertSame('31', $panel->form(0)['connection_start']);
            self::assertArrayNotHasKey('expdate', $panel->form(0));
            self::assertSame([null, 30 * self::DAY], [$client->expiry->deadline(), $client->expiry->pendingSeconds()]);
            $panel->minute();
            self::assertSame('active', $panel->row('xp_amir_1')['status'], 'it waits, switched on');

            // Late in the panel's day.
            Carbon::setTestNow(Carbon::parse('2027-01-05 23:59:00', $zone));
            $connected = Carbon::now()->getTimestamp();
            $panel->connects('xp_amir_1');
            $ends = $panel->provider()->findClient('xp_amir_1')?->expiry->deadline()?->getTimestamp();
            self::assertNotNull($ends);
            self::assertGreaterThanOrEqual($connected + 30 * self::DAY - $slack, $ends, $zone);
            self::assertLessThan($connected + 31 * self::DAY, $ends, $zone);
            Carbon::setTestNow(Carbon::createFromTimestamp($connected + 30 * self::DAY));
            $panel->minute();
            self::assertSame('active', $panel->row('xp_amir_1')['status'], "{$zone}: the panel itself never ends it early");
        }

        $short = $this->panel->provider()->createClient([], new ClientSpec('xp_amir_1', expiry: Expiry::afterFirstUse(3600)));
        self::assertSame(self::DAY, $short->expiry->pendingSeconds(), 'an hour is a day here');
    }

    /** The panel finds who is connected in lines without «root»: held to no limit, its clock never started, none is made so. */
    public function testAUserThePanelCannotSeeConnectedIsNotMadeAndOneThereDoesNotWait(): void
    {
        foreach (['xp_groot_1', 'xp_root', 'xp_a-root'] as $name) {
            $failure = self::failure(fn() => $this->panel->provider()->createClient([], new ClientSpec($name)), $name);
            self::assertInstanceOf(XPanelApiException::class, $failure, $name);
            self::assertStringContainsString('root', $failure->hint, $name);
        }
        self::assertSame([], $this->panel->history);

        // The owner's own, waiting for a connection the panel will not see: the shop's next change starts its clock.
        $this->panel->has(['username' => 'groot_1', 'start_date' => '', 'date_one_connect' => '31']);
        $client = $this->panel->provider()->updateClient(new ClientSpec('groot_1', expiry: Expiry::afterFirstUse(30 * self::DAY)));
        self::assertSame('2027-01-27 20:30:00', self::end($client));
    }

    /** Whichever calendar the panel is on, it ends no one before the end sold, and the shop reads what it sent. */
    public function testAnEndIsNeverEarlyAndUnderADayLate(): void
    {
        foreach (['Asia/Tehran', 'UTC'] as $zone) {
            foreach (['2026-12-28 12:00:01', '2026-12-28 20:29:59', '2026-12-28 20:30:00', '2026-12-28 20:30:01', '2026-12-28 23:59:59', '2027-03-21 00:00:00'] as $ends) {
                Carbon::setTestNow(self::NOW);
                $panel = new FakeXPanel();
                $panel->zone = $zone;
                $deadline = new \DateTimeImmutable("{$ends} UTC");
                $read = $panel->provider()->createClient([], new ClientSpec('xp_amir_1', expiry: Expiry::at($deadline)))->expiry->deadline();

                self::assertNotNull($read);
                self::assertGreaterThanOrEqual($deadline, $read, "{$zone}: {$ends}");
                self::assertLessThan($deadline->getTimestamp() + self::DAY, $read->getTimestamp(), "{$zone}: {$ends}");
                Carbon::setTestNow(Carbon::instance($deadline)->subSecond());
                $panel->minute();
                self::assertSame('active', $panel->row('xp_amir_1')['status'], "{$zone}: {$ends}");
                Carbon::setTestNow(Carbon::instance($read)->addSeconds(12_600));
                $panel->minute();
                self::assertSame('expired', $panel->row('xp_amir_1')['status'], "{$zone}: {$ends}");
            }
        }
    }

    public function testAClientWantedOffIsMadeThenSwitchedOff(): void
    {
        $client = $this->panel->provider()->createClient([], new ClientSpec('xp_amir_1', enabled: false));

        self::assertSame(['POST /api/adduser', self::MADE, 'POST /api/deactive', 'POST /api/deactive', self::MADE], $this->panel->calls());
        self::assertFalse($client->enabled);
        self::assertSame('deactive', $this->panel->row('xp_amir_1')['status']);
    }

    /** The panel makes none with an end gone by: it is made with the next midnight, then ended by its renewal. */
    public function testAClientAlreadyEndedIsMadeAndEnded(): void
    {
        $past = Expiry::at(new \DateTimeImmutable('2026-12-20 10:00:00 UTC'));
        $client = $this->panel->provider()->createClient([], new ClientSpec('xp_amir_1', expiry: $past));

        self::assertSame(['POST /api/adduser', self::MADE, 'POST /api/renewal', self::MADE], $this->panel->calls());
        self::assertSame(['username' => 'xp_amir_1', 'day_date' => '0', 're_date' => 'no', 're_traffic' => 'no'], $this->panel->form(2));
        self::assertLessThanOrEqual(Carbon::now()->getTimestamp(), $client->expiry->deadline()?->getTimestamp());
        $this->panel->minute();
        self::assertSame('expired', $this->panel->row('xp_amir_1')['status']);

        $off = new FakeXPanel();
        self::assertFalse($off->provider()->createClient([], new ClientSpec('xp_amir_1', expiry: $past, enabled: false))->enabled);
        self::assertSame('deactive', $off->row('xp_amir_1')['status'], 'the renewal switches it on: switched off last');
    }

    public function testOneThatWouldNotBeSwitchedOffIsTakenBack(): void
    {
        $refused = FakeXPanel::json(['message' => 'No.'], 400);
        $this->panel->fail($refused, 2);
        $failure = self::failure(fn() => $this->panel->provider()->createClient([], new ClientSpec('xp_amir_1', enabled: false)));

        self::assertSame(['POST /api/adduser', self::MADE, 'POST /api/deactive', self::MADE, 'POST /api/edituser', 'POST /api/delete'], $this->panel->calls());
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertSame([], $this->panel->users);

        $left = new FakeXPanel();
        $left->fail($refused, 2)->fail($refused, 5);
        self::assertTrue(self::failure(static fn() => $left->provider()->createClient([], new ClientSpec('xp_amir_1', enabled: false)))->mayHaveBeenDone(), 'there still, switched on');
        self::assertCount(1, $left->users);
    }

    public function testANameTakenIsAConflictAndOnlyThat(): void
    {
        $this->panel->has(['username' => 'xp_amir_1']);
        $taken = self::failure(fn() => $this->panel->provider()->createClient([], new ClientSpec('xp_amir_1')));
        self::assertInstanceOf(XPanelApiException::class, $taken);
        self::assertSame([409, 'User Exist', false], [$taken->httpStatus, $taken->panelMessage, $taken->mayHaveBeenDone()]);
    }

    /** Two sales of a name at one moment: the panel checks before it writes, and keeps both. Neither is deleted by name. */
    public function testAnotherSalesUserIsNeverTakenForTheOneMade(): void
    {
        $this->panel->has(['username' => 'xp_amir_1', 'password' => 'ANOTHERS']);
        $this->panel->fail(FakeXPanel::json(['message' => 'User Created']));
        $other = self::failure(fn() => $this->panel->provider()->createClient([], new ClientSpec('xp_amir_1', self::GB, ipLimit: 2)));
        self::assertInstanceOf(XPanelApiException::class, $other);
        self::assertTrue($other->mayHaveBeenDone());
        self::assertSame(['POST /api/adduser', self::MADE], $this->panel->calls());

        $this->panel->has(['username' => 'xp_amir_1', 'password' => 'SECOND']);
        $two = self::failure(fn() => $this->panel->provider()->findClient('xp_amir_1'));
        self::assertInstanceOf(XPanelApiException::class, $two);
        self::assertStringContainsString('دو کاربر', $two->hint);
        self::assertSame([], $this->panel->provider()->listClients(), 'left out of the list, so asked for by name');
    }

    /** The panel runs names in a root shell: whatever the call, a name that is none of the shop's is never sent. */
    public function testNoCallCarriesANameThatIsNotOneOfTheShops(): void
    {
        $calls = [
            'create' => static fn(ProviderInterface $p, string $name) => $p->createClient([], new ClientSpec($name)),
            'update' => static fn(ProviderInterface $p, string $name) => $p->updateClient(new ClientSpec($name)),
            'rotate' => static fn(ProviderInterface $p, string $name) => $p->rotateClientCredentials($name),
            'switch on' => static fn(ProviderInterface $p, string $name) => $p->setClientEnabled($name, true),
            'switch off' => static fn(ProviderInterface $p, string $name) => $p->setClientEnabled($name, false),
            'delete' => static fn(ProviderInterface $p, string $name) => $p->deleteClient($name),
            'find' => static fn(ProviderInterface $p, string $name) => $p->findClient($name),
            'find, with presence' => static fn(ProviderInterface $p, string $name) => $p->findClient($name, true),
            'reset' => static fn(ProviderInterface $p, string $name) => $p->resetClientTraffic($name),
            'configs' => static fn(ProviderInterface $p, string $name) => $p->configsOf($name),
        ];
        $names = ['', 'amir; reboot', 'amir$(id)', "amir\nroot", "amir\n", 'amir`id`', 'amir/../x', 'Amir', '1amir', '-amir', '_amir', 'علی', 'a b', str_repeat('a', 33), 'root', 'www-data', 'mysql', 'sshd', 'ubuntu', 'systemd-network', 'videocall'];
        foreach ($calls as $call => $send) {
            foreach ($names as $name) {
                $failure = self::failure(fn() => $send($this->panel->provider(), $name), "{$call}: {$name}");
                self::assertInstanceOf(XPanelApiException::class, $failure, "{$call}: {$name}");
                self::assertFalse($failure->mayHaveBeenDone(), "{$call}: {$name}");
                self::assertFalse($failure->unavailable(), "{$call}: {$name}");
                self::assertTrue($failure->hidesAnothersClient(), "{$call}: {$name}: a sale takes the next name");
            }
        }
        $covered = array_filter((new \ReflectionClass(ProviderInterface::class))->getMethods(), static fn(\ReflectionMethod $m): bool => array_filter($m->getParameters(), static fn(\ReflectionParameter $p): bool => in_array($p->getName(), ['name', 'spec'], true)) !== []);
        self::assertCount(8, $covered, 'each method that takes a name is walked above: a new one belongs there');
        self::assertSame([], $this->panel->history);
    }

    public function testAnUpdateSendsTheWholeUserBack(): void
    {
        $this->panel->has(['email' => 'a@example.com', 'mobile' => '0912', 'desc' => 'kept', 'end_date' => '2027-01-01', 'status' => 'expired']);

        $client = $this->panel->provider()->updateClient(new ClientSpec('amir_1', 2 * self::GB, Expiry::at(new \DateTimeImmutable('2027-02-01 20:30:00 UTC')), 3));

        self::assertSame([self::READ, 'POST /api/edituser', self::READ], $this->panel->calls());
        self::assertEquals(['username' => 'amir_1', 'multiuser' => '3', 'traffic' => '2048', 'type_traffic' => 'mb', 'password' => 'OLDPASS234567', 'expdate' => '2027-02-02', 'activate' => 'active', 'email' => 'a@example.com', 'mobile' => '0912', 'desc' => 'kept'], $this->panel->form(1));
        self::assertSame([true, 2 * self::GB, 3, 'OLDPASS234567'], [$client->enabled, $client->totalBytes, $client->ipLimit, $client->credentials?->password]);
        self::assertSame('active', $this->panel->row()['status'], 'renewed: switched on again');

        $endless = $this->panel->provider()->updateClient(new ClientSpec('amir_1', comment: 'new', enabled: false));
        self::assertSame([false, null], [$endless->enabled, $endless->expiry->deadline()]);
        self::assertSame(['new', 'a@example.com'], [$this->panel->row()['desc'], $this->panel->row()['email']]);
    }

    public function testAWaitThatStaysIsLeftWaiting(): void
    {
        $this->panel->has(['start_date' => '', 'date_one_connect' => '31']);

        $client = $this->panel->provider()->updateClient(new ClientSpec('amir_1', 5 * self::GB, Expiry::afterFirstUse(30 * self::DAY)));

        self::assertSame([self::READ, 'POST /api/edituser', self::READ], $this->panel->calls());
        self::assertSame(30 * self::DAY, $client->expiry->pendingSeconds());
        $this->panel->connects();
        self::assertSame('2027-01-28', $this->panel->row()['end_date']);
    }

    /** No route changes a wait's length, and the panel writes its end over any other at the first connection. */
    public function testAWaitGivenAnotherTermHasItsClockStartedFirst(): void
    {
        $terms = [
            'another wait' => [Expiry::afterFirstUse(60 * self::DAY), '2027-02-27'],
            'a deadline' => [Expiry::at(new \DateTimeImmutable('2027-01-10 00:00:00 UTC')), '2027-01-11'],
            'none' => [Expiry::never(), null],
        ];
        foreach ($terms as $case => [$expiry, $date]) {
            foreach ([['active', true], ['active', false], ['deactive', true], ['deactive', false]] as [$status, $enabled]) {
                $as = "{$case}, {$status}, " . ($enabled ? 'to be on' : 'to be off');
                $panel = (new FakeXPanel())->has(['status' => $status, 'start_date' => '', 'date_one_connect' => '31']);
                // The renewal switches the user on, whatever it was: its customer's app signs in again as it is taken off.
                $panel->eager['amir_1'] = ['password' => 'OLDPASS234567', 'times' => 1];
                $client = $panel->provider()->updateClient(new ClientSpec('amir_1', expiry: $expiry, enabled: $enabled));

                self::assertSame($enabled, isset($panel->accounts['amir_1']), "{$as}: a login only where it is on");
                self::assertSame([self::READ, 'POST /api/renewal', 'POST /api/edituser', ...($enabled ? [] : ['POST /api/deactive']), self::READ], $panel->calls(), $as);
                self::assertSame('yes', $panel->form(1)['re_date'], $as);
                self::assertSame([null, $enabled], [$client->expiry->pendingSeconds(), $client->enabled], $as);
                $panel->connects();
                self::assertSame($date, $panel->row()['end_date'], "{$as}: the first connection leaves it");
            }
        }
    }

    public function testAnEndGoneByIsWrittenByTheRenewalAndOneOffStaysOff(): void
    {
        foreach ([[], ['start_date' => '', 'date_one_connect' => '31']] as $row) {
            foreach (['expired' => true, 'deactive' => false] as $status => $enabled) {
                $panel = (new FakeXPanel())->has($row);
                $client = $panel->provider()->updateClient(new ClientSpec('amir_1', expiry: Expiry::at(new \DateTimeImmutable('2026-12-28 11:00:00 UTC')), enabled: $enabled));

                self::assertLessThanOrEqual(Carbon::now()->getTimestamp(), $client->expiry->deadline()?->getTimestamp());
                $panel->connects();
                $panel->minute();
                self::assertSame($status, $panel->row()['status']);
            }
        }
    }

    /** A change of several steps that fails once the first is there may have been done, whatever the failure. */
    public function testAStepThatFailsAfterTheFirstIsAFailureAfterTheWrite(): void
    {
        $refused = FakeXPanel::json(['message' => 'No.'], 400);
        $deadline = Expiry::at(new \DateTimeImmutable('2027-01-10 00:00:00 UTC'));
        $waiting = ['start_date' => '', 'date_one_connect' => '31'];
        $cases = [
            'the edit after the clock' => [$waiting, 2, new ClientSpec('amir_1', expiry: $deadline)],
            'the end after the edit' => [[], 2, new ClientSpec('amir_1', expiry: Expiry::at(new \DateTimeImmutable('2026-12-01 UTC')))],
            'the switch after the end' => [[], 3, new ClientSpec('amir_1', expiry: Expiry::at(new \DateTimeImmutable('2026-12-01 UTC')), enabled: false)],
            'the read after the edit' => [[], 2, new ClientSpec('amir_1')],
        ];
        foreach ($cases as $case => [$row, $nth, $spec]) {
            $panel = (new FakeXPanel())->has($row)->fail($refused, $nth);
            self::assertTrue(self::failure(static fn() => $panel->provider()->updateClient($spec), $case)->mayHaveBeenDone(), $case);
        }
    }

    public function testAnUpdateThePanelDidNotKeepIsAFailureAfterTheWrite(): void
    {
        $this->panel->has()->fail(FakeXPanel::json(['message' => 'User Updated']), 1);
        $failure = self::failure(fn() => $this->panel->provider()->updateClient(new ClientSpec('amir_1', 9 * self::GB)));

        self::assertInstanceOf(XPanelApiException::class, $failure);
        self::assertTrue($failure->mayHaveBeenDone());
        self::assertStringContainsString('جز آنچه فرستاده شد', $failure->hint);
    }

    public function testARotationIsANewPasswordAndTheSessionsEnded(): void
    {
        $this->panel->has(['end_date' => '2027-01-28', 'desc' => 'kept', 'traffic' => '1024.5'], '100');

        $client = $this->panel->provider()->rotateClientCredentials('amir_1');

        self::assertSame([self::READ, 'POST /api/edituser', 'GET /api/{token}/kill/user/amir_1', self::READ], $this->panel->calls());
        $password = $this->panel->form(1)['password'];
        self::assertMatchesRegularExpression('/^[2-9A-Z]{16}$/', $password);
        self::assertSame($password, $client->credentials?->password);
        $row = $this->panel->row();
        self::assertSame(['2027-01-28', 'kept', '1024.5', '2', 'active', '100'], [$row['end_date'], $row['desc'], $row['traffic'], $row['multiuser'], $row['status'], $row['total']], 'all else as it was');

        $waiting = (new FakeXPanel())->has(['start_date' => '', 'date_one_connect' => '31', 'status' => 'deactive']);
        self::assertSame(30 * self::DAY, $waiting->provider()->rotateClientCredentials('amir_1')->expiry->pendingSeconds(), 'it still waits');
        self::assertSame('deactive', $waiting->row()['status']);
        self::assertNotContains('GET /api/{token}/kill/user/amir_1', $waiting->calls(), 'one switched off has no session');
    }

    public function testARotationLeftHalfDoneSaysSoAndOneOfAnEndedUserIsRefused(): void
    {
        $this->panel->has()->fail(FakeXPanel::json(['message' => 'No.'], 400), 2);
        $failure = self::failure(fn() => $this->panel->provider()->rotateClientCredentials('amir_1'));
        self::assertSame([true, true], [$failure->mayHaveBeenDone(), $failure->maybeInPart()], 'the sessions may be open still');

        $ended = (new FakeXPanel())->has(['end_date' => '2026-12-28', 'status' => 'expired']);
        $failure = self::failure(static fn() => $ended->provider()->rotateClientCredentials('amir_1'));
        self::assertInstanceOf(XPanelApiException::class, $failure);
        self::assertStringContainsString('تمدید', $failure->hint);
        self::assertSame([self::READ], $ended->calls(), 'sent without its end, it would never end again');
    }

    public function testASwitchIsSentOnlyWhereItChangesSomething(): void
    {
        $this->panel->has();
        $provider = $this->panel->provider();
        $provider->setClientEnabled('amir_1', true);
        $provider->setClientEnabled('amir_1', false);
        $provider->setClientEnabled('amir_1', false);
        $provider->setClientEnabled('amir_1', true);

        self::assertSame([self::READ, self::READ, 'POST /api/deactive', 'POST /api/deactive', self::READ, self::READ, 'POST /api/active'], $this->panel->calls());

    }

    /** A status the panel wrote as it stopped the user: on while its numbers say why, off when they do not, and started when asked. */
    public function testAUserThePanelStoppedIsOffUnlessItsNumbersSayWhyAndIsStartedWhenAsked(): void
    {
        foreach ([
            'its end come' => [['status' => 'expired', 'end_date' => '2026-12-28'], '0', true],
            'its traffic used' => [['status' => 'traffic', 'end_date' => '2027-01-28'], '1025', true],
            'stopped for traffic since set to zero' => [['status' => 'traffic', 'end_date' => '2027-01-28'], '0', false],
            'ended, and its end moved on the panel' => [['status' => 'expired', 'end_date' => '2027-01-28'], '5', false],
            'without a limit or an end' => [['status' => 'traffic', 'traffic' => '0'], '5000', false],
        ] as $case => [$row, $total, $on]) {
            $panel = (new FakeXPanel())->has($row, $total);
            self::assertSame($on, $panel->provider()->findClient('amir_1')?->enabled, $case);
            self::assertArrayNotHasKey('amir_1', $panel->accounts, $case);

            $panel->provider()->setClientEnabled('amir_1', true);
            self::assertArrayHasKey('amir_1', $panel->accounts, "{$case}: asked for, it is started");
            $panel->minute();
            self::assertSame($on ? $row['status'] : 'active', $panel->row()['status'], "{$case}: the panel stops again what its numbers end");
        }
    }

    /** The panel asks Linux once to delete the account, and does not look: a customer back in between keeps it. */
    public function testASwitchOffIsSentTwiceSoACustomerBackInBetweenLosesTheAccount(): void
    {
        $switches = [
            'a switch' => static fn(XPanelProvider $p) => $p->setClientEnabled('amir_1', false),
            'an update' => static fn(XPanelProvider $p) => $p->updateClient(new ClientSpec('amir_1', enabled: false)),
        ];
        foreach ($switches as $case => $call) {
            $panel = (new FakeXPanel())->has();
            $panel->eager['amir_1'] = ['password' => 'OLDPASS234567', 'times' => 1];
            $call($panel->provider());
            self::assertSame('deactive', $panel->row()['status'], $case);
            self::assertArrayNotHasKey('amir_1', $panel->accounts, "{$case}: no login left");

            // The second is an extra: off already, its failure is no failure of the switch.
            $panel = (new FakeXPanel())->has()->fail(PanelFailures::curl(PanelFailures::TIMEOUT), 2);
            $call($panel->provider());
            self::assertSame('deactive', $panel->row()['status'], $case);
        }
    }

    public function testADeleteThatSaysNothingIsConfirmedByARead(): void
    {
        $this->panel->has();
        $this->panel->provider()->deleteClient('amir_1');
        self::assertSame([self::READ, 'POST /api/edituser', 'POST /api/delete'], $this->panel->calls());

        $off = (new FakeXPanel())->has(['status' => 'deactive']);
        $off->provider()->deleteClient('amir_1');
        self::assertSame([self::READ, 'POST /api/edituser', 'POST /api/delete', self::READ], $off->calls());

        $there = (new FakeXPanel())->has(['status' => 'expired'])->fail(new Response(200, [], ''), 1);
        $failure = self::failure(static fn() => $there->provider()->deleteClient('amir_1'));
        self::assertInstanceOf(XPanelApiException::class, $failure);
        self::assertStringContainsString('هنوز آنجاست', $failure->hint);

        $unread = (new FakeXPanel())->has(['status' => 'expired'])->fail(PanelFailures::curl(PanelFailures::TIMEOUT), 2);
        self::assertTrue(self::failure(static fn() => $unread->provider()->deleteClient('amir_1'))->mayHaveBeenDone());
    }

    /**
     * The panel drops the row whatever came of Linux's delete, and no cron knows the account then: it must open to no one,
     * and its customer, signing in again at once, must not keep it.
     */
    public function testADeletedUsersLoginOpensNothingWhateverItsState(): void
    {
        $ends = [null, '2027-01-28', '2026-12-28', '2026-12-29', 'soon'];
        foreach (['active', 'deactive'] as $status) {
            foreach ($ends as $end) {
                $case = "{$status}, " . ($end ?? 'endless');
                $panel = (new FakeXPanel())->has(['status' => $status, 'end_date' => $end]);
                // One switched off may have an account all the same: its customer was back as it was taken off.
                $panel->accounts['amir_1'] = 'OLDPASS234567';
                $panel->eager['amir_1'] = ['password' => 'OLDPASS234567', 'times' => 1];
                $panel->provider()->deleteClient('amir_1');

                self::assertSame([], $panel->users, $case);
                self::assertNotContains('OLDPASS234567', $panel->accounts, "{$case}: a login no one tracks");
            }
        }
        foreach (['expired', 'traffic'] as $status) {
            $panel = (new FakeXPanel())->has(['status' => $status]);
            $panel->provider()->deleteClient('amir_1');
            self::assertSame([self::READ, 'POST /api/delete', self::READ], $panel->calls(), "{$status}: the panel saw the account go");
        }

        // An edit the panel would not take is no reason to keep the user.
        $panel = (new FakeXPanel())->has(['multiuser' => 'two'])->fail(FakeXPanel::json(['message' => 'The multiuser field must be a number.'], 422), 1);
        $panel->provider()->deleteClient('amir_1');
        self::assertSame([], $panel->users);
        // One whose answer is lost is: the delete waits for a panel that answers.
        $panel = (new FakeXPanel())->has()->fail(PanelFailures::curl(PanelFailures::TIMEOUT), 1);
        self::assertTrue(self::failure(static fn() => $panel->provider()->deleteClient('amir_1'))->mayHaveBeenDone());
        self::assertCount(1, $panel->users);
    }

    public function testAResetStartsAgainAUserThePanelStoppedForItsTraffic(): void
    {
        $this->panel->has(['status' => 'traffic'], '2000');
        $this->panel->provider()->resetClientTraffic('amir_1');
        self::assertSame(['POST /api/retraffic', self::READ, 'POST /api/active'], $this->panel->calls());
        self::assertSame(['0', 'active'], [$this->panel->row()['total'], $this->panel->row()['status']]);

        foreach (['active', 'deactive', 'expired'] as $status) {
            $panel = (new FakeXPanel())->has(['status' => $status], '5');
            $panel->provider()->resetClientTraffic('amir_1');
            self::assertSame(['POST /api/retraffic', self::READ], $panel->calls());
            self::assertSame($status, $panel->row()['status']);
        }

        $failed = (new FakeXPanel())->has(['status' => 'traffic'], '2000')->fail(FakeXPanel::json(['message' => 'No.'], 400), 2);
        self::assertTrue(self::failure(static fn() => $failed->provider()->resetClientTraffic('amir_1'))->mayHaveBeenDone());
    }

    public function testAUserThatIsNotThereIsNotFoundByEveryCallAboutIt(): void
    {
        $provider = $this->panel->provider();
        self::assertNull($provider->findClient('amir_1'));
        foreach ([
            static fn() => $provider->updateClient(new ClientSpec('amir_1')),
            static fn() => $provider->rotateClientCredentials('amir_1'),
            static fn() => $provider->setClientEnabled('amir_1', false),
            static fn() => $provider->deleteClient('amir_1'),
            static fn() => $provider->resetClientTraffic('amir_1'),
            static fn() => $provider->configsOf('amir_1'),
        ] as $call) {
            $failure = self::failure($call);
            self::assertInstanceOf(NotFoundException::class, $failure);
            self::assertFalse($failure->mayHaveBeenDone());
        }
    }

    /** MySQL compares names whatever their case; Linux does not. */
    public function testAUserOfTheOwnersInCapitalsIsNotTheShops(): void
    {
        $this->panel->has(['username' => 'Amir_1']);
        $failure = self::failure(fn() => $this->panel->provider()->findClient('amir_1'));

        self::assertInstanceOf(XPanelApiException::class, $failure);
        self::assertSame([true, false], [$failure->hidesAnothersClient(), $failure->unavailable()]);
    }

    public function testPresenceIsYesOrUnknown(): void
    {
        $this->panel->has();
        $this->panel->online = [['username' => 'amir_1', 'connection' => 'one connection', 'ip' => '203.0.113.9', 'pid' => '77']];
        $online = fn(bool $asked = true): ?bool => ($this->panel->provider()->findClient('amir_1', $asked) ?? self::fail('no client'))->online;
        self::assertNull($online(false), 'not asked');
        self::assertTrue($online());

        $this->panel->online = [];
        self::assertNull($online(), 'it may be on Dropbear, which the list leaves out');
        $this->panel->fail(FakeXPanel::json(['message' => 'Server Error'], 500), 1);
        self::assertNull($online(), 'the user itself was read');
    }

    public function testEveryUserIsListedWithItsNumbers(): void
    {
        $this->panel->has(['end_date' => '2027-01-28'], '512')->has(['username' => 'Reza.2', 'status' => 'traffic', 'multiuser' => '0', 'traffic' => '100', 'end_date' => 'NULL', 'password' => ''], '101');
        [$reza, $amir] = $this->panel->provider()->listClients();

        self::assertSame(['GET /api/{token}/listuser'], $this->panel->calls());
        self::assertSame(['amir_1', self::GB, self::GB / 2, 2, '2027-01-27 20:30:00'], [$amir->name, $amir->totalBytes, $amir->usedBytes(), $amir->ipLimit, self::end($amir)]);
        self::assertSame(['Reza.2', true, 100 * 1024 ** 2, 0, null, null], [$reza->name, $reza->enabled, $reza->totalBytes, $reza->ipLimit, $reza->expiry->deadline(), $reza->credentials?->password]);
        self::assertSame([], (new FakeXPanel())->provider()->listClients());
    }

    /** The panel's form keeps any text for an end: that user is left out and said in the log, and the others are read. */
    public function testOneUserWithAnEndThatIsNoDateLeavesTheOthersListed(): void
    {
        $logs = new TestHandler();
        $panel = (new FakeXPanel(new Logger('test', [$logs])))->has(['username' => 'odd_1', 'end_date' => '1405/11/08'])->has();

        self::assertSame(['amir_1'], array_map(static fn(ClientInfo $client): string => $client->name, $panel->provider()->listClients()));
        self::assertCount(1, $logs->getRecords());
        self::assertSame('odd_1', $logs->getRecords()[0]->context['name']);

        // A renewal writes a date over it.
        $panel->provider()->updateClient(new ClientSpec('odd_1', expiry: Expiry::at(new \DateTimeImmutable('2027-01-27 12:00:00 UTC'))));
        self::assertCount(2, $panel->provider()->listClients());
    }

    /** Asked for by either name the panel answers both rows, which is refused: neither is listed, however odd one is. */
    public function testTwoUsersByOneNameAreBothLeftOutOfTheList(): void
    {
        foreach ([
            'both read' => [[], []],
            'the one listed first with no date for an end' => [[], ['end_date' => 'soon']],
            'the one listed last with no date for an end' => [['end_date' => 'soon'], []],
            'one in capitals' => [['username' => 'Amir_1'], []],
        ] as $case => [$one, $other]) {
            $provider = (new FakeXPanel())->has($one)->has($other)->has(['username' => 'sara_2'])->provider();

            self::assertSame(['sara_2'], array_map(static fn(ClientInfo $client): string => $client->name, $provider->listClients()), $case);
            self::assertInstanceOf(XPanelApiException::class, self::failure(static fn() => $provider->findClient('amir_1')), $case);
        }
    }

    /** One row's fault: refused by name and left out of the list, the others read; never zero, nor an error of PHP's. */
    public function testANumberThatCannotBeReadIsThatUsersFaultAndNeverZero(): void
    {
        $waiting = ['start_date' => ''];
        foreach ([
            'days whose seconds are no integer' => $waiting + ['date_one_connect' => 200_000_000_000_000],
            'days in exponents' => $waiting + ['date_one_connect' => '1e17'],
            'days of twenty digits' => $waiting + ['date_one_connect' => '99999999999999999999'],
            'days below none' => $waiting + ['date_one_connect' => '-5'],
            'days in words' => $waiting + ['date_one_connect' => 'thirty'],
            'days with a NUL' => $waiting + ['date_one_connect' => "31\0"],
            'an end with a NUL' => ['end_date' => "2027-01-28\0"],
            'a quota past any' => ['traffic' => '200000000000000'],
            'a quota of twenty digits' => ['traffic' => '99999999999999999999'],
            'a quota past a float' => ['traffic' => '1e400'],
            'a quota in words' => ['traffic' => 'ten'],
            'a quota that is a list' => ['traffic' => [1]],
            'more connections than the shop keeps' => ['multiuser' => '4294967296'],
            'connections in words' => ['multiuser' => 'two'],
            // The panel's multiuser() takes only an empty one and «0» for no limit: over any other, one connection is cut.
            'connections below none' => ['multiuser' => '-1'],
            'less than one connection' => ['multiuser' => '0.5'],
            'none written another way' => ['multiuser' => '0.0'],
        ] as $case => $row) {
            self::assertUnreadable($case, (new FakeXPanel())->has($row));
        }
        foreach (['usage past any' => '2e14', 'usage in words' => 'much'] as $case => $total) {
            self::assertUnreadable($case, (new FakeXPanel())->has([], $total));
        }
    }

    /** What the panel takes for none is none, and a part of a day is not promised. */
    public function testANumberThePanelTakesForNoneIsNone(): void
    {
        foreach (['', 'NULL', '0', null] as $none) {
            $client = (new FakeXPanel())->has(['start_date' => '', 'date_one_connect' => $none, 'traffic' => $none, 'multiuser' => $none])->provider()->findClient('amir_1') ?? self::fail('no client');
            self::assertSame([null, null, 0, 0], [$client->expiry->deadline(), $client->expiry->pendingSeconds(), $client->totalBytes, $client->ipLimit]);
        }
        $below = (new FakeXPanel())->has(['traffic' => '-1'], '-1')->provider()->findClient('amir_1');
        self::assertSame([0, 0], [$below?->totalBytes, $below?->usedBytes()], 'the panel holds a user to a quota above zero alone');
        $part = (new FakeXPanel())->has(['start_date' => '', 'date_one_connect' => '31.5'])->provider()->findClient('amir_1');
        self::assertSame(30 * self::DAY, $part?->expiry->pendingSeconds());
    }

    /** The clock of a user whose days cannot be read is started all the same, and the end it has then is the shop's. */
    public function testAnUpdatePutsRightAWaitThatCannotBeRead(): void
    {
        foreach (['1e17', '-5', 'thirty'] as $days) {
            $panel = (new FakeXPanel())->has(['start_date' => '', 'date_one_connect' => $days]);
            $client = $panel->provider()->updateClient(new ClientSpec('amir_1', expiry: Expiry::afterFirstUse(30 * self::DAY)));
            self::assertSame('2027-01-27 20:30:00', self::end($client), $days);
        }
    }

    /** The usage is no part of an update: one that cannot be read leaves the update done. */
    public function testAUserThatCannotBeReadAfterAWriteIsAFailureAfterTheWrite(): void
    {
        $this->panel->has([], '1e17');
        self::assertTrue(self::failure(fn() => $this->panel->provider()->updateClient(new ClientSpec('amir_1', 9 * self::GB)))->mayHaveBeenDone());
        self::assertSame('9216', $this->panel->row()['traffic']);
    }

    /** The panel does not page: a list too large for the host leaves its users to be asked for one by one. */
    public function testAListTooLargeForTheHostsMemoryIsLeftToBeReadClientByClient(): void
    {
        $this->panel->fail(new Response(200, ['Content-Length' => (string) (PanelHttp::ANSWER_MOST + 1)], '[]'));
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(fn() => $this->panel->provider()->listClients()));
    }

    public function testAReadThatFailsIsNeverNothingThere(): void
    {
        $link = ClientLink::find('ssh://amir_1:OLDPASS234567@xp.example:22/#amir_1') ?? self::fail('no link');
        $reads = [
            'a user' => static fn(XPanelProvider $p) => $p->findClient('amir_1'),
            'every user' => static fn(XPanelProvider $p) => $p->listClients(),
            'a config\'s' => static fn(XPanelProvider $p) => $p->findClientByLink($link),
            'the configs' => static fn(XPanelProvider $p) => $p->configsOf('amir_1'),
            'the connection test' => static fn(XPanelProvider $p) => $p->testConnection(),
        ];
        foreach ($reads as $read => $call) {
            foreach (PanelFailures::all() as $case => [$failure]) {
                $panel = (new FakeXPanel())->has()->fail($failure);
                self::assertNotInstanceOf(NotFoundException::class, self::failure(static fn() => $call($panel->provider()), "{$read}: {$case}"), "{$read}: {$case}");
            }
        }
    }

    /**
     * The first connection seen between the shop's read of a waiting user and its edit, which sends no end: the panel had
     * just written one, the edit empties it, and the panel writes none again.
     */
    public function testAUserThatConnectsDuringAChangeKeepsAnEnd(): void
    {
        $changes = [
            'an update that leaves the wait' => static fn(XPanelProvider $p): ClientInfo => $p->updateClient(new ClientSpec('amir_1', 9 * self::GB, Expiry::afterFirstUse(30 * self::DAY), 2)),
            'a new password' => static fn(XPanelProvider $p): ClientInfo => $p->rotateClientCredentials('amir_1'),
        ];
        foreach ($changes as $case => $change) {
            $waiting = static fn(): FakeXPanel => (new FakeXPanel())->has(['start_date' => '', 'date_one_connect' => '31']);
            $panel = $waiting();
            $client = $change($panel->meanwhile(1, static fn() => $panel->connects())->provider());

            self::assertSame('2027-01-28', $panel->row()['end_date'], $case);
            self::assertSame('2027-01-27 20:30:00', self::end($client), $case);
            self::assertSame($panel->row()['password'], $client->credentials?->password, $case);

            $panel = $waiting();
            $panel->meanwhile(1, static fn() => $panel->connects())->fail(FakeXPanel::json(['message' => 'No.'], 400), $case === 'a new password' ? 4 : 3);
            self::assertTrue(self::failure(static fn() => $change($panel->provider()), $case)->mayHaveBeenDone(), "{$case}: endless still, and said so");

            // Connected after the edit, the panel's own end stands.
            $panel = $waiting();
            $panel->meanwhile(2, static fn() => $panel->connects());
            self::assertSame('2027-01-27 20:30:00', self::end($change($panel->provider())), $case);
        }
    }

    /**
     * The panel keeps the days a clock was started with for ever: with no end beside them they are the ordinary state of
     * a service renewed without one, which no change may take for an end lost.
     */
    public function testAUserWithoutAnEndStaysWithoutOneThoughItOnceWaited(): void
    {
        $changes = [
            'a new password' => static fn(XPanelProvider $p) => $p->rotateClientCredentials('xp_amir_1'),
            'another quota and note' => static fn(XPanelProvider $p) => $p->updateClient(new ClientSpec('xp_amir_1', 9 * self::GB, comment: 'new')),
            'a switch off' => static fn(XPanelProvider $p) => $p->setClientEnabled('xp_amir_1', false),
            'a switch on' => static fn(XPanelProvider $p) => $p->setClientEnabled('xp_amir_1', true),
            'a reset' => static fn(XPanelProvider $p) => $p->resetClientTraffic('xp_amir_1'),
        ];
        foreach (['renewed once it had connected' => true, 'renewed as it still waited' => false] as $case => $connected) {
            Carbon::setTestNow(self::NOW);
            $panel = new FakeXPanel();
            $provider = $panel->provider();
            $provider->createClient([], new ClientSpec('xp_amir_1', expiry: Expiry::afterFirstUse(30 * self::DAY)));
            if ($connected) {
                $panel->connects('xp_amir_1');
            }
            $provider->updateClient(new ClientSpec('xp_amir_1', expiry: Expiry::never()));

            Carbon::setTestNow(Carbon::now()->addMonths(6));
            foreach ($changes as $change => $call) {
                $call($provider);
                self::assertNull($panel->row('xp_amir_1')['end_date'], "{$case}: {$change}");
                self::assertNull(($provider->findClient('xp_amir_1') ?? self::fail('no client'))->expiry->deadline(), "{$case}: {$change}");
            }
        }
    }

    /** The panel would set the password of an account the server has, and delete it with its home in the end. */
    public function testNoAccountIsMadeButUnderTheShopsPrefix(): void
    {
        foreach (['deploy', 'ali', 'amir_1', 'git', 'xpanel_1', 'xp-1', 'XP_ali'] as $name) {
            $failure = self::failure(fn() => $this->panel->provider()->createClient([], new ClientSpec($name)), $name);
            self::assertInstanceOf(XPanelApiException::class, $failure, $name);
            self::assertStringContainsString('xp_', $failure->hint, $name);
            self::assertSame([false, false], [$failure->mayHaveBeenDone(), $failure->unavailable()], $name);
        }
        self::assertSame([], $this->panel->history);
        self::assertSame('the owner\'s', $this->panel->accounts['deploy']);

        // One the panel has already is read and managed all the same.
        $this->panel->has(['username' => 'ali', 'end_date' => '2027-01-01']);
        $provider = $this->panel->provider();
        self::assertSame('ali', $provider->findClient('ali')?->name);
        self::assertSame('2027-01-27 20:30:00', self::end($provider->updateClient(new ClientSpec('ali', expiry: Expiry::at(new \DateTimeImmutable('2027-01-27 12:00:00 UTC'))))));
        $provider->deleteClient('ali');
        self::assertSame([], $this->panel->users);
    }

    /** The panel's kill ends the processes of the user's account; Dropbear's are root's. The card says so. */
    public function testASessionThroughDropbearOutlivesEveryCut(): void
    {
        $this->panel->has();
        $this->panel->sessions['amir_1'] = $this->panel->dropbear['amir_1'] = true;
        $provider = $this->panel->provider();
        $provider->rotateClientCredentials('amir_1');
        self::assertSame([[], ['amir_1' => true]], [$this->panel->sessions, $this->panel->dropbear]);
        $provider->deleteClient('amir_1');
        self::assertSame(['amir_1' => true], $this->panel->dropbear);
    }

    public function testAnAnswerThatIsNotUnderstoodIsNoClientGone(): void
    {
        $odd = [
            'an object' => ['status' => 'ok'],
            'rows of something else' => [['id' => 1]],
            'words' => ['a', 'b'],
        ];
        foreach ($odd as $case => $body) {
            $this->panel->fail(FakeXPanel::json($body))->fail(FakeXPanel::json($body), 1);
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(fn() => $this->panel->provider()->listClients()), $case);
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(fn() => $this->panel->provider()->findClient('amir_1')), $case);
        }
        $this->panel->fail(FakeXPanel::json([]));
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(fn() => $this->panel->provider()->findClient('amir_1')), 'an empty list is no word on a user');

        foreach (['2027-13-45', 'soon'] as $end) {
            $panel = (new FakeXPanel())->has(['end_date' => $end]);
            $failure = self::failure(static fn() => $panel->provider()->findClient('amir_1'));
            self::assertInstanceOf(XPanelApiException::class, $failure, 'an end nobody can read is not endless');
            self::assertFalse($failure->unavailable(), 'its own fault, not the server\'s');
            self::assertStringContainsString('تاریخ پایان', $failure->hint);
        }
    }

    public function testItsConfigsAreTheLinksOfThePanelsOwnPage(): void
    {
        $this->panel->has();
        self::assertSame([
            'ssh://amir_1:OLDPASS234567@ssh.example.com:22/#amir_1',
            'ssh://amir_1:OLDPASS234567@ssh.example.com:444/#amir_1',
            'ssh://amir_1:OLDPASS234567@ssh.example.com:2083/#amir_1',
        ], $this->panel->provider('ssh.example.com')->configsOf('amir_1'));

        $this->panel->ports = ['port_direct' => '2222', 'port_tls' => null, 'port_dropbear' => null, 'message' => 'success'];
        self::assertSame(['ssh://amir_1:OLDPASS234567@[2001:db8::1]:2222/#amir_1', 'ssh://amir_1:OLDPASS234567@[2001:db8::1]:444/#amir_1'], $this->panel->provider('2001:db8::1')->configsOf('amir_1'), 'the page writes 444 where the settings keep no TLS port');

        foreach (['deactive', 'expired', 'traffic'] as $status) {
            self::assertSame([], (new FakeXPanel())->has(['status' => $status])->provider()->configsOf('amir_1'), "{$status}: no account to sign in to");
        }

        $this->panel->ports = null;
        $old = self::failure(fn() => $this->panel->provider()->configsOf('amir_1'));
        self::assertTrue($old->unavailable(), 'a panel from before the ports');
    }

    public function testAnSshLinkIsItsUsersByItsNameProvedByItsPassword(): void
    {
        $this->panel->has(['password' => 'OLD:PASS'])->has(['username' => 'sara_2', 'password' => 'OLDPASS234567'])->has(['username' => 'Zed_3', 'password' => 'OLDPASS234567']);
        $provider = $this->panel->provider();
        $find = static fn(string $text): ?string => $provider->findClientByLink(ClientLink::find($text) ?? self::fail('no link'))?->name;

        foreach (['amir_1', 'sara_2'] as $name) {
            foreach ($provider->configsOf($name) as $config) {
                self::assertSame($name, $find("سرویس من: {$config}"), 'as the shop hands it over');
            }
        }
        self::assertNull($find('ssh://sara_2:another-password@xp.example:22/#sara_2'), 'never by the username alone');
        self::assertNull($find('ssh://amir_1:OLDPASS234567@xp.example:22/#amir_1'), 'another user\'s password');
        self::assertNull($find('ssh://sara_2:oldpass234567@xp.example:22/#sara_2'), 'a password is its case too');
        self::assertNull($find('ssh://nobody_9:OLDPASS234567@xp.example:22/#x'));

        $this->panel->history = [];
        self::assertNull($find('ssh://OLDPASS234567@xp.example:22'), 'a password without a name');
        self::assertNull($find('ssh://Zed_3:OLDPASS234567@xp.example:22/#Zed_3'), 'the shop could neither renew nor stop it');
        self::assertNull($find('ssh://root:OLDPASS234567@xp.example:22/#root'));
        self::assertNull($find('https://xp.example/sub/abcdefghijkl'));
        self::assertSame([], $this->panel->history, 'nothing is asked of any of these');

        $this->panel->fail(PanelFailures::curl(PanelFailures::TIMEOUT));
        self::failure(static fn() => $find('ssh://sara_2:OLDPASS234567@xp.example:22/#sara_2'), 'a panel that does not answer is no "nobody\'s"');
    }

    public function testTheConnectionTestAsksForAUserAndForARouteOldPanelsLack(): void
    {
        $this->panel->provider()->testConnection();
        self::assertSame(['GET /api/{token}/user/connection-test-0', 'GET /api/{token}/online'], $this->panel->calls());

        $old = (new FakeXPanel())->fail(FakeXPanel::json(['message' => 'The route api/x/online could not be found.'], 404), 1);
        $failure = self::failure(static fn() => $old->provider()->testConnection());
        self::assertInstanceOf(XPanelApiException::class, $failure);
        self::assertTrue($failure->unavailable());
        self::assertStringContainsString('3.9.7', $failure->hint);

        (new FakeXPanel())->fail(FakeXPanel::json(['message' => 'Server Error'], 500), 1)->provider()->testConnection();

        $refused = (new FakeXPanel())->fail(FakeXPanel::refusal());
        self::assertInstanceOf(AuthenticationException::class, self::failure(static fn() => $refused->provider()->testConnection()));
        foreach ([FakeXPanel::json(['status' => 'ok']), FakeXPanel::json(['message' => 'hello']), FakeXPanel::json([]), new Response(200, [], ''), new Response(200, [], '<html>Welcome</html>')] as $answer) {
            $other = (new FakeXPanel())->fail($answer);
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $other->provider()->testConnection()));
        }
    }

    public function testWhatThePanelDoesNotHave(): void
    {
        $provider = $this->panel->provider();
        self::assertSame([], $provider->listInbounds());
        self::assertFalse($provider->servesSubscriptions());
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->status()));
        self::assertSame([], $this->panel->history);
    }

    public function testEveryWriteThatFailsSaysWhetherItMayHaveBeenDoneAndIsSentOnce(): void
    {
        foreach (self::writes() as $write => [$reads, $call]) {
            foreach (PanelFailures::all() as $case => [$failure, $mayHave]) {
                $panel = (new FakeXPanel())->has(self::ROWS[$write] ?? [])->fail($failure, $reads);
                $thrown = self::failure(static fn() => $call($panel->provider()), "{$write}: {$case}");
                self::assertSame($mayHave, $thrown->mayHaveBeenDone(), "{$write}: {$case}");
                self::assertCount($reads + 1, $panel->calls(), "{$write}: {$case}: sent once");

                if ($reads > 0) {
                    $panel = (new FakeXPanel())->has()->fail($failure);
                    self::assertFalse(self::failure(static fn() => $call($panel->provider()))->mayHaveBeenDone(), "{$write}: the read before it: {$case}");
                    self::assertCount(1, $panel->calls());
                }
            }
            $panel = (new FakeXPanel())->has(self::ROWS[$write] ?? [])->fail(FakeXPanel::json(['message' => 'Done!']), $reads);
            self::assertTrue(self::failure(static fn() => $call($panel->provider()))->mayHaveBeenDone(), "{$write}: a success in other words");
            $panel = (new FakeXPanel())->has(self::ROWS[$write] ?? [])->fail(FakeXPanel::refusal(), $reads);
            $thrown = self::failure(static fn() => $call($panel->provider()));
            self::assertInstanceOf(AuthenticationException::class, $thrown, "{$write}: the token refused, with a 200");
            self::assertFalse($thrown->mayHaveBeenDone(), $write);
        }
    }

    public function testACreateWhoseAnswerIsLostIsFoundByItsName(): void
    {
        $this->panel->lose(PanelFailures::curl(PanelFailures::TIMEOUT));
        $provider = $this->panel->provider();

        self::assertTrue(self::failure(static fn() => $provider->createClient([], new ClientSpec('xp_amir_1', self::GB)))->mayHaveBeenDone());
        self::assertSame($this->panel->row('xp_amir_1')['password'], $provider->findClient('xp_amir_1')?->credentials?->password, 'and its password with it');
    }

    /** @return array<string, array{int, \Closure(XPanelProvider): mixed}> Each write, and the reads before it */
    private static function writes(): array
    {
        return [
            'create' => [0, static fn(XPanelProvider $p) => $p->createClient([], new ClientSpec('xp_sara_2'))],
            'update' => [1, static fn(XPanelProvider $p) => $p->updateClient(new ClientSpec('amir_1'))],
            'rotate' => [1, static fn(XPanelProvider $p) => $p->rotateClientCredentials('amir_1')],
            'switch' => [1, static fn(XPanelProvider $p) => $p->setClientEnabled('amir_1', false)],
            'delete' => [1, static fn(XPanelProvider $p) => $p->deleteClient('amir_1')],
            'reset' => [0, static fn(XPanelProvider $p) => $p->resetClientTraffic('amir_1')],
        ];
    }

    /** `$panel`'s user amir_1 is refused by name as its own fault, no write sent, and left out of the list alone. */
    private static function assertUnreadable(string $case, FakeXPanel $panel): void
    {
        $provider = $panel->has(['username' => 'sara_2'])->provider();
        $failure = self::failure(static fn() => $provider->findClient('amir_1'), $case);
        self::assertInstanceOf(XPanelApiException::class, $failure, $case);
        self::assertSame([false, false], [$failure->unavailable(), $failure->mayHaveBeenDone()], "{$case}: its own fault, not the server's");
        self::assertStringContainsString('درست', $failure->hint, $case);
        self::assertSame(['sara_2'], array_map(static fn(ClientInfo $client): string => $client->name, $provider->listClients()), $case);

        $panel->history = [];
        self::assertFalse(self::failure(static fn() => $provider->rotateClientCredentials('amir_1'), $case)->mayHaveBeenDone(), $case);
        self::assertSame([self::READ], $panel->calls(), "{$case}: no password is changed that could not be read back");
    }

    private static function end(ClientInfo $client): ?string
    {
        return $client->expiry->deadline()?->format('Y-m-d H:i:s');
    }
}
