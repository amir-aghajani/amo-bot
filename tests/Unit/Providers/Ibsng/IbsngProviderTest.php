<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Ibsng;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Ibsng\IbsngApiException;
use App\Modules\Providers\Drivers\Ibsng\IbsngClient;
use App\Modules\Providers\Drivers\Ibsng\IbsngDriver;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\DTO\InboundInfo;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\PanelFailures;
use Tests\TestCase;

/**
 * IBSng's connector against a panel that keeps what it is told (IbsngPanel): after each change, whom the panel lets in,
 * with which password, until when and for how much is what counts.
 */
final class IbsngProviderTest extends TestCase
{
    use CatchesPanelFailures;

    private const NOW = '2026-12-28 12:00:07';
    private const GB = 1024 ** 3;
    private const DAY = 86_400;
    private const QUOTA = 'traffic_periodic_accounting_daily';
    private const UPDATE = 'user.updateUserAttrs';

    private IbsngPanel $panel;

    private TestHandler $log;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::NOW);
        $this->panel = new IbsngPanel();
        $this->log = new TestHandler();
    }

    public function testItIsTheFreeIbsngWithAGodAdmin(): void
    {
        $this->provider()->testConnection();
        self::assertSame(['util.version', 'group.listGroups', 'perm.hasPerm'], $this->panel->methods());

        $this->panel->god = false;
        $failure = self::failure(fn() => $this->provider()->testConnection());
        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame([AuthenticationFailure::Scope, IbsngClient::HINT_RIGHT], [$failure->failure, $failure->hint]);
    }

    /** The commercial one tells its version, by a method the free one does not have. */
    public function testACommercialIbsngIsRefused(): void
    {
        $this->panel->fail('util.version', IbsngAnswers::ok(['version' => '1.35', 'current_tag' => '320', 'branch' => 'C']));

        $failure = self::failure(fn() => $this->provider()->testConnection());

        self::assertInstanceOf(IbsngApiException::class, $failure);
        self::assertTrue($failure->unavailable());
        self::assertStringContainsString('1.35', $failure->hint);
        self::assertStringContainsString('A1.24', $failure->hint);
    }

    /** Another product's XML-RPC, or a panel that answers some other thing, is no IBSng. */
    public function testAnAnswerOfAnotherShapeIsNoConnection(): void
    {
        foreach (['util.version' => 'x', 'group.listGroups' => 'x', 'perm.hasPerm' => 'x'] as $method => $answer) {
            $this->panel->fail($method, IbsngAnswers::ok($answer));
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(fn() => $this->provider()->testConnection()), $method);
        }
        $this->panel->fail('group.listGroups', IbsngAnswers::ok([['id' => 1]]));
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(fn() => $this->provider()->testConnection()));
    }

    public function testEveryGroupIsListedAndOneNoServiceRunsOnIsOffWithItsReason(): void
    {
        $this->panel->charges += [
            'Slow' => [['cpm' => 0.0, 'cpk' => 0.0, 'assumed_kps' => 12800], ['cpm' => 0.0, 'cpk' => 0.0, 'assumed_kps' => 8]],
            'Under' => [['cpm' => 0.0, 'cpk' => 0.0, 'assumed_kps' => 12799]],
            'Unsaid' => [['cpm' => 0.0, 'cpk' => 0.0, 'assumed_kps' => 12800], ['cpm' => 0.0, 'cpk' => 0.0]],
        ];
        $this->panel->groups += [
            'Slow' => ['normal_charge' => 'Slow'],
            'Under' => ['normal_charge' => 'Under'],
            'Unsaid' => ['normal_charge' => 'Unsaid'],
            'Paid' => ['normal_charge' => 'Paid'],
            'NoCharge' => ['voip_charge' => 'Calls'],
            'NoRule' => ['normal_charge' => 'Empty'],
            'Locked' => ['normal_charge' => 'Free', 'lock' => ''],
            'Month' => ['normal_charge' => 'Free', 'rel_exp_date' => '2592000'],
            'Until' => ['normal_charge' => 'Free', 'abs_exp_date' => '1800000000'],
            'Capped' => ['normal_charge' => 'Free', 'traffic_periodic_accounting_monthly' => 'jalali'],
            'Daily' => ['normal_charge' => 'Free', self::QUOTA => '30', self::QUOTA . '_limit' => '5'],
        ];

        $inbounds = $this->provider()->listInbounds();
        $raise = "در قانون شارژ \u{2068}12800\u{2069} یا بیشتر بگذارید، که فقط باعث می‌شود \u{2068}IBSng\u{2069} زودتر حجم را نگاه کند";

        self::assertSame(['30d', 'VIP', 'Slow', 'Under', 'Unsaid', 'Paid', 'NoCharge', 'NoRule', 'Locked', 'Month', 'Until', 'Capped', 'Daily'], array_map(static fn(InboundInfo $i): string => $i->key, $inbounds));
        self::assertSame([
            "Slow (\u{2068}Max BW\u{2069} شارژ آن فقط \u{2068}8\u{2069} است؛ {$raise})", "Under (\u{2068}Max BW\u{2069} شارژ آن فقط \u{2068}12799\u{2069} است؛ {$raise})", "Unsaid (سرعت در شارژ آن نوشته نشده؛ {$raise})",
            'Paid (شارژ آن قیمت دارد)', 'NoCharge (شارژ اینترنت ندارد)', 'NoRule (شارژ آن قانونی ندارد)', 'Locked (خود گروه قفل است)',
            'Month (خود گروه تاریخ انقضا دارد)', 'Until (خود گروه تاریخ انقضا دارد)', 'Capped (خود گروه سقف دوره‌ای دارد)',
        ], array_values(array_map(static fn(InboundInfo $i): string => $i->remark, array_filter($inbounds, static fn(InboundInfo $i): bool => !$i->enabled))));
        self::assertSame(['30d (Max BW: 12800 KB/s)', 'VIP (Max BW: 12800 KB/s)', 'Daily (Max BW: 12800 KB/s)'], array_values(array_map(static fn(InboundInfo $i): string => $i->remark, array_filter($inbounds, static fn(InboundInfo $i): bool => $i->enabled))), 'a daily quota of the group\'s gives way to the user\'s');
        self::assertSame(6, count(array_keys($this->panel->methods(), 'charge.listChargeRules', true)), 'each charge read once');
    }

    public function testASaleMakesAUserWhoSignsInWithWhatItsCustomerIsGiven(): void
    {
        $client = $this->provider()->createClient(['VIP'], new ClientSpec('amir_1', 30 * self::GB, Expiry::afterFirstUse(30 * self::DAY), 2, 42, '42 | امیر <a>'));

        self::assertSame(['group.getGroupInfo', 'charge.listChargeRules', 'user.getUserInfo', 'user.addNewUsers', 'user.updateUserAttrs', 'user.getUserInfo'], array_slice($this->panel->methods(), 0, 6));
        self::assertSame(['amir_1', true, 30 * self::GB, 0, 2, null, null], [$client->name, $client->enabled, $client->totalBytes, $client->usedBytes(), $client->ipLimit, $client->subscriptionUrl, $client->online]);
        self::assertSame([now()->getTimestamp() + 30 * self::DAY, null], [$client->expiry->deadline()?->getTimestamp(), $client->expiry->pendingSeconds()], 'from the sale');
        self::assertSame('amir_1', $client->credentials?->username);
        $password = (string) $client->credentials->password;
        self::assertMatchesRegularExpression('/^[a-z2-9]{10}$/D', $password);
        self::assertSame(['VIP', 1.0], [$this->user('amir_1')['group'], $this->user('amir_1')['credit']], 'one unit of the panel\'s money: none lets nobody in');
        self::assertSame('42 | امیر  - a - ', $this->panel->attrs('amir_1')['comment'], 'IBSng takes a tag\'s brackets away');

        self::assertSame('WRONG_PASSWORD', $this->panel->signIn('amir_1', 'guess'));
        self::assertNull($this->panel->signIn('amir_1', $password));
        self::assertNull($this->panel->signIn('amir_1', $password));
        self::assertSame('MAX_CONCURRENT', $this->panel->signIn('amir_1', $password));
        $this->panel->signOut('amir_1');
        $this->panel->signOut('amir_1');
        $this->later(30 * self::DAY + 1);
        self::assertSame('ABS_EXP_DATE_REACHED', $this->panel->signIn('amir_1', $password));
    }

    /**
     * IBSng's own term from the first connection is lost where a second session begins before the first one ends: with the
     * last of them out, the panel forgets it ever began. So none is ever sent, whatever the devices and whoever is on.
     */
    public function testATermFromTheFirstConnectionIsNeverLeftToThePanel(): void
    {
        $this->panel->has('byhand_1', ['rel_exp_date' => (string) (30 * self::DAY), 'multi_login' => '2']);
        self::assertSame(30 * self::DAY, $this->read('byhand_1')->expiry->pendingSeconds(), 'one set on the panel is read as it is');
        $this->panel->signIn('byhand_1', 'old-pass');
        self::assertSame(now()->getTimestamp() + 30 * self::DAY, $this->read('byhand_1')->expiry->deadline()?->getTimestamp());
        $this->panel->signIn('byhand_1', 'old-pass');
        $this->panel->signOut('byhand_1');
        $this->panel->signOut('byhand_1');
        self::assertSame(30 * self::DAY, $this->read('byhand_1')->expiry->pendingSeconds(), 'as IBSng has it: it waits again');

        $provider = $this->provider();
        $spec = static fn(string $name): ClientSpec => new ClientSpec($name, self::GB, Expiry::afterFirstUse(30 * self::DAY), 2);
        $ends = now()->getTimestamp() + 30 * self::DAY;
        $password = (string) $provider->createClient(['30d'], $spec('amir_1'))->credentials?->password;
        foreach (['amir_1' => $password, 'byhand_1' => 'old-pass'] as $name => $login) {
            $this->panel->signIn($name, $login);
            self::assertSame($ends, $provider->updateClient($spec($name))->expiry->deadline()?->getTimestamp(), $name);
            $this->panel->signIn($name, $login);
            $this->panel->signOut($name);
            $this->panel->signOut($name);
            self::assertSame($ends, $this->read($name)->expiry->deadline()?->getTimestamp(), "{$name}: whoever comes and goes");
            self::assertArrayNotHasKey('rel_exp_date', $this->panel->attrs($name));
        }
    }

    /** The hour a clock set back goes through twice: whichever of the two moments the system takes, no customer ends early. */
    public function testAnEndInARepeatedHourIsKeptOrLaterNeverEarlier(): void
    {
        $back = (int) strtotime('2027-10-31 01:00:00 UTC');
        foreach ([false, true] as $laterPass) {
            foreach ([-3601, -3600, -1800, -1, 0, 1800, 3599, 3600] as $from) {
                foreach (['a zone not known yet' => null, 'one learnt in summer' => '2027-06-01', 'one learnt in winter' => '2027-12-01'] as $case => $learnt) {
                    $this->setUp();
                    [$this->panel->zone, $this->panel->laterPass] = ['Europe/Berlin', $laterPass];
                    $provider = $this->provider();
                    $end = $back + $from;
                    if ($learnt !== null) {
                        $provider->createClient(['30d'], new ClientSpec('amir_1', 5, Expiry::at(new \DateTimeImmutable("{$learnt} UTC"))));
                    }
                    $spec = new ClientSpec('amir_1', 5, Expiry::at(new \DateTimeImmutable("@{$end}")));
                    $kept = ($learnt === null ? $provider->createClient(['30d'], $spec) : $provider->updateClient($spec))->expiry->deadline()?->getTimestamp();

                    $which = "{$from}, {$case}, " . ($laterPass ? 'the later' : 'the earlier');
                    self::assertSame((string) $kept, $this->panel->attrs('amir_1')['abs_exp_date'], $which);
                    // Out of reach is only the pass the system does not take.
                    $reached = $from < -3600 || $from >= 3600 || ($from >= 0) === $laterPass;
                    self::assertSame($reached ? $end : $end + 3600, $kept, $which);
                }
            }
        }
    }

    /** IBSng reads an end in its own zone, which it does not say, and tells it to the minute: it is kept to the second all the same. */
    public function testADeadlineIsKeptToTheSecondWhateverThePanelsZoneAndClock(): void
    {
        $ends = (int) strtotime('2027-02-01 08:30:15 UTC');
        foreach (['Asia/Tehran', 'UTC', 'America/New_York', 'Asia/Kathmandu'] as $zone) {
            foreach ([0, 47, -3000] as $ahead) {
                $this->setUp();
                [$this->panel->zone, $this->panel->ahead] = [$zone, $ahead];
                $provider = $this->provider();

                $client = $provider->createClient(['30d'], new ClientSpec('amir_1', 5, Expiry::at(new \DateTimeImmutable("@{$ends}"))));
                self::assertSame([$ends, (string) $ends], [$client->expiry->deadline()?->getTimestamp(), $this->panel->attrs('amir_1')['abs_exp_date']], "{$zone} {$ahead}");

                // The zone known, a later end is right at once — over a change of the zone's hour, at the second try.
                $this->panel->calls = [];
                foreach ([$ends + 5 * self::DAY => 1, $ends + 180 * self::DAY => $zone === 'America/New_York' ? 2 : 1] as $next => $writes) {
                    $client = $provider->updateClient(new ClientSpec('amir_1', 5, Expiry::at(new \DateTimeImmutable("@{$next}"))));
                    self::assertSame($next, $client->expiry->deadline()?->getTimestamp(), "{$zone} {$ahead}");
                    self::assertSame($writes, count(array_keys($this->panel->methods(), 'user.updateUserAttrs', true)), "{$zone} {$ahead}");
                    $this->panel->calls = [];
                }
            }
        }
    }

    public function testAnUnlimitedServiceIsMeteredAndNeverEnds(): void
    {
        $client = $this->provider()->createClient(['30d'], new ClientSpec('amir_1'));

        self::assertSame([0, 0, null, null], [$client->totalBytes, $client->ipLimit, $client->expiry->deadline(), $client->expiry->pendingSeconds()]);
        self::assertSame('255', $this->panel->attrs('amir_1')['multi_login'], 'left out, the panel allows one; 0, none');

        self::assertNull($this->panel->signIn('amir_1', (string) $client->credentials?->password));
        $this->panel->transfers('amir_1', 900 * self::GB);
        self::assertSame(900 * self::GB, $this->read('amir_1')->usedBytes());
    }

    public function testAClientMadeSwitchedOffLetsNobodyIn(): void
    {
        $client = $this->provider()->createClient(['30d'], new ClientSpec('amir_1', enabled: false));

        self::assertFalse($client->enabled);
        self::assertSame('USER_LOCKED', $this->panel->signIn('amir_1', (string) $client->credentials?->password));
        self::assertSame(1, count(array_keys($this->panel->methods(), 'user.updateUserAttrs', true)), 'made so, never on for a moment');
    }

    public function testANameTakenIsA409BeforeAnythingIsMadeAndWhenItIsTakenMeanwhile(): void
    {
        $this->panel->has('amir_1');
        $failure = self::failure(fn() => $this->provider()->createClient(['30d'], new ClientSpec('amir_1')));
        self::assertInstanceOf(IbsngApiException::class, $failure);
        self::assertSame([409, false], [$failure->httpStatus, $failure->mayHaveBeenDone()]);
        self::assertNotContains('user.addNewUsers', $this->panel->methods());

        $this->panel->meanwhile['user.updateUserAttrs'] = static function (IbsngPanel $panel): void {
            $panel->has('amir_2');
        };
        $failure = self::failure(fn() => $this->provider()->createClient(['30d'], new ClientSpec('amir_2')));
        self::assertInstanceOf(IbsngApiException::class, $failure);
        self::assertSame([409, false], [$failure->httpStatus, $failure->mayHaveBeenDone()]);
        self::assertSame(['amir_1', 'amir_2'], array_column($this->panel->users, 'name'), 'the user made for it is gone again');
    }

    public function testNothingIsSoldOnAGroupThatTakesMoneyOrIsGone(): void
    {
        $this->panel->groups['Paid'] = ['normal_charge' => 'Paid'];
        foreach (['Paid', 'Gone'] as $group) {
            $failure = self::failure(fn() => $this->provider()->createClient([$group], new ClientSpec('amir_1')));

            self::assertInstanceOf(IbsngApiException::class, $failure, $group);
            self::assertSame([422, false], [$failure->httpStatus, $failure->mayHaveBeenDone()], $group);
            self::assertStringContainsString('گروه‌های این سرور را دوباره بخوانید', $failure->hint, $group);
        }
        self::assertSame([], $this->panel->users);
    }

    public function testAUserIsInOneGroup(): void
    {
        foreach ([[], ['30d', 'VIP']] as $keys) {
            try {
                $this->provider()->createClient($keys, new ClientSpec('amir_1'));
                self::fail('expected a refusal');
            } catch (\InvalidArgumentException) {
                self::assertSame([], $this->panel->calls);
            }
        }
    }

    /** The second write refused: nothing of the user stays; one that cannot be deleted again is told in the log. */
    public function testAUserThePanelRefusesIsTakenBack(): void
    {
        $refused = IbsngAnswers::fault('INVALID_MULTI_LOGIN|Invalid Multi Login Value');
        $this->panel->fail('user.updateUserAttrs', $refused);
        $failure = self::failure(fn() => $this->provider()->createClient(['30d'], new ClientSpec('amir_1')));
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertSame([], $this->panel->users);

        $this->panel->fail('user.updateUserAttrs', $refused);
        $this->panel->fail('user.delUser', IbsngAnswers::fault('ERROR: deadlock detected'));
        self::assertTrue(self::failure(fn() => $this->provider()->createClient(['30d'], new ClientSpec('amir_1')))->mayHaveBeenDone());
        self::assertTrue($this->log->hasWarningThatContains('nor deleted again'));
    }

    /** The second write's answer lost: the user may be there without its name, which only its number finds. */
    public function testASaleWhoseSecondAnswerWasLostNamesTheUsersNumber(): void
    {
        $this->panel->fail('user.updateUserAttrs', PanelFailures::curl(PanelFailures::TIMEOUT));

        self::assertTrue(self::failure(fn() => $this->provider()->createClient(['30d'], new ClientSpec('amir_1')))->mayHaveBeenDone());

        self::assertTrue($this->log->hasWarningThatContains('without that name on the panel, delete the number there'));
        self::assertSame(['id' => (string) array_key_first($this->panel->users), 'name' => 'amir_1'], array_intersect_key($this->log->getRecords()[0]->context, ['id' => 1, 'name' => 1]));
    }

    /** Someone changed it as it was made: a customer never gets less than was sold, and the user goes. */
    public function testANewUserKeptOtherwiseIsTakenBack(): void
    {
        $this->panel->meanwhile['user.updateUserAttrs'] = static function (IbsngPanel $panel): void {
            $panel->meanwhile['user.getUserInfo'] = static function (IbsngPanel $panel): void {
                $id = array_key_last($panel->users);
                $panel->users[$id]['attrs'][self::QUOTA . '_limit'] = '1';
            };
        };

        $failure = self::failure(fn() => $this->provider()->createClient(['30d'], new ClientSpec('amir_1', self::GB)));

        self::assertInstanceOf(IbsngApiException::class, $failure);
        self::assertStringContainsString('quota', $failure->panelMessage);
        self::assertStringContainsString('همان لحظه حذف شد', $failure->hint);
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertSame([], $this->panel->users);
    }

    /** A renewal as the shop makes one: the counter emptied, then the terms — whoever is connected. */
    public function testARenewalGivesAFreshQuotaAndTerm(): void
    {
        foreach (['connected' => true, 'not connected' => false] as $case => $connected) {
            $this->setUp();
            $provider = $this->provider();
            $password = (string) $provider->createClient(['30d'], new ClientSpec('amir_1', self::GB, Expiry::afterFirstUse(30 * self::DAY)))->credentials?->password;
            self::assertNull($this->panel->signIn('amir_1', $password));
            $this->panel->transfers('amir_1', self::GB);
            $this->later(20 * self::DAY);
            if (!$connected) {
                $this->panel->signOut('amir_1');
                self::assertSame('TRAFFIC_QUOTA_EXCEEDED', $this->panel->signIn('amir_1', $password));
            }
            self::assertSame(self::GB, $this->read('amir_1')->usedBytes(), $case);

            $this->panel->calls = [];
            $provider->resetClientTraffic('amir_1');
            self::assertSame($connected ? 2 : 1, count(array_keys($this->panel->methods(), 'user.updateUserAttrs', true)), "{$case}: read afresh first");
            self::assertSame(0, $this->read('amir_1')->usedBytes(), $case);
            $client = $provider->updateClient(new ClientSpec('amir_1', 2 * self::GB, Expiry::afterFirstUse(30 * self::DAY)));

            self::assertSame([2 * self::GB, 0, now()->getTimestamp() + 30 * self::DAY], [$client->totalBytes, $client->usedBytes(), $client->expiry->deadline()?->getTimestamp()], $case);
            if ($connected) {
                $this->panel->transfers('amir_1', 5);
                self::assertSame(5, $this->read('amir_1')->usedBytes());
                $this->panel->signOut('amir_1');
            }
            self::assertNull($this->panel->signIn('amir_1', $password), $case);
            $this->panel->signOut('amir_1');

            // And the next one: the period goes back and forth.
            $provider->resetClientTraffic('amir_1');
            self::assertSame([0, '3650'], [$this->read('amir_1')->usedBytes(), $this->panel->attrs('amir_1')[self::QUOTA]], $case);
        }
    }

    /**
     * Two sessions, one of which ended: its traffic is in the panel's table and not in its memory, which a reset would
     * leave there — to come back with the next change, and to keep the other session from ever ending.
     */
    public function testAResetAmongSeveralSessionsBringsNothingBackAndLetsTheSessionsEnd(): void
    {
        $provider = $this->provider();
        $spec = new ClientSpec('amir_1', self::GB, Expiry::afterFirstUse(30 * self::DAY), 3);
        $password = (string) $provider->createClient(['30d'], $spec)->credentials?->password;
        $this->panel->signIn('amir_1', $password);
        $this->panel->signIn('amir_1', $password);
        $this->panel->transfers('amir_1', 700, 0);
        $this->panel->transfers('amir_1', 300, 1);
        $this->panel->signOut('amir_1');
        self::assertSame(1000, $this->read('amir_1')->usedBytes());

        $provider->resetClientTraffic('amir_1');
        self::assertSame(0, $this->read('amir_1')->usedBytes());
        self::assertSame(0, $provider->updateClient($spec)->usedBytes(), 'nothing comes back with the terms');
        $this->panel->transfers('amir_1', 40);
        self::assertSame(40, $provider->updateClient($spec)->usedBytes());

        $this->panel->signOut('amir_1');
        self::assertSame([0, 40], [$this->panel->sessions('amir_1'), $this->read('amir_1')->usedBytes()], 'the last session ended, counted once');
    }

    /** A connected customer goes on using: as much again as before by the time it is read back is no reset that failed. */
    public function testAResetStandsHoweverMuchIsUsedMeanwhile(): void
    {
        $this->panel->has('amir_1', [self::QUOTA => '3650', self::QUOTA . '_limit' => '5000']);
        $this->panel->signIn('amir_1', 'old-pass');
        $this->panel->transfers('amir_1', 500);
        $this->panel->meanwhile[self::UPDATE] = static function (IbsngPanel $panel): void {
            $panel->meanwhile['user.getUserInfo'] = static function (IbsngPanel $panel): void {
                $panel->transfers('amir_1', 600);
            };
        };

        $this->provider()->resetClientTraffic('amir_1');

        self::assertSame([600, '3651'], [$this->read('amir_1')->usedBytes(), $this->panel->attrs('amir_1')[self::QUOTA]]);
    }

    /** A period the panel did not take is a reset that was not made. */
    public function testAResetThePanelDidNotKeepIsAFailureAfterTheWrite(): void
    {
        $this->panel->has('amir_1', [self::QUOTA => '3650', self::QUOTA . '_limit' => '5000']);
        $this->panel->fail(self::UPDATE, IbsngAnswers::ok(''));

        self::assertTrue(self::failure(fn() => $this->provider()->resetClientTraffic('amir_1'))->mayHaveBeenDone());
    }

    /** The first of a connected user's two writes changes nothing: failed, the reset was never begun; the second alone may be done. */
    public function testAResetOfAConnectedUserSaysWhichOfItsWritesFailed(): void
    {
        $timeout = PanelFailures::curl(PanelFailures::TIMEOUT);
        $this->panel->has('amir_1', [self::QUOTA => '3650', self::QUOTA . '_limit' => '5000']);
        $this->panel->signIn('amir_1', 'old-pass');
        $this->panel->transfers('amir_1', 9);

        $this->panel->fail('user.updateUserAttrs', $timeout, done: true);
        self::assertFalse(self::failure(fn() => $this->provider()->resetClientTraffic('amir_1'))->mayHaveBeenDone());
        self::assertSame(9, $this->read('amir_1')->usedBytes());

        $this->panel->meanwhile['user.updateUserAttrs'] = static function (IbsngPanel $panel) use ($timeout): void {
            $panel->meanwhile['user.updateUserAttrs'] = static function (IbsngPanel $panel) use ($timeout): void {
                $panel->fail('user.updateUserAttrs', $timeout, done: true);
            };
        };
        self::assertTrue(self::failure(fn() => $this->provider()->resetClientTraffic('amir_1'))->mayHaveBeenDone());
        self::assertSame(0, $this->read('amir_1')->usedBytes());
    }

    public function testAnUpdateKeepsWhatWasUsedAndTheNameAndPassword(): void
    {
        $provider = $this->provider();
        $password = (string) $provider->createClient(['30d'], new ClientSpec('amir_1', self::GB, Expiry::afterFirstUse(self::DAY)))->credentials?->password;
        $this->panel->signIn('amir_1', $password);
        $this->panel->transfers('amir_1', 700);
        $this->panel->signOut('amir_1');

        $client = $provider->updateClient(new ClientSpec('amir_1', 2 * self::GB, ipLimit: 3));

        self::assertSame([700, 2 * self::GB, 3, $password], [$client->usedBytes(), $client->totalBytes, $client->ipLimit, $client->credentials?->password]);
        self::assertSame([null, null], [$client->expiry->deadline(), $client->expiry->pendingSeconds()], 'a term taken away: it never ends');
        self::assertArrayNotHasKey('rel_exp_date', $this->panel->attrs('amir_1'));
    }

    public function testAnUpdateLeavesTheClientOnOrOffAsItSays(): void
    {
        $provider = $this->provider();
        $password = (string) $provider->createClient(['30d'], new ClientSpec('amir_1'))->credentials?->password;
        $this->panel->signIn('amir_1', $password);

        self::assertFalse($provider->updateClient(new ClientSpec('amir_1', enabled: false))->enabled);
        self::assertSame(0, $this->panel->sessions('amir_1'), 'who is connected is cut');
        self::assertFalse($provider->updateClient(new ClientSpec('amir_1', 5, enabled: false))->enabled);
        self::assertTrue($provider->updateClient(new ClientSpec('amir_1', 5))->enabled);
        self::assertNull($this->panel->signIn('amir_1', $password));
    }

    /** A user of the owner's: its month's quota goes on until its first renewal, and so does what the panel counted. */
    public function testAUserMadeByHandIsTakenOverAtItsFirstReset(): void
    {
        $this->panel->has('amir_1', [self::QUOTA => '30', self::QUOTA . '_limit' => '1000', self::QUOTA . '_usage' => '400', self::QUOTA . '_reset' => '1800000000', 'traffic_periodic_accounting_monthly' => 'jalali', 'comment' => 'mine']);
        $provider = $this->provider();
        self::assertSame([400, 1000, null], [$this->read('amir_1')->usedBytes(), $this->read('amir_1')->totalBytes, $this->read('amir_1')->ipLimit], 'its group\'s login limit, or one: not said');

        self::assertSame(400, $provider->updateClient(new ClientSpec('amir_1', 2000))->usedBytes());
        self::assertSame(['30', 'mine'], [$this->panel->attrs('amir_1')[self::QUOTA], $this->panel->attrs('amir_1')['comment']]);

        $provider->resetClientTraffic('amir_1');
        self::assertSame('3650', $this->panel->attrs('amir_1')[self::QUOTA]);
        self::assertArrayNotHasKey('traffic_periodic_accounting_monthly', $this->panel->attrs('amir_1'));

        // One without any quota has nothing counted, so nothing to empty.
        $this->panel->has('sara_1');
        $this->panel->calls = [];
        $provider->resetClientTraffic('sara_1');
        self::assertSame(['user.getUserInfo'], $this->panel->methods());
    }

    public function testSwitchedOffNobodyStaysConnectedAndOnAgainItIsLetIn(): void
    {
        $provider = $this->provider();
        $password = (string) $provider->createClient(['30d'], new ClientSpec('amir_1'))->credentials?->password;
        $this->panel->signIn('amir_1', $password);
        $this->panel->has('amir_10');
        $this->panel->signIn('amir_10', 'old-pass');

        $provider->setClientEnabled('amir_1', false);
        self::assertSame([0, 1], [$this->panel->sessions('amir_1'), $this->panel->sessions('amir_10')], 'nor anyone whose name begins the same');
        self::assertSame('USER_LOCKED', $this->panel->signIn('amir_1', $password));

        $this->panel->calls = [];
        $provider->setClientEnabled('amir_1', false);
        self::assertSame(['user.getUserInfo'], $this->panel->methods(), 'off already');

        $provider->setClientEnabled('amir_1', true);
        self::assertNull($this->panel->signIn('amir_1', $password));
    }

    /** The lock holds at the next sign-in, so a session that could not be cut is no failure of the switch; asked again, it is cut. */
    public function testASessionThatCannotBeCutLeavesTheSwitchDone(): void
    {
        foreach (['the list' => 'report.getOnlineUsers', 'the kill' => 'user.killUser'] as $case => $method) {
            $this->setUp();
            $provider = $this->provider();
            $password = (string) $provider->createClient(['30d'], new ClientSpec('amir_1'))->credentials?->password;
            $this->panel->signIn('amir_1', $password);
            $this->panel->fail($method, PanelFailures::curl(PanelFailures::TIMEOUT));

            $provider->setClientEnabled('amir_1', false);

            self::assertSame(1, $this->panel->sessions('amir_1'), $case);
            self::assertFalse($this->read('amir_1')->enabled, $case);
            self::assertTrue($this->log->hasWarningThatContains('may not have ended the open session'), $case);

            $provider->setClientEnabled('amir_1', false);
            self::assertSame(0, $this->panel->sessions('amir_1'), $case);
        }
    }

    public function testASessionThatEndedByItselfIsNoWarning(): void
    {
        $this->panel->has('amir_1');
        $this->panel->signIn('amir_1', 'old-pass');
        $this->panel->meanwhile['user.killUser'] = static function (IbsngPanel $panel): void {
            $panel->signOut('amir_1');
        };

        $this->provider()->setClientEnabled('amir_1', false);

        self::assertFalse($this->log->hasWarningRecords());
    }

    public function testANewPasswordCutsWhoeverUsesTheOldOne(): void
    {
        $provider = $this->provider();
        $made = $provider->createClient(['30d'], new ClientSpec('amir_1', self::GB, Expiry::afterFirstUse(self::DAY), 2));
        $old = (string) $made->credentials?->password;
        $this->panel->signIn('amir_1', $old);
        $this->panel->transfers('amir_1', 9);

        $client = $provider->rotateClientCredentials('amir_1');

        $new = (string) $client->credentials?->password;
        self::assertNotSame($old, $new);
        self::assertSame(['amir_1', self::GB, 9, 2], [$client->credentials?->username, $client->totalBytes, $client->usedBytes(), $client->ipLimit]);
        self::assertSame(0, $this->panel->sessions('amir_1'));
        self::assertSame(['WRONG_PASSWORD', null], [$this->panel->signIn('amir_1', $old), $this->panel->signIn('amir_1', $new)]);
    }

    public function testADeleteTakesTheUserOffConnectedOrNot(): void
    {
        $this->panel->has('amir_1');
        $this->provider()->deleteClient('amir_1');
        self::assertSame(['user.getUserInfo', 'user.delUser'], $this->panel->methods());

        // Connected, on a VPN server that hears the kill or one that does not: struck off the list, it can be deleted.
        foreach ([true, false] as $kills) {
            $this->panel->kills = $kills;
            $this->panel->has('amir_1');
            $this->panel->signIn('amir_1', 'old-pass');
            $this->panel->calls = [];
            $this->provider()->deleteClient('amir_1');
            self::assertSame(['user.getUserInfo', 'user.updateUserAttrs', 'report.getOnlineUsers', 'user.killUser', 'user.killUser', 'user.delUser'], $this->panel->methods());
            self::assertSame([], $this->panel->users);
        }

        // Connected between the read and the delete.
        $this->panel->has('amir_1');
        $this->panel->meanwhile['user.delUser'] = static function (IbsngPanel $panel): void {
            $panel->signIn('amir_1', 'old-pass');
        };
        $this->provider()->deleteClient('amir_1');
        self::assertNull($this->provider()->findClient('amir_1'));

        self::assertInstanceOf(NotFoundException::class, self::failure(fn() => $this->provider()->deleteClient('amir_1')));
    }

    /** Stopped at any step, the user is there and lets nobody in, the failure says to look, and asking again finishes it. */
    public function testADeleteThatStopsHalfwayIsFinishedByAskingAgain(): void
    {
        $timeout = PanelFailures::curl(PanelFailures::TIMEOUT);
        foreach ([
            'its session kept' => ['report.getOnlineUsers', $timeout, IbsngApiException::class],
            'the delete lost' => ['user.delUser', $timeout, null],
        ] as $case => [$method, $failed, $kind]) {
            $this->setUp();
            $this->panel->has('amir_1');
            $this->panel->signIn('amir_1', 'old-pass');
            $this->panel->fail($method, $failed);

            $failure = self::failure(fn() => $this->provider()->deleteClient('amir_1'), $case);

            self::assertTrue($failure->mayHaveBeenDone(), $case);
            if ($kind !== null) {
                self::assertInstanceOf($kind, $failure);
                self::assertStringContainsString('دوباره حذف کنید', $failure->hint, $case);
            }
            self::assertFalse($this->read('amir_1')->enabled, $case);

            $this->provider()->deleteClient('amir_1');
            self::assertSame([], $this->panel->users, $case);
        }
    }

    public function testWhetherItIsConnectedIsSaidWhenAsked(): void
    {
        $this->panel->has('amir_1');
        self::assertSame([null, false], [$this->read('amir_1')->online, $this->provider()->findClient('amir_1', true)?->online]);
        $this->panel->signIn('amir_1', 'old-pass');
        self::assertTrue($this->provider()->findClient('amir_1', true)?->online);
    }

    /** `a,b` and `a{1-9}` are several names to IBSng: such a name is nobody's, and is not asked about. */
    public function testANameThePanelCouldNotHaveIsNobodys(): void
    {
        foreach (['amir_1,sara_1', 'amir_{1-9}', '', 'امیر'] as $name) {
            self::assertNull($this->provider()->findClient($name), $name);
        }
        self::assertSame([], $this->panel->calls);
    }

    /** An answer about somebody else, or none, is never the client's. */
    public function testAnAnswerThatDoesNotNameTheClientIsNotUnderstood(): void
    {
        $other = ['basic_info' => ['user_id' => 7], 'attrs' => ['normal_username' => 'AMIR_1'], 'online_status' => false];
        foreach ([(object) [], (object) ['7' => $other], (object) ['7' => ['attrs' => 'x']], 'x'] as $answer) {
            $this->panel->fail('user.getUserInfo', IbsngAnswers::ok($answer));
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(fn() => $this->provider()->findClient('amir_1')));
        }
    }

    public function testEveryUserWithANameIsListedPageByPage(): void
    {
        for ($i = 1; $i <= 250; $i++) {
            $this->panel->has("u_{$i}");
        }
        $this->panel->users[array_key_first($this->panel->users)]['name'] = null;

        $clients = $this->provider()->listClients();

        self::assertCount(249, $clients);
        self::assertSame(['u_2', 'u_250'], [$clients[0]->name, $clients[248]->name]);
        self::assertSame(['perm.hasPerm', 'user.searchUser', 'user.getUserInfo', 'user.getUserInfo', 'user.getUserInfo'], $this->panel->methods());
    }

    /** One deleted between two pages moves the rest up, and one of them past the page's edge: never read as gone. */
    public function testAUserDeletedUnderAListingHidesNoOther(): void
    {
        for ($i = 1; $i <= 3005; $i++) {
            $this->panel->has("u_{$i}");
        }
        $first = array_key_first($this->panel->users);
        $this->panel->meanwhile['user.searchUser'] = static function (IbsngPanel $panel) use ($first): void {
            $panel->meanwhile['user.searchUser'] = static function (IbsngPanel $panel) use ($first): void {
                unset($panel->users[$first]);
            };
        };

        $clients = $this->provider()->listClients();
        self::assertCount(3004, $clients);
        self::assertSame(4, count(array_keys($this->panel->methods(), 'user.searchUser', true)), 'begun again');

        // And one deleted before its page is read fails no other's reading.
        $this->panel->meanwhile['user.getUserInfo'] = static function (IbsngPanel $panel) use ($first): void {
            unset($panel->users[$first + 40]);
        };
        self::assertCount(3003, $this->provider()->listClients());
    }

    /**
     * A user whose answer IBSng cannot write — a term by hand whose end is past January 2038 — fails the whole call it is
     * in: it is left out alone, its number in the log, and asked about by its name it is a failure of its own, not the
     * server's, nor "gone".
     */
    public function testAUserIbsngCannotTellOfHidesNoOther(): void
    {
        for ($i = 1; $i <= 150; $i++) {
            $this->panel->has("u_{$i}");
        }
        $bad = $this->panel->has('far_1', ['rel_exp_date' => (string) (12 * 365 * self::DAY), 'first_login' => (string) now()->getTimestamp()]);
        $this->panel->has('last_1');

        $names = array_map(static fn(ClientInfo $client): string => $client->name, $this->provider()->listClients());

        self::assertCount(151, $names);
        self::assertSame([false, true], [in_array('far_1', $names, true), in_array('last_1', $names, true)]);
        self::assertTrue($this->log->hasWarningThatContains('could not tell of user number'));
        self::assertSame((string) $bad, $this->log->getRecords()[0]->context['id'] ?? null);

        $failure = self::failure(fn() => $this->provider()->findClient('far_1'));
        self::assertInstanceOf(IbsngApiException::class, $failure);
        self::assertFalse($failure->unavailable());
        self::assertStringContainsString('۲۰۳۸', $failure->hint);

        // Many at once: each is asked for on its own, as the shop does where a panel cannot be listed.
        for ($i = 1; $i <= 11; $i++) {
            $this->panel->has("far_1{$i}", ['rel_exp_date' => (string) (12 * 365 * self::DAY), 'first_login' => (string) now()->getTimestamp()]);
        }
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(fn() => $this->provider()->listClients()));
    }

    public function testAListThatCameShortOrFromAnAdminWhoSeesItsOwnAloneIsNone(): void
    {
        $this->panel->has('amir_1');
        foreach ([[5, []], [5, [101]], ['x', [101]], [1, ['x']]] as $answer) {
            $this->panel->fail('user.searchUser', IbsngAnswers::ok($answer));
            // Asked for the rest, it gives no more.
            $this->panel->meanwhile['user.searchUser'] = static function (IbsngPanel $panel) use ($answer): void {
                $panel->meanwhile['user.searchUser'] = static fn(IbsngPanel $panel) => $panel->fail('user.searchUser', IbsngAnswers::ok($answer));
            };
            self::assertInstanceOf(UnexpectedResponseException::class, self::failure(fn() => $this->provider()->listClients()));
            $this->panel->meanwhile = [];
        }
        $this->panel->fail('user.searchUser', IbsngAnswers::ok([50_001, [101]]));
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(fn() => $this->provider()->listClients()));

        $this->panel->god = false;
        self::assertStringContainsString('GOD', self::failure(fn() => $this->provider()->listClients())->getMessage());
    }

    /** The work of one listing is bounded by its calls: a panel that lists users it then does not tell of ends it soon. */
    public function testAListingThatLeadsNowhereEndsAfterAFewCalls(): void
    {
        $listing = function (int $users, int $page): \Throwable {
            $provider = $this->answering(static fn(string $method, array $asked): Response => match ($method) {
                'perm.hasPerm' => IbsngAnswers::ok(true),
                'user.searchUser' => IbsngAnswers::ok([$users, range($asked['from'] + 1, min($users, $asked['from'] + $page))]),
                default => IbsngAnswers::fault('USERID_DOESNT_EXISTS|User with user id 7 does not exists'),
            });

            return self::failure(static fn() => $provider->listClients());
        };

        self::assertInstanceOf(UnexpectedResponseException::class, $listing(400, 2));
        self::assertSame(['perm.hasPerm', 'user.searchUser', 'user.searchUser'], $this->panel->methods(), 'pages shorter than asked, that do not end the list');

        self::assertInstanceOf(UnsupportedOperationException::class, $listing(50_000, 3000), 'each is then asked for on its own');
        self::assertSame(1 + 17 + 2 + 200, count($this->panel->calls), 'its numbers, two pages of users, and the search in them for whoever is there');

        self::assertInstanceOf(UnexpectedResponseException::class, $listing(3001, 3001), 'more numbers than were asked for');
        self::assertCount(2, $this->panel->calls);
    }

    /** An owner deletes many users as they are listed: past what a listing looks for, each is asked for on its own, the server in use. */
    public function testManyUsersDeletedUnderAListingAreNoServerOutOfReach(): void
    {
        foreach ([10 => true, 40 => false] as $deleted => $lists) {
            $this->setUp();
            for ($i = 1; $i <= 4000; $i++) {
                $this->panel->has("u_{$i}");
            }
            $ids = array_keys($this->panel->users);
            // One a page of a hundred, once their numbers were told.
            $this->panel->meanwhile['user.getUserInfo'] = static function (IbsngPanel $panel) use ($ids, $deleted): void {
                for ($page = 0; $page < $deleted; $page++) {
                    unset($panel->users[$ids[$page * 100 + 50]]);
                }
            };

            if ($lists) {
                self::assertCount(4000 - $deleted, $this->provider()->listClients());
            } else {
                self::assertInstanceOf(UnsupportedOperationException::class, self::failure(fn() => $this->provider()->listClients()));
            }
        }
    }

    /** One deleted between the count of a page and its numbers makes the page short: asked for the rest, the panel says there is none. */
    public function testAPageShortByAUserJustDeletedIsNoShortList(): void
    {
        $this->panel->has('amir_1');
        $this->panel->fail('user.searchUser', IbsngAnswers::ok([2, [101]]));

        self::assertCount(1, $this->provider()->listClients());
    }

    /** What IBSng reads as nothing allowed is never the shop's 0, which is no limit; and only the shop's own "no limit" is one. */
    public function testALimitOfNothingIsNeverReadAsNoLimit(): void
    {
        foreach (['0' => 1, '-5' => 1, '1' => 1, '5000' => 5000, (string) (1024 ** 5 - 1) => 1024 ** 5 - 1, (string) 1024 ** 5 => 0] as $kept => $read) {
            $this->setUp();
            $this->panel->has('amir_1', [self::QUOTA => '3650', self::QUOTA . '_limit' => (string) $kept]);
            self::assertSame($read, $this->read('amir_1')->totalBytes, "a quota of {$kept}");
        }
        foreach (['0' => 1, '1' => 1, '254' => 254, '255' => 0] as $kept => $read) {
            $this->setUp();
            $this->panel->has('amir_1', ['multi_login' => (string) $kept]);
            self::assertSame([$read, 0], [$this->read('amir_1')->ipLimit, $this->read('amir_1')->totalBytes], "{$kept} logins, and no quota of its own");
        }
        $this->panel->has('sara_1', ['rel_exp_date' => '0']);
        self::assertSame('REL_EXP_DATE_REACHED', $this->panel->signIn('sara_1', 'old-pass'));
        self::assertSame(1, $this->read('sara_1')->expiry->pendingSeconds(), 'a term of nothing is not "never ends"');
        $this->panel->has('reza_1', ['abs_exp_date' => '-600000000']);
        self::assertSame('ABS_EXP_DATE_REACHED', $this->panel->signIn('reza_1', 'old-pass'));
        self::assertSame(1, $this->read('reza_1')->expiry->deadline()?->getTimestamp(), 'nor is an end before 1970');
    }

    /** Up to the most the connector claims to hold (mostDevices) a limit comes back as it was sent; a larger one is none, and none is refused. */
    public function testALimitOfDevicesPastTheMostThePanelHoldsIsNoLimit(): void
    {
        $provider = $this->provider();
        $provider->createClient(['30d'], new ClientSpec('amir_1'));
        $most = (new IbsngDriver())->capabilities()->mostDevices;
        foreach ([1 => ['1', 1], 254 => ['254', 254], 255 => ['255', 0], 256 => ['255', 0], 1000 => ['255', 0], 0 => ['255', 0]] as $sold => [$sent, $read]) {
            $updated = $provider->updateClient(new ClientSpec('amir_1', ipLimit: $sold));

            self::assertSame([$sent, $read, $read], [$this->panel->attrs('amir_1')['multi_login'], $updated->ipLimit, $this->read('amir_1')->ipLimit], "{$sold} devices");
            self::assertSame($read, $provider->createClient(['30d'], new ClientSpec("sara_{$sold}", ipLimit: $sold))->ipLimit, "a sale of {$sold}");
            self::assertSame($sold > $most ? 0 : $sold, $read, "{$sold}: as the claim says");
        }
    }

    /** The owner stopped them on the panel by a quota or logins of nothing: the shop's next change of the service opens no more than one byte and one device. */
    public function testAChangeSentWithWhatWasReadOpensNoMoreThanAByteAndADevice(): void
    {
        $this->panel->has('amir_1', [self::QUOTA => '3650', self::QUOTA . '_limit' => '0', 'multi_login' => '0']);
        self::assertSame('TRAFFIC_QUOTA_EXCEEDED', $this->panel->signIn('amir_1', 'old-pass'));

        $read = $this->read('amir_1');
        $client = $this->provider()->updateClient(new ClientSpec('amir_1', $read->totalBytes, $read->expiry, (int) $read->ipLimit));

        self::assertSame([1, 1], [$client->totalBytes, $client->ipLimit]);
        self::assertSame(['1', '1'], [$this->panel->attrs('amir_1')[self::QUOTA . '_limit'], $this->panel->attrs('amir_1')['multi_login']]);
    }

    /** A number or a date no IBSng keeps is a failure about that user — never a 0, which is no limit, nor an error of PHP's. */
    public function testANumberIbsngCouldNotKeepIsNotUnderstood(): void
    {
        $quota = [self::QUOTA => '3650', self::QUOTA . '_limit' => '5000'];
        foreach ([
            'a quota of twenty digits' => [self::QUOTA . '_limit' => '99999999999999999999'] + $quota,
            'a quota that is no number' => [self::QUOTA . '_limit' => "5\0"] + $quota,
            'a quota without its limit' => [self::QUOTA => '3650'],
            'a counter past any' => [self::QUOTA . '_usage' => '1e30'] + $quota,
            'logins that are no number' => ['multi_login' => 'many'],
            'a term past the clock' => ['rel_exp_date' => 400_000_000_000_000, 'rel_exp_date_unit' => 'Years'],
            'a term in a unit there is none of' => ['rel_exp_date' => 3, 'rel_exp_date_unit' => 'Weeks'],
            'an end past the clock' => ['nearest_exp_date' => '-9000-01-01 00:00', 'nearest_exp_date_epoch' => 900_000_000_000_000_000],
            'an end that is no number' => ['nearest_exp_date_epoch' => true],
            'an end that is no date' => ['abs_exp_date' => "2040-01-01\0 00:00"],
            'a month there is none of' => ['abs_exp_date' => '2040-13-01 00:00'],
        ] as $case => $attrs) {
            $failure = self::failure(fn() => $this->telling($attrs)->findClient('amir_1'), $case);

            self::assertInstanceOf(IbsngApiException::class, $failure, $case);
            self::assertSame([false, false], [$failure->unavailable(), $failure->mayHaveBeenDone()], "{$case}: of that user, not of the server");
            self::assertStringContainsString('نمی‌تواند بخواند', $failure->hint, $case);
        }

        // A counter in Python's short form of a large number, and one an admin took below nothing, are numbers.
        foreach (['1.23456789012e+12' => 1_234_567_890_120, '-700' => 0, '12.9' => 12] as $said => $used) {
            self::assertSame($used, $this->telling([self::QUOTA . '_usage' => (string) $said] + $quota)->findClient('amir_1')?->usedBytes());
        }
    }

    /** The zone is learnt from an end and its local time alone, and one no place on earth has is none. */
    public function testAZoneThatCannotBeTeachesNothing(): void
    {
        $end = now()->getTimestamp() + self::DAY;
        $provider = $this->answering(static fn(string $method): Response => $method === self::UPDATE ? IbsngAnswers::ok('')
            : self::told(['nearest_exp_date' => '-9000-01-01 00:00', 'nearest_exp_date_epoch' => $end, self::QUOTA => '3650', self::QUOTA . '_limit' => '5', 'multi_login' => '255']));

        $client = $provider->updateClient(new ClientSpec('amir_1', 5, Expiry::at(new \DateTimeImmutable("@{$end}"))));

        self::assertSame($end, $client->expiry->deadline()?->getTimestamp());
        $sent = array_column(array_filter($this->panel->calls, static fn(array $call): bool => $call[0] === self::UPDATE), 1);
        self::assertSame(['minutes'], array_column(array_column($sent, 'attrs'), 'abs_exp_date_unit'), 'no local time is made up of it');
    }

    /** One such user in a list is left out as one IBSng cannot tell of is: the others are read. */
    public function testAUserWhoseNumbersCannotBeReadHidesNoOther(): void
    {
        $this->panel->has('amir_1');
        $odd = $this->panel->has('odd_1', ['multi_login' => '99999999999999999999']);
        $this->panel->has('sara_1');

        self::assertSame(['amir_1', 'sara_1'], array_map(static fn(ClientInfo $client): string => $client->name, $this->provider()->listClients()));
        self::assertTrue($this->log->hasWarningThatContains('could not tell of user number'));
        self::assertSame((string) $odd, $this->log->getRecords()[0]->context['id'] ?? null);
    }

    /** A write read back with a number that cannot be read may be done; a new user so kept is taken back. */
    public function testAWriteReadBackWithANumberThatCannotBeReadSaysSo(): void
    {
        $odd = static function (IbsngPanel $panel): void {
            $panel->fail('user.getUserInfo', self::told([self::QUOTA => '3650', self::QUOTA . '_limit' => (string) 1024 ** 5, 'multi_login' => '255', self::QUOTA . '_usage' => 'x']));
        };
        foreach ([
            self::UPDATE => static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1')),
            'normal_user.changePassword' => static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'),
        ] as $write => $change) {
            $this->panel->has('amir_1');
            $this->panel->meanwhile[$write] = $odd;

            $failure = self::failure(fn() => $change($this->provider()));

            self::assertInstanceOf(IbsngApiException::class, $failure, $write);
            self::assertTrue($failure->mayHaveBeenDone(), $write);
            $this->panel->users = [];
        }

        $this->panel->meanwhile[self::UPDATE] = $odd;
        $failure = self::failure(fn() => $this->provider()->createClient(['30d'], new ClientSpec('amir_1')));
        self::assertInstanceOf(IbsngApiException::class, $failure);
        self::assertStringContainsString('همان لحظه حذف شد', $failure->hint);
        self::assertSame([false, []], [$failure->mayHaveBeenDone(), $this->panel->users]);
    }

    /** Where a user has more sessions than IBSng allows anyone, only so many are asked to end: the call has a bound. */
    public function testNoMoreSessionsAreCutThanAUserCanHave(): void
    {
        $session = ['user_id' => 101, 'normal_username' => 'amir_1', 'ras_ip' => '10.0.0.1', 'unique_id_val' => '7'];
        $provider = $this->answering(static fn(string $method): Response => match ($method) {
            'user.getUserInfo' => IbsngAnswers::ok((object) ['101' => ['basic_info' => ['user_id' => 101], 'attrs' => ['normal_username' => 'amir_1'], 'online_status' => true]]),
            'report.getOnlineUsers' => IbsngAnswers::ok([array_fill(0, 1000, $session), []]),
            default => IbsngAnswers::ok(''),
        });

        $provider->setClientEnabled('amir_1', false);

        self::assertCount(255, array_keys($this->panel->methods(), 'user.killUser', true));
    }

    /** The contract's word for a password the panel does not say is null. */
    public function testAPasswordThePanelDoesNotSayIsNull(): void
    {
        $credentials = $this->telling([])->findClient('amir_1')?->credentials;

        self::assertSame(['amir_1', null], [$credentials?->username, $credentials?->password]);
    }

    public function testWhatIbsngDoesNotHave(): void
    {
        $provider = $this->provider();

        self::assertFalse($provider->servesSubscriptions());
        self::assertNull($provider->findClientByLink(ClientLink::find('https://ibs.example/sub/abcdefghijklmnopqrstuvwxyz') ?? self::fail('a link')));
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->configsOf('amir_1')));
        self::assertInstanceOf(UnsupportedOperationException::class, self::failure(static fn() => $provider->status()));
        self::assertSame([], $this->panel->calls);
    }

    public function testAnEndPastThePanelsClockIsRefusedBeforeAnythingIsMade(): void
    {
        $spec = new ClientSpec('amir_1', expiry: Expiry::at(new \DateTimeImmutable('2038-01-20 00:00:00 UTC')));
        $waits = new ClientSpec('amir_1', expiry: Expiry::afterFirstUse(12 * 365 * self::DAY));
        $this->panel->has('sara_1');

        foreach ([static fn(ProviderInterface $p) => $p->createClient(['30d'], $spec), static fn(ProviderInterface $p) => $p->createClient(['30d'], $waits), static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('sara_1', expiry: $spec->expiry))] as $write) {
            $failure = self::failure(fn() => $write($this->provider()));
            self::assertInstanceOf(IbsngApiException::class, $failure);
            self::assertStringContainsString('۲۰۳۸', $failure->hint);
            self::assertFalse($failure->mayHaveBeenDone());
        }
        self::assertSame(['sara_1'], array_column($this->panel->users, 'name'));

        $this->panel->has('far_1', ['abs_exp_date' => (string) strtotime('2040-01-01 UTC')]);
        self::assertSame('2040', $this->read('far_1')->expiry->deadline()?->format('Y'), 'one set by hand is not read as none');
    }

    /**
     * Every write against every way a call fails: whether it may have been done, and never sent twice. A refusal of a
     * new user's second write has the first taken back.
     */
    public function testEveryWriteThatFailsSaysWhetherItMayHaveBeenDoneAndIsSentOnce(): void
    {
        $writes = [
            'a new user' => ['user.addNewUsers', static fn(ProviderInterface $p) => $p->createClient(['30d'], new ClientSpec('sara_1'))],
            'its terms' => ['user.updateUserAttrs', static fn(ProviderInterface $p) => $p->createClient(['30d'], new ClientSpec('sara_1'))],
            'an update' => ['user.updateUserAttrs', static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1'))],
            'a password' => ['normal_user.changePassword', static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1')],
            'a switch' => ['user.updateUserAttrs', static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false)],
            'a delete' => ['user.delUser', static fn(ProviderInterface $p) => $p->deleteClient('amir_1')],
            'a reset' => ['user.updateUserAttrs', static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1')],
        ];
        $failures = PanelFailures::all() + ['a refusal in its words' => [IbsngAnswers::fault('INVALID_USER_COUNT|Invalid count of users 0'), false]];
        foreach ($writes as $write => [$method, $call]) {
            foreach ($failures as $case => [$failure, $mayHave]) {
                $this->setUp();
                $this->panel->has('amir_1', [self::QUOTA => '3650', self::QUOTA . '_limit' => '5']);
                $this->panel->fail($method, $failure);

                self::assertSame($mayHave, self::failure(fn() => $call($this->provider()))->mayHaveBeenDone(), "{$write}: {$case}");
                self::assertSame(1, count(array_keys($this->panel->methods(), $method, true)), "{$write}: {$case}: sent once");
                self::assertSame($write === 'its terms' && $mayHave ? 2 : 1, count($this->panel->users), "{$write}: {$case}: a user without a name stays only where nobody can say");
            }
        }
    }

    /** A read before the write that fails sent none; the read after it leaves it for the caller to look at. */
    public function testAReadBeforeAWriteAndOneAfterItAreToldApart(): void
    {
        $timeout = PanelFailures::curl(PanelFailures::TIMEOUT);
        $changes = [
            'update' => static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1')),
            'rotate' => static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'),
            'reset' => static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'),
            'create' => static fn(ProviderInterface $p) => $p->createClient(['30d'], new ClientSpec('sara_1')),
        ];
        foreach ($changes as $change => $call) {
            $this->setUp();
            $this->panel->has('amir_1', [self::QUOTA => '3650', self::QUOTA . '_limit' => '5']);
            $this->panel->fail('user.getUserInfo', $timeout);
            self::assertFalse(self::failure(fn() => $call($this->provider()))->mayHaveBeenDone(), "{$change}: before");

            $write = $change === 'rotate' ? 'normal_user.changePassword' : 'user.updateUserAttrs';
            $this->panel->meanwhile[$write] = static function (IbsngPanel $panel) use ($timeout): void {
                $panel->fail('user.getUserInfo', $timeout);
            };
            self::assertTrue(self::failure(fn() => $call($this->provider()))->mayHaveBeenDone(), "{$change}: after");
        }
        foreach ([static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false), static fn(ProviderInterface $p) => $p->deleteClient('amir_1')] as $call) {
            $this->panel->fail('user.getUserInfo', $timeout);
            self::assertFalse(self::failure(fn() => $call($this->provider()))->mayHaveBeenDone());
        }
    }

    public function testAReadThatFailsIsNeverNothingThere(): void
    {
        foreach ([
            'user.getUserInfo' => static fn(ProviderInterface $p) => $p->findClient('amir_1'),
            'user.searchUser' => static fn(ProviderInterface $p) => $p->listClients(),
            'group.getGroupInfo' => static fn(ProviderInterface $p) => $p->listInbounds(),
            'charge.listChargeRules' => static fn(ProviderInterface $p) => $p->listInbounds(),
            'util.version' => static fn(ProviderInterface $p) => $p->testConnection(),
        ] as $method => $read) {
            foreach (PanelFailures::all() as $case => [$failure]) {
                $this->panel->fail($method, $failure);
                self::assertNotInstanceOf(NotFoundException::class, self::failure(fn() => $read($this->provider()), "{$method}: {$case}"), "{$method}: {$case}");
            }
        }
    }

    /** A lost answer: the shop finds the client just as it was sent, to the second. */
    public function testAnUpdateWhoseAnswerWasLostIsFoundAsItWasSent(): void
    {
        $provider = $this->provider();
        $ends = now()->getTimestamp() + 40 * self::DAY;
        $provider->createClient(['30d'], new ClientSpec('amir_1', 5, Expiry::at(new \DateTimeImmutable('@' . ($ends - self::DAY)))));
        $this->panel->fail('user.updateUserAttrs', PanelFailures::curl(PanelFailures::TIMEOUT), done: true);

        $failure = self::failure(static fn() => $provider->updateClient(new ClientSpec('amir_1', 7, Expiry::at(new \DateTimeImmutable("@{$ends}")))));

        self::assertTrue($failure->mayHaveBeenDone());
        self::assertSame([7, $ends], [$this->read('amir_1')->totalBytes, $this->read('amir_1')->expiry->deadline()?->getTimestamp()]);
    }

    private function provider(): ProviderInterface
    {
        return $this->panel->provider(new Logger('test', [$this->log]));
    }

    /**
     * The connector of a panel that answers each call as `$answer` says.
     *
     * @param \Closure(string $method, array<string, mixed> $asked): Response $answer
     */
    private function answering(\Closure $answer): ProviderInterface
    {
        $this->panel->instead = $answer;
        $this->panel->calls = [];

        return $this->provider();
    }

    /**
     * The connector of a panel whose user amir_1 has these attributes.
     *
     * @param array<string, mixed> $attrs
     */
    private function telling(array $attrs): ProviderInterface
    {
        return $this->answering(static fn(): Response => self::told($attrs));
    }

    /** @param array<string, mixed> $attrs */
    private static function told(array $attrs): Response
    {
        return IbsngAnswers::ok((object) ['101' => ['basic_info' => ['user_id' => 101], 'attrs' => ['normal_username' => 'amir_1'] + $attrs, 'online_status' => false]]);
    }

    private function read(string $name): ClientInfo
    {
        return $this->provider()->findClient($name) ?? self::fail("{$name} is not on the panel");
    }

    /** @return array{name: string|null, password: string, group: string, credit: float, attrs: array<string, string>} */
    private function user(string $name): array
    {
        return array_values(array_filter($this->panel->users, static fn(array $user): bool => $user['name'] === $name))[0];
    }

    private function later(int $seconds): void
    {
        Carbon::setTestNow(now()->addSeconds($seconds));
    }
}
