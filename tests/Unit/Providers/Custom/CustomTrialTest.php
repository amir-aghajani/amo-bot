<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Custom;

use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Exceptions\ValidationException;
use App\Modules\Providers\Drivers\Custom\CustomClient;
use App\Modules\Providers\Drivers\Custom\CustomPass;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Drivers\Custom\Trial\CustomTrial;
use App\Modules\Providers\Drivers\Custom\Trial\CustomTry;
use App\Modules\Providers\Enums\Delivery;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Tests\Support\FakeCustomPanel;
use Tests\Support\FakePanel;
use Tests\TestCase;

/**
 * «آزمایش کامل» on a fake panel the fixture's recipe describes: every step one request, each shown with its secrets
 * masked; all passed, the pass of that recipe, address and delivery; a step failed, the run stopped and the test user
 * deleted all the same — or, its delete failing, the owner told to remove it by hand. And the one read-only request the
 * editor tries: never a write.
 */
final class CustomTrialTest extends TestCase
{
    private const NOW = '2026-12-07 10:00:00';

    private FakeCustomPanel $panel;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(new Carbon(self::NOW, 'UTC'));
        $this->app();
        $this->panel = $this->outgoingFake(FakeCustomPanel::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function testEveryStepPassedGivesThePassOfThatRecipeAddressAndDelivery(): void
    {
        $run = $this->trial()->run(self::draft(), 'owner-a');

        self::assertTrue($run['ok']);
        self::assertSame(
            ['login', 'create', 'get', 'configs', 'update', 'get_updated', 'disable', 'get_disabled', 'enable', 'get_enabled', 'reset', 'rotate', 'get_rotated', 'list', 'delete', 'get_deleted'],
            array_column($run['steps'], 'step'),
        );
        self::assertSame(['configs'], array_column(array_filter($run['steps'], static fn(array $step): bool => $step['skipped']), 'step'), 'a delivery of the link alone');
        self::assertSame([], array_filter($run['steps'], static fn(array $step): bool => !$step['ok'] && !$step['skipped']));
        self::assertMatchesRegularExpression('/^amotest[0-9a-f]{6}$/', (string) $run['test_user']);
        self::assertSame([], $this->panel->users, 'the test user deleted');
        self::assertSame(['POST /api/admin/token', 'POST /api/user', 'GET /api/user/' . $run['test_user']], array_slice($this->panel->calls, 0, 3), 'one request a step');

        $fingerprint = CustomPass::fingerprint(Recipe::parse(RecipeTest::marzban()), 'https://panel.example', Delivery::Subscription);
        self::assertTrue($this->service(CustomPass::class)->verify((string) $run['pass'], $fingerprint));

        $get = $run['steps'][2];
        self::assertSame('GET', $get['request']['method']);
        self::assertSame('https://panel.example/api/user/' . $run['test_user'], $get['request']['url']);
        self::assertContains(['Authorization', 'Bearer ••••'], $get['request']['headers']);
        self::assertSame(200, $get['status']);
        self::assertSame(1024 ** 3, $get['read']['limit']);
        self::assertTrue($get['read']['enabled']);
        self::assertStringStartsWith('https://panel.example/sub/', $get['read']['link']);
        self::assertSame('username=admin&password=••••', $run['steps'][0]['request']['body']);
        self::assertSame(['session' => 'token'], $run['steps'][0]['read']);

        $shown = (string) json_encode($run, JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString(FakeCustomPanel::PASSWORD, $shown);
        self::assertStringNotContainsString(FakeCustomPanel::TOKEN, $shown, 'not in a header, nor in the sign-in\'s answer');
    }

    public function testAFailedStepStopsTheRunAndTheTestUserIsDeletedAllTheSame(): void
    {
        // A panel that keeps no status: the user never reads switched off.
        $this->panel->ignores = ['status'];

        $run = $this->trial()->run(self::draft(), 'owner-b');

        self::assertFalse($run['ok']);
        self::assertNull($run['pass']);
        $failed = array_values(array_filter($run['steps'], static fn(array $step): bool => !$step['ok'] && !$step['skipped']));
        self::assertSame(['get_disabled'], array_column($failed, 'step'));
        self::assertStringContainsString('خاموش', (string) $failed[0]['problem']);
        $after = array_column(array_slice($run['steps'], 8), 'skipped', 'step');
        self::assertSame(['enable' => true, 'get_enabled' => true, 'reset' => true, 'rotate' => true, 'get_rotated' => true, 'list' => true, 'delete' => false, 'get_deleted' => true], $after, 'the delete runs, as its clean-up');
        self::assertSame([], $this->panel->users);
    }

    public function testAFailedDeleteSaysToRemoveTheTestUserByHand(): void
    {
        $this->panel->refuses = 'DELETE /api/user/';

        $run = $this->trial()->run(self::draft(), 'owner-c');

        $delete = array_values(array_filter($run['steps'], static fn(array $step): bool => $step['step'] === 'delete'))[0];
        self::assertFalse($delete['ok']);
        self::assertStringContainsString('را در پنل دستی حذف کنید', (string) $delete['problem']);
        self::assertStringContainsString((string) $run['test_user'], (string) $delete['problem']);
        self::assertCount(1, $this->panel->users);
        self::assertNull($run['pass']);
    }

    public function testACreateThatMayHaveBeenDoneIsCleanedUpToo(): void
    {
        $this->panel->refuses = 'POST /api/user';

        $run = $this->trial()->run(self::draft(), 'owner-d');

        self::assertSame(['login' => true, 'create' => false], array_slice(array_column($run['steps'], 'ok', 'step'), 0, 2));
        self::assertNotNull($run['test_user'], 'a 500 to a write may have made it');
        $delete = array_values(array_filter($run['steps'], static fn(array $step): bool => $step['step'] === 'delete'))[0];
        self::assertTrue($delete['ok'], 'none there: nothing to delete');
    }

    public function testARunEndsInItsTimeAndTheTestUserIsDeletedInATimeOfItsOwn(): void
    {
        // Every answer takes 25 seconds: the third request has 10 of the 60 left, and times out after them.
        $this->panel->takes = 25;

        $run = $this->trial()->run(self::draft(), 'owner-i');

        self::assertFalse($run['ok']);
        $failed = array_values(array_filter($run['steps'], static fn(array $step): bool => !$step['ok'] && !$step['skipped']));
        self::assertSame(['get'], array_column($failed, 'step'));
        self::assertNotNull($failed[0]['request'], 'sent');
        self::assertNull($failed[0]['status'], 'no answer came');
        self::assertStringContainsString('تایم‌اوت', (string) $failed[0]['problem']);
        self::assertSame([30.0, 30.0, 10.0, 25.0], $this->panel->timeouts, 'each request given the time left; the delete a time of its own');
        self::assertSame('DELETE /api/user/' . $run['test_user'], end($this->panel->calls));
        self::assertSame([], $this->panel->users);
        self::assertSame(85, CustomTrial::STEPS_SECONDS + CustomTrial::CLEANUP_SECONDS, 'within a front proxy\'s cut of about 100 seconds');
    }

    public function testNoRequestIsSentOnceTheTimeIsGone(): void
    {
        // Every answer takes half a minute: the sign-in and the create use the 60 seconds up.
        $this->panel->takes = 30;

        $run = $this->trial()->run(self::draft(), 'owner-j');

        $failed = array_values(array_filter($run['steps'], static fn(array $step): bool => !$step['ok'] && !$step['skipped']));
        self::assertSame(['get', 'delete'], array_column($failed, 'step'));
        self::assertNull($failed[0]['request'], 'never sent');
        self::assertStringContainsString(CustomClient::OUT_OF_TIME, (string) $failed[0]['problem']);
        self::assertStringContainsString('را در پنل دستی حذف کنید', (string) $failed[1]['problem'], 'a delete that timed out in its own time says so');
        self::assertSame([30.0, 30.0, 25.0], $this->panel->timeouts);
        self::assertCount(1, $this->panel->users);
    }

    public function testAListOfFewerUsersThanItsTotalNeedNotShowTheTestUser(): void
    {
        $this->panel->users['sara'] = ['id' => 9, 'username' => 'sara', 'status' => 'active', 'used_traffic' => 5, 'data_limit' => 0, 'expire' => 0, 'subscription_url' => '/sub/x', 'links' => []];
        $draft = self::draft();
        $draft['recipe']['requests']['list']['query'] = [['offset', '0'], ['limit', '1']];

        $run = $this->trial()->run($draft, 'owner-k');

        self::assertTrue($run['ok']);
        $list = array_values(array_filter($run['steps'], static fn(array $step): bool => $step['step'] === 'list'))[0];
        self::assertSame(['count' => 1, 'total' => 2, 'holds_test_user' => false, 'one_by_one' => true], $list['read'], 'the sync asks for the rest one by one');

        // Without a total to say so, a list that leaves it out fails as before.
        unset($draft['recipe']['list']['total']);
        self::assertFalse($this->trial()->run($draft, 'owner-l')['ok']);
    }

    public function testACreateAnsweredOtherwiseThanTheRecipeSaysIsCleanedUpWhenItMadeTheUser(): void
    {
        $draft = self::draft();
        $draft['recipe']['requests']['create']['ok'] = ['path' => 'success', 'equals' => true];

        $run = $this->trial()->run($draft, 'owner-m');

        self::assertSame(['login' => true, 'create' => false], array_slice(array_column($run['steps'], 'ok', 'step'), 0, 2));
        self::assertNotNull($run['test_user'], 'a 2xx its ok test fails may have made it');
        $delete = array_values(array_filter($run['steps'], static fn(array $step): bool => $step['step'] === 'delete'))[0];
        self::assertTrue($delete['ok']);
        self::assertSame([], $this->panel->users, 'read first, found, deleted');
        self::assertSame(['GET /api/user/' . $run['test_user'], 'DELETE /api/user/' . $run['test_user']], array_slice($this->panel->calls, -2));
    }

    public function testASignInThatFailsOnTheCreatesWayMadeNoTestUser(): void
    {
        // The panel refuses the session at the create, and signing in again is answered 200 without a token: the create
        // was never sent again, so nothing was made.
        $panel = $this->outgoingFake(FakePanel::class);
        $panel->raw(
            self::json(200, ['access_token' => 'tok-first-session-1', 'token_type' => 'bearer']),
            self::json(401, ['detail' => 'Could not validate credentials']),
            self::json(200, ['token_type' => 'bearer']),
        );

        $run = $this->trial()->run(self::draft(), 'owner-u');

        self::assertSame(['login' => true, 'create' => false], array_slice(array_column($run['steps'], 'ok', 'step'), 0, 2));
        self::assertNull($run['test_user'], 'no test user made');
        $delete = array_values(array_filter($run['steps'], static fn(array $step): bool => $step['step'] === 'delete'))[0];
        self::assertTrue($delete['skipped'], 'nothing to look for or delete');
        self::assertCount(3, $panel->history);
    }

    public function testAnIdTheRecipeMapsMustBeRead(): void
    {
        $draft = self::draft();
        $draft['recipe']['user']['id'] = 'uid';

        $run = $this->trial()->run($draft, 'owner-n');

        $failed = array_values(array_filter($run['steps'], static fn(array $step): bool => !$step['ok'] && !$step['skipped']));
        self::assertSame(['get'], array_column($failed, 'step'));
        self::assertStringContainsString('«خواندن جواب › شناسه کاربر»', (string) $failed[0]['problem']);
        self::assertSame([], $this->panel->users, 'deleted by its name all the same');
    }

    public function testAShortNameRuleKeepsTheTestUsersRandomPart(): void
    {
        $draft = self::draft();
        $draft['recipe']['names'] = ['min' => 3, 'max' => 7, 'chars' => 'a-z0-9_', 'lowercase' => true];

        $first = $this->trial()->run($draft, 'owner-o');
        $second = $this->trial()->run($draft, 'owner-p');

        self::assertTrue($first['ok']);
        self::assertMatchesRegularExpression('/^a[0-9a-f]{6}$/', (string) $first['test_user']);
        self::assertNotSame($first['test_user'], $second['test_user'], 'never "amotest" twice');
    }

    public function testTheDeviceLimitIsSentByTheUpdateTooAndReadBack(): void
    {
        $draft = self::draft();
        $draft['recipe']['user']['ip_limit'] = ['path' => 'ip_limit'];
        foreach (['create', 'create_on_hold', 'update'] as $key) {
            $draft['recipe']['requests'][$key]['body']['json'] = (string) preg_replace('/^\{/', '{"ip_limit": "{{ip_limit}}", ', $draft['recipe']['requests'][$key]['body']['json']);
        }

        $run = $this->trial()->run($draft, 'owner-q');
        self::assertTrue($run['ok']);
        self::assertSame(1, $run['steps'][2]['read']['ip_limit']);
        self::assertSame(2, array_values(array_filter($run['steps'], static fn(array $step): bool => $step['step'] === 'get_updated'))[0]['read']['ip_limit'], 'the update sends another limit');

        // A panel whose update keeps no limit: «کاربر اضافه» would change nothing.
        $this->panel->ignores = ['ip_limit'];
        $failed = array_values(array_filter($this->trial()->run($draft, 'owner-r')['steps'], static fn(array $step): bool => !$step['ok'] && !$step['skipped']));
        self::assertSame(['get_updated'], array_column($failed, 'step'));
        self::assertStringContainsString('تعداد کاربر هم‌زمان', (string) $failed[0]['problem']);
    }

    public function testARotationIsHeldToTheConfigsTheirOwnRequestGives(): void
    {
        $draft = self::draft();
        $draft['delivery'] = 'configs';
        unset($draft['recipe']['user']['link'], $draft['recipe']['user']['configs']);
        $draft['recipe']['requests']['configs'] = ['method' => 'GET', 'path' => '/api/user/{{username}}', 'query' => [], 'headers' => [], 'body' => ['type' => 'none', 'json' => '', 'form' => []]];
        $draft['recipe']['configs_answer'] = ['path' => 'links', 'format' => 'json'];

        $run = $this->trial()->run($draft, 'owner-s');

        // The fake's rotation renews the link alone: the configs are the old ones still.
        $failed = array_values(array_filter($run['steps'], static fn(array $step): bool => !$step['ok'] && !$step['skipped']));
        self::assertSame(['get_rotated'], array_column($failed, 'step'));
        self::assertStringContainsString('همان قبلی ماند', (string) $failed[0]['problem']);
        self::assertSame([], $this->panel->users);
    }

    public function testSomethingNoStepExpectsDeletesTheTestUserBeforeItGoesOn(): void
    {
        $this->panel->breaks = 'GET /api/users';

        try {
            $this->trial()->run(self::draft(), 'owner-t');
            self::fail('the failure goes on');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('broke', $e->getMessage());
        }

        self::assertSame([], $this->panel->users, 'the test user deleted first');
        self::assertStringStartsWith('DELETE /api/user/amotest', (string) end($this->panel->calls));
    }

    public function testARunIsOneEveryTenSecondsPerAdminAndOnlyOfACustomDraftThatIsWhole(): void
    {
        $this->trial()->run(self::draft(), 'owner-e');
        try {
            $this->trial()->run(self::draft(), 'owner-e');
            self::fail('a second run at once');
        } catch (TooManyAttemptsException $e) {
            self::assertStringContainsString('ثانیه دیگر', $e->getMessage());
        }

        self::assertArrayHasKey('driver', self::refused(fn() => $this->trial()->run(['driver' => 'marzban'] + self::draft(), 'owner-f')));
        $broken = self::draft();
        $broken['recipe']['requests']['get']['path'] = 'api';
        self::assertArrayHasKey('recipe', self::refused(fn() => $this->trial()->run($broken, 'owner-g')));
        self::assertTrue($this->trial()->run(self::draft(), 'owner-g')['ok'], 'a form refused costs no run');
    }

    public function testATryIsOneReadOnlyRequestOfADraftNotYetWhole(): void
    {
        $this->panel->users['sara'] = ['id' => 9, 'username' => 'sara', 'status' => 'active', 'used_traffic' => 5, 'data_limit' => 0, 'expire' => 0, 'subscription_url' => '/sub/x', 'links' => []];
        $draft = self::draft();
        unset($draft['name'], $draft['recipe']['user']['limit'], $draft['recipe']['errors']);

        $step = $this->try()->run(['request' => 'get', 'user' => 'sara'] + $draft, 'owner-h')['step'];
        self::assertSame('get', $step['step']);
        self::assertTrue($step['ok']);
        self::assertSame('sara', json_decode((string) $step['answer'], true)['username']);
        self::assertNull($step['read'], 'the user part is not whole: nothing read');
        self::assertSame(['POST /api/admin/token', 'GET /api/user/sara'], $this->panel->calls);

        $login = $this->try()->run(['request' => 'login'] + $draft, 'owner-h')['step'];
        self::assertSame(['session' => 'token'], $login['read']);
        self::assertStringNotContainsString(FakeCustomPanel::TOKEN, (string) json_encode($login));

        $missing = $this->try()->run(['request' => 'get', 'user' => 'nobody'] + self::draft(), 'owner-h')['step'];
        self::assertSame(['found' => false], $missing['read'], 'the draft\'s "not found" says so');
        self::assertSame(404, $missing['status']);

        $list = $this->try()->run(['request' => 'list'] + self::draft(), 'owner-h')['step'];
        self::assertSame(1, $list['read']['count']);
        self::assertSame('sara', $list['read']['first']['name']);

        self::assertArrayHasKey('request', self::refused(fn() => $this->try()->run(['request' => 'create'] + $draft, 'owner-h')), 'no write is tried');
        self::assertArrayHasKey('user', self::refused(fn() => $this->try()->run(['request' => 'get'] + $draft, 'owner-h')));
        self::assertSame([], array_values(array_filter($this->panel->calls, static fn(string $call): bool => !str_starts_with($call, 'GET ') && $call !== 'POST /api/admin/token')), 'nothing but reads and the sign-in');
    }

    public function testATryQuotesThePanelsWordsAndWhereItPointsWithEverySecretMasked(): void
    {
        $session = 'tok-session-0123456789';
        $panel = $this->outgoingFake(FakePanel::class);
        $panel->raw(
            self::json(200, ['access_token' => $session]),
            self::json(400, ['detail' => 'No access with ' . $session . ' for ' . FakeCustomPanel::PASSWORD]),
            self::json(200, ['access_token' => $session]),
            new Response(302, ['Location' => 'https://panel.example/login?next=' . $session]),
        );

        foreach (['the panel\'s words' => 'HTTP 400', 'where it points' => 'HTTP 302'] as $case => $status) {
            // Each try signs in afresh: a draft keeps no session.
            $problem = (string) $this->try()->run(['request' => 'get', 'user' => 'sara'] + self::draft(), 'owner-v')['step']['problem'];

            self::assertStringContainsString($status, $problem, $case);
            self::assertStringContainsString('••••', $problem, $case);
            self::assertStringNotContainsString($session, $problem, $case);
            self::assertStringNotContainsString(FakeCustomPanel::PASSWORD, $problem, $case);
        }
    }

    public function testATriedListsTotalIsAWholeCountThatNeverOverflows(): void
    {
        // A number past what an integer holds (1e20 in the JSON): more than any list gives, never a warning and garbage.
        $panel = $this->outgoingFake(FakePanel::class);
        $panel->raw(self::json(200, ['access_token' => 'tok-session-0123456789']), self::json(200, ['users' => [], 'total' => 1e20]));

        $step = $this->try()->run(['request' => 'list'] + self::draft(), 'owner-w')['step'];

        self::assertTrue($step['ok']);
        self::assertSame(['count' => 0, 'total' => PHP_INT_MAX], $step['read']);
    }

    private function trial(): CustomTrial
    {
        return $this->service(CustomTrial::class);
    }

    private function try(): CustomTry
    {
        return $this->service(CustomTry::class);
    }

    /** @return array<string, mixed> A whole server form of the fixture's recipe on the fake panel */
    private static function draft(): array
    {
        return [
            'driver' => 'custom', 'name' => 'Custom', 'base_url' => 'https://panel.example', 'username' => FakeCustomPanel::USERNAME, 'password' => FakeCustomPanel::PASSWORD,
            'recipe' => RecipeTest::marzban(), 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true, 'delivery' => 'subscription',
        ];
    }

    private static function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /**
     * @param \Closure(): mixed $call
     * @return array<string, list<string>>
     */
    private static function refused(\Closure $call): array
    {
        try {
            $call();
        } catch (ValidationException $e) {
            return $e->errors();
        }

        self::fail('nothing refused');
    }
}
