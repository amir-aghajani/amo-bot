<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Config\ConfigFile;
use App\Core\Config\Repository as Config;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Api\Limits;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\Polling\LongPolls;
use App\Support\LocalTime;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Connection;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use PHPUnit\Framework\AssertionFailedError;
use Psr\Log\LoggerInterface;
use Tests\Fakes\Car;
use Tests\Fakes\Engine;
use Tests\Support\FakeTelegram;
use Tests\TestCase;

/**
 * What every test leans on: the app under test touches nothing of this machine's — the files it writes are the run's
 * own, its log goes nowhere, its outgoing HTTP reaches no network —; a test hands it a double by swapping a leaf, so
 * what was built around the real thing talks to the double without being built again; and nothing a test made or
 * swapped reaches the next one.
 */
final class TestHarnessTest extends TestCase
{
    public function testTheFilesTheAppWritesAreTheRunsOwn(): void
    {
        $project = (string) realpath($this->app()->basePath());
        foreach (array_keys(self::FILES) as $entry) {
            $path = (string) $this->app()->container()->get($entry);
            self::assertStringStartsWith((string) realpath(sys_get_temp_dir()), (string) realpath(dirname($path)), $entry);
            self::assertStringStartsNotWith($project, (string) realpath(dirname($path)), "{$entry} is not this machine's");
        }
        self::assertSame($this->app()->container()->get('config.file'), $this->service(ConfigFile::class)->path(), 'the config.php the settings screens edit');
        self::assertFileDoesNotExist($this->service(ConfigFile::class)->path(), 'the one the app booted with is gone once read: a test starts with none');
        self::assertSame('sqlite', $this->service(Config::class)->get('database.driver'), 'booted on the suite\'s own configuration, never this machine\'s');
    }

    public function testOutgoingHttpReachesNoNetworkUntilATestHandsItAFake(): void
    {
        $http = $this->service(ClientInterface::class);

        try {
            $http->request('GET', 'https://panel.example/panel/api/server/status');
            self::fail('a request went out');
        } catch (ConnectException $e) {
            self::assertStringContainsString('No network in the tests', $e->getMessage(), 'as an unreachable host, at once');
        }

        $this->panelHttp()->ok(['cpu' => 1]);
        self::assertSame(200, $http->request('GET', 'https://panel.example/panel/api/server/status')->getStatusCode(), 'the same client, its transport the fake');
        self::assertSame(['GET /panel/api/server/status'], $this->panelHttp()->calls());
    }

    public function testThePollersLongPollsReachNoNetworkUntilTheFakeTelegram(): void
    {
        $polls = $this->service(LongPolls::class)->client();

        try {
            $polls->request('POST', 'https://api.telegram.org/bot1:x/getUpdates');
            self::fail('a poll went out');
        } catch (ConnectException) {
        }

        $this->telegram()->reply([]);
        self::assertSame(200, $polls->request('POST', 'https://api.telegram.org/bot1:x/getUpdates')->getStatusCode(), 'the poller\'s own transport is the fake too');
        self::assertSame(['getUpdates'], $this->telegram()->calls());
    }

    public function testTheBotApiTheAppHoldsTalksToTheFakeTelegram(): void
    {
        $api = $this->service(BotApi::class);
        self::assertFalse($api->hasToken(), 'no bot token until a test talks to Telegram');

        $this->telegram()->reply(['id' => FakeTelegram::BOT_ID, 'is_bot' => true, 'username' => 'amo_bot']);

        self::assertSame('amo_bot', $api->getMe()['username'], 'the client built before the fake speaks to it');
        self::assertSame([['getMe'], FakeTelegram::TOKEN], [$this->telegram()->calls(), $this->telegram()->tokenOf(0)]);
        self::assertSame(FakeTelegram::BOT_ID, $api->botId());
    }

    /**
     * swap()'s double outlives no test: what the container first makes around it — whichever test the run's order has
     * make it — is made again around the real one once that test has ended.
     */
    public function testWhatIsFirstMadeAroundADoubleIsMadeAgainOnceTheTestEnds(): void
    {
        $double = new class extends Engine {};
        $this->swap(Engine::class, $double);
        self::assertSame($double, $this->service(Car::class)->engine, 'made around the double');

        // The test's end, played here.
        $this->tearDown();

        self::assertSame(Engine::class, $this->service(Car::class)->engine::class, 'forgotten with the double');
    }

    /** A service holds what it read of rows and files that are gone with their test: the next one makes its own. */
    public function testWhatATestMadeIsForgottenOnceItEnds(): void
    {
        $database = $this->service(Connection::class);
        $car = $this->service(Car::class);

        // The test's end, played here.
        $this->tearDown();

        self::assertNotSame($car, $this->service(Car::class));
        self::assertSame($database, $this->service(Connection::class), 'what the boot made stays: the database is in memory');
    }

    /**
     * A call Telegram would refuse, or whose words it would change, fails the test that made it — unless the test has the
     * fake refuse it; what it takes fails nothing.
     */
    public function testACallTelegramWouldNotTakeFailsTheTest(): void
    {
        $api = $this->telegram()->api();
        $button = static fn(array $button): array => ['reply_markup' => ['inline_keyboard' => [[$button]]]];
        $api->sendMessage(1, '<b>یک</b> &amp; دو', $button(['text' => 'باز', 'callback_data' => str_repeat('a', 64)]));
        $api->sendText(1, '1 < 2 <b>');
        self::assertSame([], $this->telegram()->faults, 'what it takes');

        $this->telegram()->fail(400, "Bad Request: can't parse entities");
        try {
            $api->sendMessage(1, '<b>یک');
            self::fail('refused');
        } catch (TelegramApiException) {
            self::assertSame([], $this->telegram()->faults, 'refused, as the test had it');
        }

        foreach ([
            'a tag left open' => static fn() => $api->sendMessage(1, '<b>یک'),
            'no words' => static fn() => $api->sendMessage(1, '<b> </b>'),
            'a message too long' => static fn() => $api->editMessageText(1, 2, str_repeat('ا', Limits::MESSAGE + 1)),
            'a caption too long' => static fn() => $api->sendPhotoById(1, 'photo-1', ['caption' => str_repeat('ا', Limits::CAPTION + 1)]),
            'an album\'s caption left open' => static fn() => $api->sendMediaGroup(1, [['type' => 'photo', 'media' => 'a', 'caption' => '<i>یک'], ['type' => 'photo', 'media' => 'b']]),
            'callback data too long' => static fn() => $api->sendMessage(1, 'یک', $button(['text' => 'باز', 'callback_data' => str_repeat('a', 65)])),
            'a button without a label' => static fn() => $api->sendMessage(1, 'یک', $button(['text' => ' ', 'callback_data' => 'a'])),
            'a button that does nothing' => static fn() => $api->sendMessage(1, 'یک', $button(['text' => 'باز'])),
            'a mini app off https' => static fn() => $api->sendMessage(1, 'یک', $button(['text' => 'باز', 'web_app' => ['url' => 'http://shop.example']])),
            'too many buttons' => static fn() => $api->sendMessage(1, 'یک', ['reply_markup' => ['inline_keyboard' => array_fill(0, Limits::KEYBOARD_BUTTONS + 1, [['text' => 'باز', 'callback_data' => 'a']])]]),
            'marks side by side' => static fn() => $api->sendMessage(1, "یک\u{200F}\u{200E}دو"),
        ] as $what => $call) {
            $call();
            self::assertCount(1, $this->telegram()->faults, $what);
            $this->telegram()->faults = [];
        }

        $api->sendMessage(1, '<b>یک');
        self::assertStringContainsString('Telegram would refuse these calls', $this->endedWith());
    }

    /** An outgoing fake's answer lost on its way: the fake did the call, the app heard nothing of it — or something else. */
    public function testAnAnswerLostOnItsWayIsOneTheFakeGave(): void
    {
        $http = $this->service(ClientInterface::class);
        $this->panelHttp()->ok(1, 2, 3);

        $this->answerLost('/add');
        self::assertSame(200, $http->request('GET', 'https://panel.example/list')->getStatusCode(), 'another call\'s answer comes');
        try {
            $http->request('POST', 'https://panel.example/add');
            self::fail('an answer came');
        } catch (NetworkTimeoutException $e) {
            self::assertStringStartsWith('cURL error 28', $e->getMessage());
        }
        $this->answerLost('/add', new Response(502));
        self::assertSame(502, $http->request('POST', 'https://panel.example/add', ['http_errors' => false])->getStatusCode());
        self::assertSame(['GET /list', 'POST /add', 'POST /add'], $this->panelHttp()->calls(), 'all of them reached it');

        $this->answerLost('/never');
        self::assertStringContainsString('«/never»', $this->endedWith());
    }

    /** What the test's end adds is no assertion of the test's: PHPUnit tells of one that asserts nothing. */
    public function testTheEndOfATestAssertsNothing(): void
    {
        $this->telegram();
        $before = $this->numberOfAssertionsPerformed();

        $this->tearDown();

        self::assertSame($before, $this->numberOfAssertionsPerformed());
    }

    /** What the test's end, played here, fails with. */
    private function endedWith(): string
    {
        try {
            $this->tearDown();
        } catch (AssertionFailedError $e) {
            // Told once: the test's real end finds nothing left of it.
            (new \ReflectionProperty(TestCase::class, 'lost'))->setValue($this, null);

            return $e->getMessage();
        }

        self::fail('The test ended as if nothing were wrong.');
    }

    public function testTheClockStandsStillUntilTheTestMovesIt(): void
    {
        $began = now();
        usleep(2_000);

        self::assertSame($began->format('U.u'), now()->format('U.u'));
        self::assertSame(0, $began->microsecond, 'on a whole second, as a database keeps it');
    }

    /**
     * What the app keeps is UTC and what it shows is the shop's zone, three and a half hours on: code that mixes the two
     * up fails a test. A zone a test chose goes with it.
     */
    public function testTheShopIsInTehranUntilATestChoosesAnotherZone(): void
    {
        self::assertSame(['UTC', self::ZONE, self::ZONE], [date_default_timezone_get(), LocalTime::zone()->getName(), $this->service(Config::class)->get('app.timezone')]);
        self::assertSame('2026-10-10T19:00:00+00:00', self::shopTime('2026-10-10 22:30:00')->toIso8601String());

        LocalTime::use('America/Havana');
        self::assertSame('2026-10-11T02:30:00+00:00', self::shopTime('2026-10-10 22:30:00')->toIso8601String());

        // The test's end, played here.
        $this->tearDown();

        self::assertSame(self::ZONE, LocalTime::zone()->getName());
    }

    public function testTheAppsLogsGoNowhereButToTheTestThatAsks(): void
    {
        $logger = $this->service(LoggerInterface::class);
        self::assertInstanceOf(Logger::class, $logger);

        self::assertSame([NullHandler::class], array_map(get_class(...), $logger->getHandlers()), 'no file of this machine\'s');
        self::assertStringStartsWith(sys_get_temp_dir(), (string) ini_get('error_log'), 'nor PHP\'s own');

        $logs = $this->logs();
        $logger->warning('Asked for');
        self::assertTrue($logs->hasWarningThatContains('Asked for'));
    }
}
