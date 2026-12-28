<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Marzneshin;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Marzneshin\MarzneshinApiException;
use App\Modules\Providers\Drivers\Marzneshin\MarzneshinClient;
use App\Modules\Providers\Drivers\Marzneshin\MarzneshinDriver;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;
use Tests\TestCase;

/**
 * The generic ProviderInterface on Marzneshin: users as clients, its services as inbounds, a term from the first
 * connection kept as the panel's own, and the answer to every write held to what was sent. Every case signs in first
 * (Marzneshin's API has no keys); the calls below are the ones after it. The clock stands at NOW.
 */
final class MarzneshinProviderTest extends TestCase
{
    use CatchesPanelFailures;

    private const NOW = '2026-12-28 12:00:00 UTC';

    private const MONTH = 30 * 86400;

    private const KEY = '0f1e2d3c4b5a69788796a5b4c3d2e1f0';

    private const OTHER_KEY = 'ffeeddccbbaa99887766554433221100';

    /** A user switched off, as the panel answers it. */
    private const OFF = ['enabled' => false, 'activated' => false, 'is_active' => false];

    /** One that waits for its first connection, for a month. */
    private const WAITING = ['expire_strategy' => 'start_on_first_use', 'usage_duration' => self::MONTH];

    private FakePanel $panel;

    /** What the provider logged. */
    private TestHandler $log;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::NOW);
    }

    public function testANewClientIsAUserInItsServicesWaitingForItsFirstConnection(): void
    {
        $provider = $this->provider([self::json(200, self::user(self::WAITING + ['service_ids' => [3, 1]]))]);

        $client = $provider->createClient(['1', '3', '1'], new ClientSpec('amir_1', 30 * 1024 ** 3, Expiry::afterFirstUse(self::MONTH), 2, 42, '42 | amir'));

        self::assertSame(['POST /api/users'], $this->sent());
        self::assertSame([
            'service_ids' => [1, 3],
            'username' => 'amir_1',
            'data_limit' => 30 * 1024 ** 3,
            'data_limit_reset_strategy' => 'no_reset',
            'expire_strategy' => 'start_on_first_use',
            'expire_date' => null,
            'usage_duration' => self::MONTH,
            'note' => '42 | amir',
        ], $this->body(0), 'no limit of devices: the panel has none');
        self::assertSame(['amir_1', true, 30 * 1024 ** 3, self::MONTH, null], [$client->name, $client->enabled, $client->totalBytes, $client->expiry->pendingSeconds(), $client->expiry->deadline()]);
        self::assertSame('https://mn.example:8000/sub/amir_1/' . self::KEY, $client->subscriptionUrl);
        self::assertNull($client->ipLimit, 'the panel says none');
    }

    public function testADeadlineIsAMomentInUtcWithoutAZoneAndNoTermIsNever(): void
    {
        $tehran = new \DateTimeImmutable('2027-01-01 03:30:00', new \DateTimeZone('Asia/Tehran'));
        $provider = $this->provider([self::json(200, self::user(['expire_strategy' => 'fixed_date', 'expire_date' => '2027-01-01T00:00:00'])), self::json(200, self::user(['data_limit' => null]))]);

        $fixed = $provider->createClient(['1'], new ClientSpec('amir_1', 30 * 1024 ** 3, Expiry::at($tehran)));
        $endless = $provider->createClient(['1'], new ClientSpec('amir_1'));

        self::assertSame(['fixed_date', '2027-01-01T00:00:00', null], [$this->body(0)['expire_strategy'], $this->body(0)['expire_date'], $this->body(0)['usage_duration']]);
        self::assertSame($tehran->getTimestamp(), $fixed->expiry->deadline()?->getTimestamp());
        self::assertSame(['never', null, 0], [$this->body(1)['expire_strategy'], $this->body(1)['expire_date'], $this->body(1)['data_limit']]);
        self::assertArrayNotHasKey('note', $this->body(1), 'nothing to say');
        self::assertSame([0, null, null], [$endless->totalBytes, $endless->expiry->deadline(), $endless->expiry->pendingSeconds()], 'null: no quota');
    }

    public function testANoteIsCutToWhatMarzneshinKeeps(): void
    {
        $this->provider([self::json(200, self::user(['data_limit' => null]))])->createClient(['1'], new ClientSpec('amir_1', comment: str_repeat('ب', 600)));

        self::assertSame(str_repeat('ب', 500), $this->body(0)['note']);
    }

    public function testAClientWantedSwitchedOffIsSwitchedOffAsItIsMade(): void
    {
        $spec = new ClientSpec('amir_1', 30 * 1024 ** 3, Expiry::afterFirstUse(self::MONTH), enabled: false);
        foreach (['switched off' => self::json(200, self::user(self::OFF + self::WAITING)), 'off already' => self::json(409, ['detail' => 'User is not enabled'])] as $case => $answer) {
            $client = $this->provider([self::json(200, self::user(self::WAITING)), $answer])->createClient(['1'], $spec);

            self::assertSame(['POST /api/users', 'POST /api/users/amir_1/disable'], $this->sent(), $case);
            self::assertFalse($client->enabled, $case);
            self::assertSame(self::MONTH, $client->expiry->pendingSeconds(), "{$case}: its term still waits");
        }
    }

    public function testAUserThePanelWillNotSwitchOffIsTakenBackOrElseFailsAsMade(): void
    {
        $spec = new ClientSpec('amir_1', 30 * 1024 ** 3, enabled: false);
        $refused = self::json(403, ['detail' => "You're not allowed"]);

        $provider = $this->provider([self::json(200, self::user()), $refused, self::json(200, new \stdClass())]);
        self::assertFalse(self::failure(static fn() => $provider->createClient(['1'], $spec))->mayHaveBeenDone(), 'taken back');
        self::assertSame(['POST /api/users', 'POST /api/users/amir_1/disable', 'DELETE /api/users/amir_1'], $this->sent());

        $provider = $this->provider([self::json(200, self::user()), $refused, $refused]);
        self::assertTrue(self::failure(static fn() => $provider->createClient(['1'], $spec))->mayHaveBeenDone(), 'there, switched on');
    }

    /** The panel makes a user without a service it does not have, or its admin may not give, and says nothing. */
    public function testAUserMadeWithoutAllItsServicesIsTakenBackOrElseFailsAsMade(): void
    {
        $spec = new ClientSpec('amir_1', 30 * 1024 ** 3);
        foreach (['one dropped' => [1], 'both dropped' => [], 'another in its place' => [1, 4]] as $case => $kept) {
            $provider = $this->provider([self::json(200, self::user(['service_ids' => $kept])), self::json(200, new \stdClass())]);

            $refused = self::failure(static fn() => $provider->createClient(['1', '9'], $spec), $case);

            self::assertInstanceOf(MarzneshinApiException::class, $refused, $case);
            self::assertFalse($refused->mayHaveBeenDone(), "{$case}: nothing of it is left");
            self::assertNotSame(409, $refused->httpStatus, "{$case}: no name taken");
            self::assertStringContainsString('حذف شد', $refused->hint, $case);
            self::assertStringContainsString('سرویس', $refused->hint, $case);
            self::assertSame(['POST /api/users', 'DELETE /api/users/amir_1'], $this->sent(), $case);
        }

        $provider = $this->provider([self::json(200, self::user()), PanelFailures::curl(PanelFailures::TIMEOUT)]);
        $left = self::failure(static fn() => $provider->createClient(['1', '9'], $spec));
        self::assertTrue($left->mayHaveBeenDone(), 'not taken back, so there');
    }

    /** No release read does so, but a quota or an end other than was sold is never handed over as if it were. */
    public function testAUserMadeWithAnotherQuotaOrTermIsTakenBack(): void
    {
        $spec = new ClientSpec('amir_1', 30 * 1024 ** 3, Expiry::afterFirstUse(self::MONTH));
        foreach (['a quota' => ['data_limit' => 1] + self::WAITING, 'a length' => ['usage_duration' => 60] + self::WAITING, 'no term' => []] as $case => $kept) {
            $provider = $this->provider([self::json(200, self::user($kept)), self::json(200, new \stdClass())]);

            $refused = self::failure(static fn() => $provider->createClient(['1'], $spec), $case);

            self::assertInstanceOf(MarzneshinApiException::class, $refused, $case);
            self::assertFalse($refused->mayHaveBeenDone(), $case);
            self::assertCount(2, $this->sent(), $case);
        }
    }

    /** DELETE /api/users/expired is the panel's clean-up: a user by that name could never be deleted. */
    public function testANameThatIsARouteOfThePanelsIsTakenBeforeAnythingIsSent(): void
    {
        $refused = self::failure(fn() => $this->provider([])->createClient(['1'], new ClientSpec('expired')));

        self::assertInstanceOf(MarzneshinApiException::class, $refused);
        self::assertSame([409, false], [$refused->httpStatus, $refused->mayHaveBeenDone()], 'the shop tries its next name');
        self::assertSame([], $this->panel->calls());
    }

    public function testANameTakenIsAConflict(): void
    {
        $provider = $this->provider([self::json(409, ['detail' => 'User already exists'])]);

        $refused = self::failure(static fn() => $provider->createClient(['1'], new ClientSpec('amir_1')));

        self::assertInstanceOf(MarzneshinApiException::class, $refused);
        self::assertSame([409, false, false], [$refused->httpStatus, $refused->mayHaveBeenDone(), $refused->alreadySo()]);
    }

    public function testCreateClientWithoutAServiceIsACallerMistake(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->provider([])->createClient([], new ClientSpec('amir_1'));
    }

    /** Every PUT names the user and carries the whole term: a release to come breaks on one without it, 0.6.0 to 0.6.2 refuse it. */
    public function testAnUpdateIsOnePutWithTheNameTheWholeTermAndNoServices(): void
    {
        $terms = [
            'never' => [Expiry::never(), []],
            'fixed_date' => [Expiry::at(new \DateTimeImmutable('2027-01-01 00:00:00 UTC')), ['expire_strategy' => 'fixed_date', 'expire_date' => '2027-01-01T00:00:00']],
            'start_on_first_use' => [Expiry::afterFirstUse(self::MONTH), self::WAITING],
        ];
        foreach ($terms as $strategy => [$expiry, $kept]) {
            $client = $this->provider([self::json(200, self::user()), self::json(200, self::user($kept + ['used_traffic' => 5]))])->updateClient(new ClientSpec('amir_1', 30 * 1024 ** 3, $expiry, 2, 42, '42 | amir'));

            self::assertSame(['GET /api/users/amir_1', 'PUT /api/users/amir_1'], $this->sent(), $strategy);
            self::assertSame(['username', 'data_limit', 'data_limit_reset_strategy', 'expire_strategy', 'expire_date', 'usage_duration', 'note'], array_keys($this->body(1)), "{$strategy}: its services left out, which keeps them");
            self::assertSame(['amir_1', 'no_reset', $strategy], [$this->body(1)['username'], $this->body(1)['data_limit_reset_strategy'], $this->body(1)['expire_strategy']]);
            self::assertSame(5, $client->usedBytes(), "{$strategy}: its counters come back");
        }
    }

    /** The PUT leaves the switch as it was: a user that is to run is switched on before it, one that is not, off after. */
    public function testAnUpdateSwitchesTheUserOnlyWhenItIsNotAsAsked(): void
    {
        $on = self::json(200, self::user());
        $off = self::json(200, self::user(self::OFF));
        foreach ([
            'on, kept on' => [true, [$on, $on], ['GET /api/users/amir_1', 'PUT /api/users/amir_1']],
            'off, switched on' => [true, [$off, $on, $on], ['GET /api/users/amir_1', 'POST /api/users/amir_1/enable', 'PUT /api/users/amir_1']],
            'off again by the time of the PUT' => [true, [$on, $off, $on], ['GET /api/users/amir_1', 'PUT /api/users/amir_1', 'POST /api/users/amir_1/enable']],
            'off, kept off' => [false, [$off], ['PUT /api/users/amir_1']],
            'on, switched off' => [false, [$on, $off], ['PUT /api/users/amir_1', 'POST /api/users/amir_1/disable']],
        ] as $case => [$enabled, $answers, $calls]) {
            $client = $this->provider($answers)->updateClient(new ClientSpec('amir_1', 30 * 1024 ** 3, enabled: $enabled));

            self::assertSame($calls, $this->sent(), $case);
            self::assertSame($enabled, $client->enabled, $case);
        }

        $refused = PanelFailures::curl('cURL error 7: Failed to connect to panel.example port 443: Connection refused');
        $provider = $this->provider([$off, $refused, $refused, $refused]);
        self::assertFalse(self::failure(static fn() => $provider->updateClient(new ClientSpec('amir_1', 30 * 1024 ** 3)))->mayHaveBeenDone(), 'the terms were not sent');
        self::assertSame([], array_filter($this->sent(), static fn(string $call): bool => str_starts_with($call, 'PUT ')));
    }

    /** One an earlier term left is hidden until the user waits again, and would start the new term by itself. */
    public function testAnActivationDeadlineIsMovedAwayFromATermThatWaits(): void
    {
        $spec = new ClientSpec('amir_1', 30 * 1024 ** 3, Expiry::afterFirstUse(self::MONTH), comment: 'x');
        $left = self::json(200, self::user(self::WAITING + ['activation_deadline' => '2026-05-01T00:00:00']));
        $moved = self::json(200, self::user(self::WAITING + ['activation_deadline' => '9999-12-31T00:00:00']));

        $user = self::json(200, self::user());
        $client = $this->provider([$user, $left, $moved])->updateClient($spec);
        self::assertSame(['GET /api/users/amir_1', 'PUT /api/users/amir_1', 'PUT /api/users/amir_1'], $this->sent());
        self::assertArrayNotHasKey('activation_deadline', $this->body(1));
        self::assertSame(['9999-12-31T00:00:00', 'start_on_first_use', self::MONTH], [$this->body(2)['activation_deadline'], $this->body(2)['expire_strategy'], $this->body(2)['usage_duration']]);
        self::assertSame(self::MONTH, $client->expiry->pendingSeconds());

        $this->provider([$user, $moved])->updateClient($spec);
        self::assertCount(2, $this->sent(), 'moved already: nothing more');

        $provider = $this->provider([$user, $left, self::json(400, ['detail' => 'No.'])]);
        self::assertTrue(self::failure(static fn() => $provider->updateClient($spec))->mayHaveBeenDone(), 'the first PUT was taken');
    }

    public function testAnUpdateThePanelKeptOtherwiseFailsAfterTheWrite(): void
    {
        foreach (['a quota' => ['data_limit' => 1], 'a term' => self::WAITING, 'a term in other words' => ['expire_strategy' => 'monthly']] as $case => $kept) {
            $provider = $this->provider([self::json(200, self::user()), self::json(200, self::user($kept))]);

            $failure = self::failure(static fn() => $provider->updateClient(new ClientSpec('amir_1', 30 * 1024 ** 3)), $case);

            self::assertInstanceOf(MarzneshinApiException::class, $failure, $case);
            self::assertTrue($failure->mayHaveBeenDone(), $case);
            self::assertCount(2, $this->sent(), "{$case}: nothing taken back");
        }
    }

    public function testAUserThePanelDoesNotHaveIsNotFoundToEveryChange(): void
    {
        foreach (self::writes() as $write => $call) {
            if ($write === 'create') {
                continue;
            }
            $provider = $this->provider([self::json(404, ['detail' => 'User not found'])]);

            self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $call($provider)), $write);
        }
    }

    public function testFindClientReadsTheCountersTheTermAndWhetherItWasSeenLately(): void
    {
        $provider = $this->provider([
            self::json(200, self::user(['used_traffic' => 7, 'online_at' => '2026-12-28T11:59:30.123456', 'expire_strategy' => 'fixed_date', 'expire_date' => '2027-01-27T12:00:00.5', 'usage_duration' => null])),
            self::json(200, self::user(['online_at' => '2026-12-28T11:50:00'] + self::OFF + self::WAITING)),
            self::json(200, self::user()),
        ]);

        $client = $provider->findClient('amir_1', presence: true);
        self::assertNotNull($client);
        self::assertSame([7, 0, 7, true, true], [$client->downloadBytes, $client->uploadBytes, $client->usedBytes(), $client->online, $client->enabled]);
        self::assertSame('2027-01-27 12:00:00', $client->expiry->deadline()?->format('Y-m-d H:i:s'), 'a moment without a zone is UTC');
        self::assertSame('2026-12-28 11:59:30', $client->lastOnlineAt?->format('Y-m-d H:i:s'));

        $waits = $provider->findClient('amir_1', presence: true);
        self::assertSame([false, false, self::MONTH], [$waits?->enabled, $waits?->online, $waits?->expiry->pendingSeconds()], 'switched off, its term kept');

        self::assertNull($provider->findClient('amir_1')?->online, 'not asked');
    }

    /** One used up or ended is still switched on: which of the two it is, the shop reads off its numbers. */
    public function testAUserThatRanOutIsNotSwitchedOff(): void
    {
        $client = $this->provider([self::json(200, self::user(['is_active' => false, 'activated' => false, 'data_limit_reached' => true, 'used_traffic' => 31 * 1024 ** 3]))])->findClient('amir_1');

        self::assertTrue($client?->enabled);
    }

    public function testAUserASudoAdminIsNotShownIsNoClientAndOneHiddenFromAnotherAdminIsNeverGone(): void
    {
        self::assertNull($this->provider([self::json(404, ['detail' => 'User not found'])])->findClient('amir_1'));

        $provider = $this->provider([self::json(403, ['detail' => "You're not allowed"])]);
        $hidden = self::failure(static fn() => $provider->findClient('amir_1'));
        self::assertInstanceOf(MarzneshinApiException::class, $hidden);
        self::assertTrue($hidden->hidesAnothersClient());
    }

    /** The one hidden user that is known to be gone: made by this client, and deleted again by it. */
    public function testAHiddenUserThisClientMadeAndTookBackIsGone(): void
    {
        $hidden = self::json(403, ['detail' => "You're not allowed"]);
        $made = self::json(200, self::user(['data_limit' => null]));
        $spec = new ClientSpec('amir_1');

        $provider = $this->provider([$made, self::json(200, new \stdClass()), $hidden, $hidden]);
        self::failure(static fn() => $provider->createClient(['1', '9'], $spec));
        self::assertNull($provider->findClient('amir_1'));
        self::failure(static fn() => $provider->findClient('amir_2'), 'another name is hidden still');

        $provider = $this->provider([$made, self::json(200, new \stdClass()), PanelFailures::curl(PanelFailures::TIMEOUT), $hidden]);
        self::failure(static fn() => $provider->createClient(['1', '9'], $spec));
        self::failure(static fn() => $provider->createClient(['1'], $spec));
        self::failure(static fn() => $provider->findClient('amir_1'), 'made anew, maybe: what it deleted before says nothing of this one');

        $provider = $this->provider([$made, self::json(400, ['detail' => 'No.']), $hidden]);
        self::failure(static fn() => $provider->createClient(['1', '9'], $spec));
        self::failure(static fn() => $provider->findClient('amir_1'), 'the panel did not delete it: there still, for all that is known');
    }

    public function testAnAnswerThatIsNotTheUserOrWhoseTermIsNotUnderstoodIsAFailure(): void
    {
        foreach ([
            'another user' => self::user(['username' => 'reza_1']),
            'no user' => ['status' => 'ok'],
            'a strategy it does not know' => self::user(['expire_strategy' => 'monthly']),
            'no strategy' => array_diff_key(self::user(), ['expire_strategy' => true]),
            'an end without its moment' => self::user(['expire_strategy' => 'fixed_date']),
            'a wait without its length' => self::user(['expire_strategy' => 'start_on_first_use']),
        ] as $case => $answer) {
            $provider = $this->provider([self::json(200, $answer), self::json(200, $answer)]);

            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $provider->findClient('amir_1')), "{$case}: read as endless, it would never end");
            self::assertTrue(self::failure(static fn() => $provider->rotateClientCredentials('amir_1'))->mayHaveBeenDone(), "{$case}: after a write");
        }
    }

    /** The panel lowers a name as it makes the user, and looks one up as written. */
    public function testANameIsAskedAboutInLowerCase(): void
    {
        $provider = $this->provider([self::json(200, self::user()), self::json(200, new \stdClass())]);

        self::assertSame('amir_1', $provider->findClient('Amir_1')?->name);
        $provider->deleteClient('a b/c');

        self::assertSame(['GET /api/users/amir_1', 'DELETE /api/users/a%20b%2Fc'], $this->sent(), 'one segment of the path');
    }

    public function testASwitchIsOneCallAndOneThatIsSoAlreadyIsDone(): void
    {
        foreach ([[true, 'enable', 'User is already enabled'], [false, 'disable', 'User is not enabled']] as [$on, $route, $already]) {
            $user = self::json(200, self::user($on ? [] : self::OFF));
            foreach (['switched' => [$user], 'so already' => $on ? [self::json(409, ['detail' => $already]), $user] : [self::json(409, ['detail' => $already])]] as $case => $answers) {
                $this->provider($answers)->setClientEnabled('amir_1', $on);

                self::assertSame(["POST /api/users/amir_1/{$route}", ...(count($answers) > 1 ? ['GET /api/users/amir_1'] : [])], $this->sent(), "{$route}: {$case}: one on already is read, whether it is on its nodes");
            }
        }

        $provider = $this->provider([self::json(409, ['detail' => 'Something else'])]);
        self::assertInstanceOf(MarzneshinApiException::class, self::failure(static fn() => $provider->setClientEnabled('amir_1', true)), 'a conflict in other words is a refusal');
    }

    /**
     * The panel's review cuts by its database's clock, the rest of it goes by UTC: where the two differ, a user it cut is
     * active all the same, and no change of its term sends it back to its nodes. Switched off and on, it is — before the
     * change is sent —, and each time the log names the user and the clock.
     */
    public function testAUserThatIsActiveButOffItsNodesIsSwitchedOffAndOn(): void
    {
        $cut = self::json(200, self::user(['activated' => false]));
        $back = self::json(200, self::user());
        $off = self::json(200, self::user(self::OFF));
        $heal = ['POST /api/users/amir_1/disable', 'POST /api/users/amir_1/enable'];
        $spec = new ClientSpec('amir_1', 30 * 1024 ** 3);
        foreach ([
            'before a renewal' => [static fn(ProviderInterface $p) => $p->updateClient($spec), [$cut, $off, $back, $back], ['GET /api/users/amir_1', ...$heal, 'PUT /api/users/amir_1']],
            'cut as it is renewed' => [static fn(ProviderInterface $p) => $p->updateClient($spec), [$back, $cut, $off, $back], ['GET /api/users/amir_1', 'PUT /api/users/amir_1', ...$heal]],
            'a new user' => [static fn(ProviderInterface $p) => $p->createClient(['1'], $spec), [$cut, $off, $back], ['POST /api/users', ...$heal]],
            'a reset' => [static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'), [$cut, $off, $back], ['POST /api/users/amir_1/reset', ...$heal]],
            'one on already' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true), [self::json(409, ['detail' => 'User is already enabled']), $cut, $off, $back], ['POST /api/users/amir_1/enable', 'GET /api/users/amir_1', ...$heal]],
        ] as $case => [$call, $answers, $calls]) {
            $call($this->provider($answers));

            self::assertSame($calls, $this->sent(), $case);
            self::assertTrue($this->log->hasWarningThatContains('is not on UTC'), $case);
            self::assertSame('amir_1', $this->log->getRecords()[0]->context['name'] ?? null, $case);
        }

        // Ended, used up or switched off, it belongs off its nodes.
        $client = $this->provider([$off])->updateClient(new ClientSpec('amir_1', 30 * 1024 ** 3, enabled: false));
        self::assertFalse($client->enabled);
        $this->provider([self::json(200, self::user(['is_active' => false, 'activated' => false]))])->resetClientTraffic('amir_1');
        self::assertCount(1, $this->sent());
        self::assertFalse($this->log->hasWarningRecords());
    }

    /** A user wanted off is never switched on, not even one the panel counts as active and has off its nodes. */
    public function testAnUpdateOfAUserWantedOffNeverSwitchesItOn(): void
    {
        $cut = self::json(200, self::user(['activated' => false]));
        $off = self::json(200, self::user(self::OFF));
        foreach ([
            'off already' => [$off],
            'on' => [self::json(200, self::user()), $off],
            'off its nodes though active' => [$cut, $off],
            'the same, and switched off by another just then' => [$cut, self::json(409, ['detail' => 'User is not enabled'])],
            'the same, its switch answered as it was' => [$cut, $cut],
        ] as $case => $answers) {
            $this->provider($answers)->updateClient(new ClientSpec('amir_1', 30 * 1024 ** 3, enabled: false));

            self::assertSame(array_slice(['PUT /api/users/amir_1', 'POST /api/users/amir_1/disable'], 0, count($answers)), $this->sent(), $case);
        }
    }

    /** Off until it is on again: the switch on is asked for whatever became of the switch off, and again whatever failed. */
    public function testTheSwitchBackOnIsAskedForWhateverFailsAroundIt(): void
    {
        $cut = self::json(200, self::user(['activated' => false]));
        $back = self::json(200, self::user());
        $off = self::json(200, self::user(self::OFF));
        $timeout = PanelFailures::curl(PanelFailures::TIMEOUT);
        $refused = PanelFailures::curl('cURL error 7: Failed to connect to panel.example port 443: Connection refused');
        $spec = new ClientSpec('amir_1', 30 * 1024 ** 3);
        foreach ([
            'the switch off\'s answer lost' => [$timeout, $back],
            'the switch on refused twice, the panel starting' => [$off, $refused, $refused, $back],
            'its answer lost, and on by then' => [$off, $timeout, self::json(409, ['detail' => 'User is already enabled']), $back],
        ] as $case => $answers) {
            $client = $this->provider([$cut, ...$answers, $back])->updateClient($spec);

            self::assertTrue($client->enabled, $case);
            self::assertSame('PUT /api/users/amir_1', $this->sent()[count($answers) + 1] ?? null, "{$case}: the terms last, once");
            self::assertFalse($this->log->hasErrorRecords(), $case);
        }
    }

    /** What fails before the PUT sent no terms, whatever it left of the switch: the caller may send them anew. */
    public function testAUserThatCannotBePutBackFailsBeforeTheTermsAreSent(): void
    {
        $cut = self::json(200, self::user(['activated' => false]));
        $off = self::json(200, self::user(self::OFF));
        $timeout = PanelFailures::curl(PanelFailures::TIMEOUT);
        $already = self::json(409, ['detail' => 'User is already enabled']);
        $spec = new ClientSpec('amir_1', 30 * 1024 ** 3);
        foreach ([
            'left off' => [[$off, $timeout, $timeout, $timeout], true, null],
            'never switched off' => [[self::json(400, ['detail' => 'No.']), $already, $cut], false, null],
            'on, and off its nodes still' => [[$off, $cut], false, 'UTC'],
        ] as $case => [$answers, $logged, $hint]) {
            $provider = $this->provider([$cut, ...$answers]);

            $failure = self::failure(static fn() => $provider->updateClient($spec), $case);

            self::assertFalse($failure->mayHaveBeenDone(), $case);
            self::assertCount(count($answers) + 1, $this->sent(), $case);
            self::assertSame($logged, $this->log->hasErrorThatContains('did not switch it back on'), $case);
            if ($hint !== null) {
                self::assertInstanceOf(MarzneshinApiException::class, $failure, $case);
                self::assertStringContainsString($hint, $failure->hint, $case);
                self::assertStringContainsString('ساعت دیتابیس', $failure->hint, $case);
            }
        }

        $provider = $this->provider([self::json(200, self::user()), $cut, $off, $timeout, $timeout, $timeout]);
        self::assertTrue(self::failure(static fn() => $provider->updateClient($spec))->mayHaveBeenDone(), 'cut as it was renewed: the terms are there');
    }

    /**
     * A PUT the panel took and then failed to answer (a user its own answer does not take): plain text and a 500, after
     * the row was saved. It may have been done, so the shop asks before it does anything again.
     */
    public function testACrashAfterASaveMayHaveBeenDoneAndNamesItsKnownCauses(): void
    {
        $provider = $this->provider([self::json(200, self::user()), self::crash(), self::admin()]);

        $crash = self::failure(static fn() => $provider->updateClient(new ClientSpec('amir_1')));

        self::assertInstanceOf(MarzneshinApiException::class, $crash);
        self::assertSame([true, false], [$crash->mayHaveBeenDone(), $crash->unavailable()]);
        self::assertStringContainsString('0.6.5', $crash->hint, 'a fractional usage coefficient of a node, before it');
        self::assertStringContainsString('Marzban', $crash->hint, 'a name brought from there');
    }

    public function testRotatingAnswersTheNewLink(): void
    {
        $client = $this->provider([self::json(200, self::user(['key' => self::OTHER_KEY, 'subscription_url' => '/sub/amir_1/' . self::OTHER_KEY]))])->rotateClientCredentials('amir_1');

        self::assertSame(['POST /api/users/amir_1/revoke_sub'], $this->sent());
        self::assertSame('https://mn.example:8000/sub/amir_1/' . self::OTHER_KEY, $client->subscriptionUrl);
    }

    public function testAResetIsThePanelsOwn(): void
    {
        $this->provider([self::json(200, self::user())])->resetClientTraffic('amir_1');

        self::assertSame(['POST /api/users/amir_1/reset'], $this->sent());
    }

    /** A link is its user's name and key together, whatever comes before them: with the key alone it opens nothing. */
    public function testTheLinkIsWholeWhateverComesBeforeIt(): void
    {
        $own = 'amir_1/' . self::KEY;
        foreach ([
            'a path' => ["/sub/{$own}", [], "https://mn.example:8000/sub/{$own}"],
            'the panel\'s own prefix' => ["https://links.example/sub/{$own}", [], "https://links.example/sub/{$own}"],
            'a prefix without its scheme' => ["links.example/sub/{$own}", [], "https://mn.example:8000/sub/{$own}"],
            'the server\'s address for links' => ["https://links.example/sub/{$own}", ['subscription_url' => 'https://sub.example.com/sub/'], "https://sub.example.com/sub/{$own}"],
        ] as $case => [$link, $meta, $expected]) {
            $client = $this->provider([self::json(200, self::user(['subscription_url' => $link]))], $meta)->findClient('amir_1');

            self::assertSame($expected, $client?->subscriptionUrl, $case);
        }
    }

    public function testThePanelAlwaysServesSubscriptionsAndReportsNoHost(): void
    {
        $provider = $this->provider([]);

        self::assertTrue($provider->servesSubscriptions());
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure($provider->status(...)));
        self::assertSame([], $this->panel->calls());
    }

    public function testListClientsPagesThroughEveryUserByTheirUniqueName(): void
    {
        $first = array_map(static fn(int $i): array => self::user(['username' => "user_{$i}"]), range(1, 100));
        $provider = $this->provider([self::admin(), self::page($first, 101), self::page([self::user(['username' => 'zed_9'])], 101)]);

        $clients = $provider->listClients();

        self::assertCount(101, $clients);
        self::assertSame('zed_9', $clients[100]->name);
        self::assertSame(['GET /api/admins/current', 'GET /api/users', 'GET /api/users'], $this->sent());
        self::assertSame(['page=1&size=100&order_by=username', 'page=2&size=100&order_by=username'], [$this->query(1), $this->query(2)], 'a hundred at most: the panel refuses more');
    }

    public function testAnotherAdminsPanelIsNotListedAtOnceAndIsAskedOnce(): void
    {
        $provider = $this->provider([self::admin(['is_sudo' => false])]);

        foreach ([1, 2] as $time) {
            self::assertInstanceOf(UnsupportedOperationException::class, self::failure($provider->listClients(...)), (string) $time);
        }
        self::assertSame(['GET /api/admins/current'], $this->sent());
    }

    /** One user the panel's own answer does not take fails its whole page: the rest are read one by one, and the server stays in use. */
    public function testAListThePanelFailsAtIsReadClientByClient(): void
    {
        $provider = $this->provider([self::admin(), self::crash(), self::admin()]);
        $failure = self::failure($provider->listClients(...));
        self::assertInstanceOf(UnsupportedOperationException::class, $failure);
        self::assertFalse($failure->unavailable());
        self::assertTrue($this->log->hasWarningThatContains('may have stopped ending services'), 'never quietly');

        $provider = $this->provider([self::admin(), new Response(502, ['Content-Type' => 'text/html'], '<h1>Bad Gateway</h1>')]);
        self::assertTrue(self::failure($provider->listClients(...))->unavailable(), 'a proxy without its panel is out of reach');

        $provider = $this->provider([self::admin(), self::crash(), self::crash()]);
        self::assertTrue(self::failure($provider->listClients(...))->unavailable(), 'and so is a panel that fails at everything');
    }

    /** The link says who its user is, and the user's key whether the link is theirs still: a name alone proves nothing. */
    public function testALinkIsItsUsersWhenItsKeyIs(): void
    {
        foreach (['reza_shop', 'ali'] as $name) {
            $user = self::json(200, self::user(['username' => $name]));

            self::assertSame($name, $this->provider([$user])->findClientByLink(self::link("https://any.example/sub/{$name}/" . self::KEY))?->name);
            self::assertSame(["GET /api/users/{$name}"], $this->sent(), "{$name}: the user the link names, alone");

            self::assertNull($this->provider([$user])->findClientByLink(self::link("https://any.example/sub/{$name}/" . self::OTHER_KEY)), "{$name}: revoked, the user has another key");
            self::assertCount(1, $this->sent(), $name);
        }
    }

    public function testAKeyWhoseLinkNamesNobodyThePanelShowsIsLookedForAmongEveryUser(): void
    {
        $users = self::page([self::user(['username' => 'zed_9', 'key' => self::OTHER_KEY]), self::user()]);
        foreach ([
            'a format after the key' => ['https://mn.example/sub/amir_1/' . self::KEY . '/clash-meta', [$users]],
            'a name the panel does not have' => ['https://mn.example/sub/someone_else/' . self::KEY, [self::json(404, ['detail' => 'User not found']), $users]],
            'one it does not show' => ['https://mn.example/sub/someone_else/' . self::KEY, [self::json(403, ['detail' => "You're not allowed"]), $users]],
        ] as $case => [$link, $answers]) {
            self::assertSame('amir_1', $this->provider($answers)->findClientByLink(self::link($link))?->name, $case);
            self::assertCount(count($answers), $this->sent(), $case);
        }

        self::assertNull($this->provider([self::page([])])->findClientByLink(self::link('https://mn.example/sub/amir_1/' . self::KEY . '/clash')));
    }

    /** The panel makes a user's id and password of its key: hashed, or — its AUTH_GENERATION_ALGORITHM `plain` — as it is. */
    public function testAConfigIsTheUserWhoseKeyMakesItsCredential(): void
    {
        // xxHash's own form of the hash, which the panel's library writes too: its published value of nothing at all.
        self::assertSame('99aa06d3014798d86001c324468d497f', hash('xxh128', ''));
        $hash = hash('xxh128', self::KEY);
        $uuid = static fn(string $hex): string => implode('-', [substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20)]);
        $users = self::page([self::user(['username' => 'zed_9', 'key' => self::OTHER_KEY]), self::user()]);
        foreach ([
            'a vless id' => 'vless://' . $uuid($hash) . '@de.example:443?security=reality#DE',
            'a vmess id' => 'vmess://' . base64_encode((string) json_encode(['add' => 'de.example', 'port' => 443, 'id' => $uuid($hash)])),
            'a trojan password' => "trojan://{$hash}@de.example:443",
            'a Shadowsocks password' => 'ss://' . base64_encode("chacha20-ietf-poly1305:{$hash}") . '@de.example:8388',
            'a plain id' => 'vless://' . $uuid(self::KEY) . '@de.example:443',
            'a plain password' => 'trojan://' . self::KEY . '@de.example:443',
        ] as $case => $config) {
            self::assertSame('amir_1', $this->provider([$users])->findClientByLink(self::link($config))?->name, $case);
        }

        self::assertNull($this->provider([$users])->findClientByLink(self::link('trojan://a-fixed-password-of-a-host@de.example:443')), 'everyone\'s: nobody\'s');
    }

    public function testALinkWithNoKeyOfThePanelsAsksItNothing(): void
    {
        self::assertNull($this->provider([])->findClientByLink(self::link('https://sub.example.com/sub/YW1pcl8xLDE3NjAyNjI0MDA8f3Kq1ZbXy')));
        self::assertSame([], $this->panel->calls());
    }

    public function testTheConfigsAreReadWithTheUsersKeyAndOnlyForOneThatRuns(): void
    {
        $provider = $this->provider([self::json(200, self::user()), new Response(200, ['Content-Type' => 'text/plain'], base64_encode('trojan://pw@de.example:443#DE'))], ['subscription_url' => 'https://sub.example.com/sub']);
        self::assertSame(['trojan://pw@de.example:443#DE'], $provider->configsOf('amir_1'));
        self::assertSame(['GET /api/users/amir_1', 'GET /sub/amir_1/' . self::KEY . '/v2ray'], $this->sent());
        self::assertSame('mn.example', $this->panel->request(2)->getUri()->getHost(), 'the panel\'s own address');

        self::assertSame([], $this->provider([self::json(200, self::user(['is_active' => false]))])->configsOf('amir_1'), 'ended: a placeholder is all there is');
        self::assertCount(1, $this->sent());

        $provider = $this->provider([self::json(404, ['detail' => 'User not found'])]);
        self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $provider->configsOf('amir_1')));
    }

    public function testItsServicesAreTheInboundsAPlanSells(): void
    {
        $row = static fn(int $id, ?string $name, array $inbounds, array $users): array => ['id' => $id, 'name' => $name, 'inbound_ids' => $inbounds, 'user_ids' => $users];
        $full = array_map(static fn(int $id): array => $row($id, "s{$id}", [1], []), range(1, 100));

        $inbounds = $this->provider([self::page([$row(3, 'Germany', [1, 5], [7, 8]), $row(4, null, [1], []), $row(5, 'Empty', [], [])])])->listInbounds();
        self::assertSame([['3', 'Germany', true, 2], ['4', '#4', true, 0], ['5', 'Empty', false, 0]], array_map(static fn($inbound): array => [$inbound->key, $inbound->remark, $inbound->enabled, $inbound->clientCount], $inbounds));
        self::assertSame([null, null], [$inbounds[0]->protocol, $inbounds[0]->port], 'a set of inbounds is of no one protocol');
        self::assertSame('page=1&size=100', $this->query(0));

        self::assertCount(101, $this->provider([self::page($full, 101), self::page([$row(101, 'last', [1], [])], 101)])->listInbounds());
        self::assertSame([], $this->provider([self::page([])])->listInbounds());
    }

    public function testTheConnectionTestIsHeldToMarzneshinItsAgeAndAnAdminThatCanSell(): void
    {
        $this->provider([self::page([self::user()]), self::admin()])->testConnection();
        self::assertSame(['GET /api/users', 'GET /api/admins/current'], $this->sent());
        self::assertSame('page=1&size=100', $this->query(0));

        // A non-sudo admin that may change users sells too.
        $this->provider([self::page([self::user()]), self::admin(['is_sudo' => false])])->testConnection();

        $provider = $this->provider([self::page([self::user()]), self::admin(['is_sudo' => false, 'modify_users_access' => false])]);
        $refused = self::failure($provider->testConnection(...));
        self::assertInstanceOf(AuthenticationException::class, $refused);
        self::assertSame(MarzneshinApiException::HINT_PERMISSION, $refused->hint);

        $provider = $this->provider([self::page([array_diff_key(self::user(), ['sub_revoked_at' => true])])]);
        $old = self::failure($provider->testConnection(...));
        self::assertInstanceOf(MarzneshinApiException::class, $old);
        self::assertTrue($old->unavailable());
        self::assertStringContainsString(MarzneshinClient::FLOOR, $old->hint);
    }

    /**
     * One user with a name the panel does not take fails every list it is in — and stops the panel from ending anyone's
     * service once it ends itself. It is looked for past the first page too, by what only such a name has.
     */
    public function testAPanelThatFailsAtAListOfItsUsersIsRefusedSayingWhatItMeansForASeller(): void
    {
        $crash = self::crash();
        $many = self::page([self::user()], 900);
        $none = self::page([]);
        foreach (['in the first page' => [$crash], 'past it, a dash' => [$many, $crash], 'past it, a dot' => [$many, $none, $crash], 'past it, an at sign' => [$many, $none, $none, $crash]] as $case => $answers) {
            $answers[] = self::admin();
            $provider = $this->provider($answers);
            $refused = self::failure($provider->testConnection(...), $case);

            self::assertInstanceOf(MarzneshinApiException::class, $refused, $case);
            self::assertStringContainsString('قطع نمی‌کند', $refused->hint, $case);
            self::assertStringContainsString('0.6.5', $refused->hint, $case);
            self::assertFalse($refused->unavailable(), "{$case}: what is sold there goes on being read");
            self::assertCount(count($answers), $this->sent(), $case);
        }

        $this->provider([$many, $none, $none, $none, self::admin()])->testConnection();
        self::assertSame(['page=1&size=1&username=-', 'page=1&size=1&username=.', 'page=1&size=1&username=%40'], [$this->query(1), $this->query(2), $this->query(3)]);
    }

    /** The panel says no version: one without a user is told by the description of its API, and one without either is not known. */
    public function testAPanelWithoutUsersIsToldByItsDescription(): void
    {
        $describes = static fn(array $fields): Response => self::json(200, ['openapi' => '3.1.0', 'components' => ['schemas' => ['UserResponse' => ['properties' => $fields]]]]);

        $this->provider([self::page([]), $describes(['username' => [], 'sub_revoked_at' => []]), self::admin()])->testConnection();
        self::assertSame(['GET /api/users', 'GET /openapi.json', 'GET /api/admins/current'], $this->sent());

        foreach (['too old' => [$describes(['username' => []]), 'به‌روز'], 'not served' => [self::json(404, ['detail' => 'Not Found']), 'یک کاربر در پنل بسازید'], 'another\'s' => [self::json(200, ['openapi' => '3.1.0']), 'یک کاربر در پنل بسازید']] as $case => [$answer, $said]) {
            $provider = $this->provider([self::page([]), $answer]);
            $refused = self::failure($provider->testConnection(...));

            self::assertInstanceOf(MarzneshinApiException::class, $refused, $case);
            self::assertTrue($refused->unavailable(), $case);
            self::assertStringContainsString($said, $refused->hint, $case);
        }
    }

    /** Guard signs in at the same path and answers the same route about its admin: its users are what it lacks. */
    public function testASiblingOrAnotherSitesJsonConnectsNothing(): void
    {
        foreach ([
            'a Guard panel' => [self::json(404, ['detail' => 'Not Found'])],
            'Marzban\'s list' => [self::json(200, ['users' => [], 'total' => 0])],
            'another site\'s page of rows' => [self::page([['id' => 1, 'title' => 'hello']])],
            'an admin that is none' => [self::page([self::user()]), self::json(200, ['username' => 'admin'])],
        ] as $case => $answers) {
            $provider = $this->provider($answers);

            self::assertInstanceOf(UnexpectedResponseException::class, self::failure($provider->testConnection(...)), $case);
        }

        $provider = $this->provider([self::json(200, ['status' => 'ok'])]);
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure($provider->listInbounds(...)), 'no list is no empty list');
    }

    public function testEveryWriteThatFailsSaysWhetherItMayHaveBeenDoneAndIsSentOnce(): void
    {
        foreach (self::writes() as $write => $call) {
            foreach (PanelFailures::all() as $case => [$failure, $mayHave]) {
                $before = $write === 'update' ? [self::json(200, self::user())] : [];
                $provider = $this->provider([...$before, $failure]);

                self::assertSame($mayHave, self::failure(static fn() => $call($provider))->mayHaveBeenDone(), "{$write}: {$case}");
                self::assertCount(count($before) + 1, $this->sent(), "{$write}: {$case}: sent once");
            }
        }
    }

    /** A success that is not the user leaves a write maybe done; a delete's answer says nothing of one. */
    public function testASuccessWithoutTheUserLeavesAWriteMaybeDone(): void
    {
        foreach (self::writes() as $write => $call) {
            foreach (['nothing' => '', 'another shape' => '{"status":"ok"}'] as $case => $body) {
                $provider = $this->provider([...($write === 'update' ? [self::json(200, self::user())] : []), new Response(200, ['Content-Type' => 'application/json'], $body)]);
                if ($write === 'delete') {
                    $call($provider);

                    continue;
                }

                self::assertTrue(self::failure(static fn() => $call($provider))->mayHaveBeenDone(), "{$write}: {$case}");
            }
        }
    }

    /** A sign-in refused again between a new user and its switch-off sent nothing — yet the user is there, unless taken back. */
    public function testASignInThatFailsAfterTheClientWasMadeLeavesItMaybeMade(): void
    {
        $timeout = PanelFailures::curl(PanelFailures::TIMEOUT);
        $provider = $this->provider([self::json(200, self::user(['data_limit' => null])), new Response(401), $timeout, $timeout]);

        self::assertTrue(self::failure(static fn() => $provider->createClient(['1'], new ClientSpec('amir_1', enabled: false)))->mayHaveBeenDone());
    }

    /** A read that fails is thrown, whatever failed it: never "no such user", nor an empty panel. */
    public function testAReadThatFailsIsNeverNothingThere(): void
    {
        $reads = [
            'a user' => static fn(ProviderInterface $p) => $p->findClient('amir_1'),
            'every user' => static fn(ProviderInterface $p) => $p->listClients(),
            'a link\'s' => static fn(ProviderInterface $p) => $p->findClientByLink(self::link('https://mn.example/sub/reza_shop/' . self::KEY)),
            'a config\'s' => static fn(ProviderInterface $p) => $p->findClientByLink(self::link('trojan://Tr0jan-Pass-1@mn.example:443')),
            'the services' => static fn(ProviderInterface $p) => $p->listInbounds(),
            'the configs' => static fn(ProviderInterface $p) => $p->configsOf('amir_1'),
            'the connection test' => static fn(ProviderInterface $p) => $p->testConnection(),
        ];
        foreach ($reads as $read => $call) {
            foreach (PanelFailures::all() as $case => [$failure]) {
                $provider = $this->provider([$failure]);

                self::assertNotInstanceOf(NotFoundException::class, self::failure(static fn() => $call($provider)), "{$read}: {$case}");
            }
        }
    }

    /** Bytes and seconds as they are, at the smallest and the largest a plan has. */
    public function testAQuotaAndATermGoAndComeBackUnchangedAtTheirEdges(): void
    {
        foreach ([1, (int) (1.5 * 1024 ** 3), 1_000_000 * 1024 ** 3] as $bytes) {
            foreach ([1, 3600, 3650 * 86400] as $seconds) {
                $user = self::json(200, self::user(['data_limit' => $bytes, 'expire_strategy' => 'start_on_first_use', 'usage_duration' => $seconds]));
                $provider = $this->provider([$user, $user, $user]);
                $spec = new ClientSpec('amir_1', $bytes, Expiry::afterFirstUse($seconds));

                foreach ([0 => $provider->createClient(['1'], $spec), 2 => $provider->updateClient($spec)] as $write => $client) {
                    self::assertSame([$bytes, $seconds], [$this->body($write)['data_limit'], $this->body($write)['usage_duration']]);
                    self::assertSame([$bytes, $seconds], [$client->totalBytes, $client->expiry->pendingSeconds()]);
                }
            }
        }
    }

    /** @return array<string, \Closure(ProviderInterface): mixed> Each write, one call of it to the panel */
    private static function writes(): array
    {
        return [
            'create' => static fn(ProviderInterface $p) => $p->createClient(['1'], new ClientSpec('amir_1')),
            'update' => static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1')),
            'rotate' => static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'),
            'switch' => static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false),
            'delete' => static fn(ProviderInterface $p) => $p->deleteClient('amir_1'),
            'reset' => static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'),
        ];
    }

    /**
     * A Marzneshin server signed in to with an admin's username and password, the panel queued with the sign-in's token
     * and then `$answers`.
     *
     * @param list<Response|NetworkException> $answers
     * @param array<string, mixed> $meta
     */
    private function provider(array $answers, array $meta = []): ProviderInterface
    {
        $this->app(); // registers the encrypter the Server casts need

        $this->log = new TestHandler();
        $this->panel = new FakePanel();
        $this->panel->raw(self::json(200, ['access_token' => 'jwt-1', 'is_sudo' => true, 'token_type' => 'bearer']));
        foreach ($answers as $answer) {
            PanelFailures::queue($this->panel, $answer);
        }
        $server = new Server(['name' => 'MN', 'driver' => 'marzneshin', 'base_url' => 'https://mn.example:8000', 'username' => 'admin', 'password' => 'pw', 'meta' => $meta]);

        return $this->service(MarzneshinDriver::class)->connect($server, new PanelHttp($this->panel->client(), new Logger('test', [$this->log])));
    }

    /** @return list<string> The calls after the sign-in, as "METHOD /path". */
    private function sent(): array
    {
        $calls = $this->panel->calls();
        self::assertSame('POST /api/admins/token', $calls[0] ?? null, 'signed in first');

        return array_slice($calls, 1);
    }

    /**
     * The body of the n-th request after the sign-in.
     *
     * @return array<string, mixed>
     */
    private function body(int $index): array
    {
        return $this->panel->params($index + 1);
    }

    /** The query of the n-th request after the sign-in. */
    private function query(int $index): string
    {
        return $this->panel->request($index + 1)->getUri()->getQuery();
    }

    /**
     * A page of rows as fastapi-pagination answers one.
     *
     * @param list<array<string, mixed>> $items
     */
    private static function page(array $items, ?int $total = null): Response
    {
        return self::json(200, ['items' => $items, 'total' => $total ?? count($items), 'page' => 1, 'size' => 100, 'pages' => 1]);
    }

    /**
     * The admin signed in with, as GET /api/admins/current answers it: a sudo one unless said.
     *
     * @param array<string, mixed> $overrides
     */
    private static function admin(array $overrides = []): Response
    {
        return self::json(200, $overrides + ['id' => 1, 'username' => 'admin', 'is_sudo' => true, 'enabled' => true, 'all_services_access' => false, 'modify_users_access' => true, 'service_ids' => [], 'subscription_url_prefix' => '']);
    }

    /**
     * A user as Marzneshin answers one: switched on, endless, 30 GB, never connected, in one service, its link a path.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function user(array $overrides = []): array
    {
        return $overrides + [
            'id' => 7,
            'username' => 'amir_1',
            'expire_strategy' => 'never',
            'expire_date' => null,
            'usage_duration' => null,
            'activation_deadline' => null,
            'key' => self::KEY,
            'data_limit' => 30 * 1024 ** 3,
            'data_limit_reset_strategy' => 'no_reset',
            'note' => '42 | amir',
            'sub_updated_at' => null,
            'sub_last_user_agent' => null,
            'online_at' => null,
            'activated' => true,
            'is_active' => true,
            'expired' => false,
            'data_limit_reached' => false,
            'enabled' => true,
            'used_traffic' => 0,
            'lifetime_used_traffic' => 0,
            'sub_revoked_at' => null,
            'created_at' => '2026-12-01T10:00:00',
            'service_ids' => [1],
            'subscription_url' => '/sub/amir_1/' . self::KEY,
            'owner_username' => 'admin',
            'traffic_reset_at' => null,
        ];
    }

    /** The panel's own crash, as the framework words it. */
    private static function crash(): Response
    {
        return new Response(500, ['Content-Type' => 'text/plain; charset=utf-8'], 'Internal Server Error');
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
