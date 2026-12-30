<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Application;
use App\Core\Config\ConfigFile;
use App\Core\Config\Repository as Config;
use App\Core\Database\Drivers\DatabaseDriver;
use App\Core\Drivers\Registry;
use App\Core\Http\RequestId;
use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Scheduler;
use App\Core\Support\FileCache;
use App\Core\Support\Files;
use App\Core\Support\Sleeper;
use App\Modules\Bots\CurrentBot;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Rates\Services\RateSettings;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\PremiumText;
use App\Support\LocalTime;
use App\Support\PhpVersion;
use DI\Container;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Monolog\Handler\NullHandler;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use Tests\Fakes\FakePanelDriver;
use Tests\Fakes\FakeProvider;
use Tests\Fakes\NullSleeper;
use Tests\Fakes\ProbedDriver;
use Tests\Fakes\RecordingMailTransport;
use Tests\Fakes\RecordingSmsSender;
use Tests\Support\FakeAban;
use Tests\Support\FakeAqayePardakht;
use Tests\Support\FakeAtlasPay;
use Tests\Support\FakeBitPayIr;
use Tests\Support\FakeBluepal;
use Tests\Support\FakeCoinPayments;
use Tests\Support\FakeCubePay;
use Tests\Support\FakeGoogleLogin;
use Tests\Support\FakeNextPay;
use Tests\Support\FakeNowPayments;
use Tests\Support\FakeOxaPay;
use Tests\Support\FakePanel;
use Tests\Support\FakeRialit;
use Tests\Support\FakeRikhtam;
use Tests\Support\FakeTelegram;
use Tests\Support\FakeTelegramLogin;
use Tests\Support\FakeTurnstile;
use Tests\Support\FakeVandar;
use Tests\Support\FakeVariza;
use Tests\Support\FakeZarinpal;
use Tests\Support\FakeZibal;

/**
 * The base of every test: one booted application per process, kept off this machine (its own config.php, files and
 * no network). A test gets its doubles by swapping a leaf, never what was built around it: a fake transport under the
 * HTTP clients (panelHttp(), telegramLogin(), googleLogin(), turnstile(), cubePay(), zarinpal(), zibal(), atlasPay(),
 * aban(), aqayePardakht(), bitPayIr(), nextPay(), variza(), bluepal(), rialit(), rikhtam(), nowPayments(), vandar(),
 * outgoingFake() for any other — the last one made answers —, telegram()), the mail server (mail()), a log handler (logs()), config.php (configFile()), a database probe
 * (probedDatabase()), configuration (config()). Everything is put back in tearDown, and every service the test made is
 * forgotten: each test starts from the container as the boot left it, its clock standing still.
 */
abstract class TestCase extends BaseTestCase
{
    /** The files the app writes, by container entry: in the run's own folder, never storage/. */
    protected const FILES = [
        'installation.lock' => 'installed.lock',
        'install.key' => 'install-key.txt',
        'recovery.key' => 'recovery-key.txt',
        'config.file' => 'config.php',
        'config.lock' => 'config.lock',
        'schedule.state' => 'schedule.json',
        'held.time' => 'held-time.json',
        'held.requests' => 'held-requests',
        'shop.works' => 'works',
        'throttle.path' => 'throttle',
        'files.cache' => 'files',
        'jwks.path' => 'jwks',
        'panel.tokens' => 'panel-tokens',
        'qr.backgrounds' => 'qr',
        'miniapp.logos' => 'logos',
        'backups.path' => 'backups',
        'imports.path' => 'imports',
        'receipts.path' => 'receipts',
        'tickets.path' => 'tickets',
        'tutorials.path' => 'tutorials',
        'poller.lock' => 'bot-poll.lock',
        'rates.lock' => 'rates.lock',
    ];

    /**
     * The config.php every test process boots with (never this machine's): in-memory SQLite, a fixed APP_KEY, ZONE,
     * no bot token, no panel login — every setting that changes behaviour pinned.
     */
    private const CONFIG = [
        'APP_DEBUG' => true,
        'APP_URL' => 'http://localhost',
        'APP_BASE_PATH' => '',
        'APP_KEY' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        'APP_TIMEZONE' => self::ZONE,
        'OUTGOING_HTTP_TIMEOUT' => 1,
        'TRUSTED_PROXIES' => '',
        // The SQLite driver's database, in memory: made fresh for every test process.
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => ':memory:',
        // No token: a call that reaches the real Bot API instead of the fake fails at once.
        'TELEGRAM_BOT_TOKEN' => '',
        'TELEGRAM_BOT_USERNAME' => '',
        'TELEGRAM_WEBHOOK_SECRET' => '',
        'CRON_TOKEN' => '',
        // No panel login until a test sets one.
        'ADMIN_USERNAME' => '',
        'ADMIN_PASSWORD_HASH' => '',
        // What the boot itself logs, if anything; from then on the log goes nowhere (app()).
        'LOG_LEVEL' => 'debug',
        'LOG_FILE' => 'tests.log',
    ];

    /**
     * The shop's time zone, as nearly every shop's is: three and a half hours ahead of the UTC the app keeps, so a time
     * read, shown or cut at midnight in the wrong one of the two fails a test. A test of another zone — a night the clock
     * moves, a shop elsewhere — calls LocalTime::use(); tearDown puts this one back.
     */
    public const ZONE = 'Asia/Tehran';

    /** The PHP every test plays the host as (PhpVersion::setTestHost()): one without known holes, whatever runs the suite. */
    public const HOST_PHP = '8.4.27';

    /** The prefix every test's tables have (DB_PREFIX). */
    public const TABLE_PREFIX = 'amo_';

    /** Who the shop's emails come from once a test sets its mail up (mail()). */
    protected const MAIL_FROM = 'shop@example.com';

    /** The transports the app reaches Telegram through: the Bot API's, and bot:poll's long polls. */
    private const TELEGRAM = ['telegram.transport', 'telegram.polling'];

    /** Every transport the app sends outgoing HTTP through: the panels' and checks' client, and Telegram's. */
    private const TRANSPORTS = ['http.transport', ...self::TELEGRAM];

    /** What swap() makes before it puts a double in: singletons that hold the real one, by its entry. */
    private const MADE_FIRST = [Scheduler::class => [RateSettings::class]];

    private static ?Application $app = null;

    /** @var array<string, mixed> The container's entries as the boot left them: what every test starts from (app()) */
    private static array $booted = [];

    /** The run's own folder: made at boot, emptied after every test, gone when the process ends. */
    private static ?string $runDir = null;

    /** @var array<string, mixed>|null bootstrap/container.php's definitions: how a swapped entry is rebuilt and put back. */
    private static ?array $definitions = null;

    /** @var list<string> Container entries this test replaced, in the order to restore them. */
    private array $swapped = [];

    /** @var array<string, mixed> Configuration this test set, with what to put back */
    private array $configured = [];

    /** @var list<ProbedDriver> The drivers whose probes this test answered (probedDatabase()), to put back */
    private array $probed = [];

    private ?FakeTelegram $telegram = null;

    /** @var array<class-string, object> The fakes this test put under the outgoing client (outgoingFake()), by class */
    private array $outgoing = [];

    /** @var array{path: string, instead: Response|null}|null The answer this test loses on its way (answerLost()), until it is lost */
    private ?array $lost = null;

    private ?TestHandler $logs = null;

    private bool $fakePanel = false;

    /**
     * The shop's clock stands at the second the test began, until the test moves it (Carbon::setTestNow()): a run slow
     * enough to pass into the next second — or a chat's pace, a limit's window — changes nothing. No panel's session is
     * open (in memory on the command line).
     */
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::now()->startOfSecond());
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        PhpVersion::setTestHost(self::HOST_PHP);
        Budget::setTestNow(null);
        // The current shop and request id are process-wide: the next test starts with neither.
        CurrentBot::reset();
        RequestId::restore(null);
        // So is the shop's zone: a test that chose another leaves the next one in the suite's.
        LocalTime::use(self::ZONE);

        foreach ($this->swapped as $id) {
            $this->app()->container()->set($id, $this->definition($id));
        }
        $this->swapped = [];
        // Whatever the test made is forgotten — around a double, or holding what it read of rows that are gone —: the next
        // one starts from the container as the boot left it, as every request of a live shop does.
        if (self::$app !== null) {
            self::entries()->setValue(self::$app->container(), self::$booted);
        }

        $faults = $this->telegram->faults ?? [];
        if ($this->telegram !== null) {
            foreach (self::TELEGRAM as $transport) {
                self::transport($transport)->setHandler(self::offline(...));
            }
            $this->telegram = null;
        }
        if ($this->outgoing !== []) {
            self::transport('http.transport')->setHandler(self::offline(...));
            $this->outgoing = [];
        }
        if (self::$app !== null) {
            self::mailServer()->reset();
        }
        if ($this->logs !== null) {
            $logger = $this->logger();
            $logger->setHandlers(array_values(array_filter($logger->getHandlers(), fn(object $handler): bool => $handler !== $this->logs)));
            $this->logs = null;
        }
        foreach ($this->probed as $driver) {
            $driver->reset();
        }
        $this->probed = [];
        foreach ($this->configured as $key => $value) {
            $this->service(Config::class)->set($key, $value);
        }
        $this->configured = [];
        self::empty(self::runDir());

        if ($this->fakePanel) {
            FakeProvider::reset();
            $this->fakePanel = false;
        }

        parent::tearDown();

        // Last, the rest set back first — and failed, never asserted: an assertion made here would count as the test's own,
        // and no test that asserts nothing would be told of (phpunit.xml's failOnRisky).
        if ($faults !== []) {
            self::fail("Telegram would refuse these calls, or change their words:\n" . implode("\n", $faults));
        }
        if ($this->lost !== null) {
            self::fail("No call was made to «{$this->lost['path']}», whose answer the test lost (answerLost()).");
        }
    }

    /**
     * The process's application, booted the first time: on CONFIG (its config.php deleted once read, so a test starts
     * with none, as a fresh upload does), every file it writes (FILES) in the run's own folder, the router's table in one
     * beside it kept for the whole run, no network for any outgoing call until a test hands it a fake, no sleeping, and no
     * log written.
     */
    protected function app(): Application
    {
        if (self::$app === null) {
            $config = new ConfigFile(self::runDir() . '/' . self::FILES['config.file'], self::runDir() . '/' . self::FILES['config.lock']);
            $config->setMany(self::CONFIG);
            self::$app = Application::boot(dirname(__DIR__), $config->path());
            // A model a test made before the app was there was booted without its events, for the whole process: again.
            Model::clearBootedModels();
            self::empty(self::runDir());
            // Every table behind a prefix, as on a shop sharing its database (DB_PREFIX): SQL that names a table bare
            // fails here, not there.
            self::$app->container()->get(Connection::class)->setTablePrefix(self::TABLE_PREFIX);
            // A relation read row by row in a list (an N+1) fails the test; live it is only logged (DatabaseManager).
            Model::handleLazyLoadingViolationUsing(null);
            Model::preventAccessingMissingAttributes();
            $container = self::$app->container();
            foreach (self::FILES as $entry => $file) {
                $container->set($entry, self::runDir() . '/' . $file);
            }
            // Every request of every test reads the router's table as a live one does (RouteCache), from a folder no
            // test empties: a file deleted under a request that had just found it would have FastRoute write it anew.
            $container->set('routes.cache', self::runDir() . '-routes');
            $container->set(Sleeper::class, new NullSleeper());
            // The shop's email goes to the tests' own mail server, whatever config.php's MAIL_* say (mail() sets up the rest).
            $container->set('mail.transport', new RecordingMailTransport());
            // One-time codes by SMS go to the tests' own provider, off until a test sets SMS up (sms()).
            $container->set('sms.sender', new RecordingSmsSender());
            // Every database driver as a test may answer its probes (probedDatabase()) — the real one's until it does.
            // The app's own connection is booted already, on the real driver.
            $container->set('database.drivers', new Registry(array_map(
                static fn(DatabaseDriver $driver): ProbedDriver => new ProbedDriver($driver),
                $container->get('database.drivers')->all(),
            )));
            // The poller's scheduler runs here, in the test's own process and database (a process of its own would boot
            // a database of its own); BackgroundRunTest covers the other way.
            $container->set('schedule.background', null);
            foreach (self::TRANSPORTS as $transport) {
                self::transport($transport)->setHandler(self::offline(...));
            }
            // The app's log goes nowhere (each line still made whole, with its request and actor): a test that asks what was
            // logged adds a handler of its own (logs()). PHP's own log goes beside the run's folder, gone with it.
            $this->logger()->setHandlers([new NullHandler()]);
            ini_set('error_log', self::runDir() . '-php-errors.log');
            // The web app and the console are kept by the Application, whatever test asks first: made here, so that what
            // they hold is made on the suite's configuration and stays for the run.
            self::$app->http();
            self::$app->console();
            self::$booted = self::entries()->getValue($container);
        }

        return self::$app;
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    protected function service(string $id): object
    {
        return $this->app()->container()->get($id);
    }

    /**
     * Put a double in the container for this test, rebuilding the entries that hold the real one (from their
     * bootstrap/container.php definitions). The helpers above swap a leaf instead and need no such list. tearDown
     * defines each as it was and forgets every entry the test made, so no double outlives its test. Those of MADE_FIRST
     * are made before the double, to hold the real one during the test as well.
     *
     * @param string ...$rebuild Container entries this test may have made whose singleton holds `$id`
     */
    protected function swap(string $id, object $instance, string ...$rebuild): void
    {
        $container = $this->app()->container();
        array_map($container->get(...), self::MADE_FIRST[$id] ?? []);
        $container->set($id, $instance);
        foreach ($rebuild as $dependent) {
            $container->set($dependent, $this->definition($dependent));
        }

        $this->swapped = array_values(array_unique([...$rebuild, ...$this->swapped, $id]));
    }

    /**
     * The entries the container has made. PHP-DI keeps them to itself (`resolvedEntries`), hence the reflection: a
     * version that renames the property fails here, loudly.
     */
    private static function entries(): \ReflectionProperty
    {
        return new \ReflectionProperty(Container::class, 'resolvedEntries');
    }

    /** How bootstrap/container.php defines an entry: its factory or wiring there, autowiring otherwise. */
    private function definition(string $id): mixed
    {
        return $this->definitions()[$id] ?? \DI\autowire($id);
    }

    /** @return array<string, mixed> bootstrap/container.php's definitions, by entry */
    private function definitions(): array
    {
        return self::$definitions ??= require $this->app()->basePath('bootstrap/container.php');
    }

    /** A table as the statements the app sends name it, quoted behind the tables' prefix: `"amo_orders"`. */
    protected static function sqlTable(string $table): string
    {
        return '"' . self::TABLE_PREFIX . $table . '"';
    }

    /** Deliver services as text: the QR card (which needs GD) is covered by its own suite. */
    protected function withoutQr(): void
    {
        $this->service(Settings::class)->set('bot.qr_enabled', false);
    }

    /**
     * Register the fake connector "fake" (FakePanelDriver, its clients FakeProvider) for this test, its state emptied;
     * gone with the test's own registry. Asked again in the same test, it changes nothing.
     */
    protected function fakePanel(): void
    {
        if ($this->fakePanel) {
            return;
        }
        FakeProvider::reset();
        $this->service(ProviderRegistry::class)->register(new FakePanelDriver());
        $this->fakePanel = true;
    }

    /**
     * The fake Telegram for this test: the transport of the Bot API and of bot:poll's long polls, with the main bot's
     * token FakeTelegram::TOKEN.
     */
    protected function telegram(): FakeTelegram
    {
        if ($this->telegram === null) {
            $this->app();
            $this->telegram = new FakeTelegram();
            foreach (self::TELEGRAM as $transport) {
                self::transport($transport)->setHandler($this->telegram);
            }
            $this->config(['telegram.token' => FakeTelegram::TOKEN]);
        }

        return $this->telegram;
    }

    /** The Bot API's calls sent through the outgoing client's transport, so the fake under it (outgoingFake()) answers them. */
    protected function telegramAsOutgoing(): void
    {
        self::transport('telegram.transport')->setHandler(self::transport('http.transport'));
    }

    /**
     * A picture's width, height and type off its header; null for bytes that are no picture.
     *
     * @return array{int, int, string}|null
     */
    protected static function imageOf(string $bytes): ?array
    {
        $size = $bytes === '' ? false : getimagesizefromstring($bytes);

        return $size === false ? null : [$size[0], $size[1], $size['mime']];
    }

    /**
     * A bot text's default wording, with `$values` filled in — a part's Html as its words, a name's PremiumText set apart
     * as the bot fills it in (PremiumText::inLine()).
     *
     * @param array<string, scalar|\Stringable> $values
     */
    protected static function text(BotText $text, array $values = []): string
    {
        return Messages::fill($text->spec()->default, array_map(static fn(mixed $value): string => $value instanceof PremiumText ? $value->inLine() : (string) $value, $values));
    }

    /** The fake panel (any outgoing HTTP: a panel, Resend) as the outgoing client's transport for this test. */
    protected function panelHttp(): FakePanel
    {
        return $this->outgoingFake(FakePanel::class);
    }

    /** Telegram's sign-in service (oauth.telegram.org) as the outgoing client's transport for this test. */
    protected function telegramLogin(): FakeTelegramLogin
    {
        return $this->outgoingFake(FakeTelegramLogin::class);
    }

    /** Google's sign-in service (its published keys) as the outgoing client's transport for this test. */
    protected function googleLogin(): FakeGoogleLogin
    {
        return $this->outgoingFake(FakeGoogleLogin::class);
    }

    /** Cloudflare Turnstile's siteverify as the outgoing client's transport for this test. */
    protected function turnstile(): FakeTurnstile
    {
        return $this->outgoingFake(FakeTurnstile::class);
    }

    /** CubePay's API as the outgoing client's transport for this test. */
    protected function cubePay(): FakeCubePay
    {
        return $this->outgoingFake(FakeCubePay::class);
    }

    /** Zarinpal's API (live and sandbox) as the outgoing client's transport for this test. */
    protected function zarinpal(): FakeZarinpal
    {
        return $this->outgoingFake(FakeZarinpal::class);
    }

    /** Zibal's IPG API (its gateway's merchant and its test account) as the outgoing client's transport for this test. */
    protected function zibal(): FakeZibal
    {
        return $this->outgoingFake(FakeZibal::class);
    }

    /** AtlasPay's API as the outgoing client's transport for this test. */
    protected function atlasPay(): FakeAtlasPay
    {
        return $this->outgoingFake(FakeAtlasPay::class);
    }

    /** AbanGateway's API as the outgoing client's transport for this test. */
    protected function aban(): FakeAban
    {
        return $this->outgoingFake(FakeAban::class);
    }

    /** AqayePardakht's API (live and sandbox) as the outgoing client's transport for this test. */
    protected function aqayePardakht(): FakeAqayePardakht
    {
        return $this->outgoingFake(FakeAqayePardakht::class);
    }

    /** BitPay.ir's API (live and its test service) as the outgoing client's transport for this test. */
    protected function bitPayIr(): FakeBitPayIr
    {
        return $this->outgoingFake(FakeBitPayIr::class);
    }

    /** NextPay's web service as the outgoing client's transport for this test. */
    protected function nextPay(): FakeNextPay
    {
        return $this->outgoingFake(FakeNextPay::class);
    }

    /** Variza's API as the outgoing client's transport for this test; its webhooks are the test's to send. */
    protected function variza(): FakeVariza
    {
        return $this->outgoingFake(FakeVariza::class);
    }

    /** Bluepal's API as the outgoing client's transport for this test. */
    protected function bluepal(): FakeBluepal
    {
        return $this->outgoingFake(FakeBluepal::class);
    }

    /** Rialit's API as the outgoing client's transport for this test; its webhooks are the test's to send. */
    protected function rialit(): FakeRialit
    {
        return $this->outgoingFake(FakeRialit::class);
    }

    /** Rikhtam's one address (rikhtam.com/api.php) as the outgoing client's transport for this test; what it sends the shop is the test's to send. */
    protected function rikhtam(): FakeRikhtam
    {
        return $this->outgoingFake(FakeRikhtam::class);
    }

    /** NOWPayments' API as the outgoing client's transport for this test; its notices (IPN) are the test's to send. */
    protected function nowPayments(): FakeNowPayments
    {
        return $this->outgoingFake(FakeNowPayments::class);
    }

    /** OxaPay's API as the outgoing client's transport for this test; its notices are the test's to send. */
    protected function oxaPay(): FakeOxaPay
    {
        return $this->outgoingFake(FakeOxaPay::class);
    }

    /** CoinPayments' API as the outgoing client's transport for this test; its notices are the test's to send. */
    protected function coinPayments(): FakeCoinPayments
    {
        return $this->outgoingFake(FakeCoinPayments::class);
    }

    /** Vandar's IPG API as the outgoing client's transport for this test. */
    protected function vandar(): FakeVandar
    {
        return $this->outgoingFake(FakeVandar::class);
    }

    /**
     * The fake `$class` (a Guzzle handler: FakePanel, FakeGitHub, a gateway's) as the outgoing client's transport for this
     * test, made — and put under the client — the first time the test asks for it; offline again in tearDown.
     *
     * @template T of callable-object
     * @param class-string<T> $class
     * @return T
     */
    protected function outgoingFake(string $class): object
    {
        $fake = $this->outgoing[$class] ?? null;
        if (!$fake instanceof $class) {
            // Boot first: the client is the app's, and this may be the process's first call.
            $this->app();
            $fake = new $class();
            $this->outgoing[$class] = $fake;
            self::transport('http.transport')->setHandler(fn(RequestInterface $request, array $options): PromiseInterface => $this->arrived($request, $fake($request, $options)));
        }

        return $fake;
    }

    /**
     * The outgoing fake does the next call to an address holding `$path`, and its answer is lost on the way: `$instead`
     * comes in its place — a proxy's page, an error after the work was done —, or nothing in time. A test that ends with
     * no such call made fails.
     */
    protected function answerLost(string $path, ?Response $instead = null): void
    {
        $this->lost = ['path' => $path, 'instead' => $instead];
    }

    /** What reaches the app of a fake's answer to `$request`: the answer, unless the test lost it (answerLost()). */
    private function arrived(RequestInterface $request, PromiseInterface $answer): PromiseInterface
    {
        if ($this->lost === null || !str_contains($request->getUri()->getPath(), $this->lost['path'])) {
            return $answer;
        }
        $instead = $this->lost['instead'];
        $this->lost = null;

        return $instead !== null
            ? new FulfilledPromise($instead)
            : new RejectedPromise(new NetworkTimeoutException("cURL error 28: Operation timed out after 1001 milliseconds with 0 bytes received (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for {$request->getUri()}", $request));
    }

    /**
     * SMS set up — config.php's SMS_DRIVER naming a driver, SMS_AGENTS as `$forAgents` says — around the tests' own
     * provider, which this returns with nothing sent yet.
     */
    protected function sms(bool $forAgents = false): RecordingSmsSender
    {
        $this->config(['sms.driver' => 'ippanel', 'sms.agents' => $forAgents]);
        $sender = self::$app?->container()->get('sms.sender');
        assert($sender instanceof RecordingSmsSender);
        $sender->reset();

        return $sender;
    }

    /**
     * Set the shop's email up for this test (a sender address; the transport is always the tests' mail server) and
     * return the server. Without it no email can go.
     */
    protected function mail(): RecordingMailTransport
    {
        $this->config(['mail.from_address' => self::MAIL_FROM]);

        return self::mailServer();
    }

    /**
     * Set configuration for this test (`telegram.webhook_secret`…); put back in tearDown.
     *
     * @param array<string, mixed> $values
     */
    protected function config(array $values): void
    {
        $config = $this->service(Config::class);
        foreach ($values as $key => $value) {
            if (!array_key_exists($key, $this->configured)) {
                $this->configured[$key] = $config->get($key);
            }
            $config->set($key, $value);
        }
    }

    /** What the app logs during this test, kept from here on: a handler to ask (hasWarningThatContains()…). */
    protected function logs(): TestHandler
    {
        if ($this->logs === null) {
            $this->logs = new TestHandler();
            $this->logger()->pushHandler($this->logs);
        }

        return $this->logs;
    }

    /**
     * The config.php the app reads and writes (the run's own), holding `$settings` alone.
     *
     * @param array<string, string|int|bool> $settings
     */
    protected function configFile(array $settings): ConfigFile
    {
        $file = $this->service(ConfigFile::class);
        Files::delete($file->path());
        $file->setMany($settings);

        return $file;
    }

    /**
     * The database driver `$key` with its probe answered by the test (the installer's and the settings' checks), and
     * offered by the installer or not whatever the driver says (null keeps it).
     */
    protected function probedDatabase(string $key, ?bool $installable = null): ProbedDriver
    {
        $probed = $this->app()->container()->get('database.drivers')->get($key);
        assert($probed instanceof ProbedDriver);
        $probed->installable = $installable;
        $this->probed[] = $probed;

        return $probed->answer();
    }

    /** The moment the shop's clock shows `$local` ("2026-10-10 22:30:00", in LocalTime's zone), in UTC, as the app keeps it. */
    protected static function shopTime(string $local): Carbon
    {
        return Carbon::parse($local, LocalTime::zone())->utc();
    }

    /** A folder of this test's own, gone with everything in it once the test is over. */
    protected function scratchDir(): string
    {
        // Boot first: the boot empties the run's folder once, and would take a folder made before it.
        $this->app();
        $dir = self::runDir() . '/' . bin2hex(random_bytes(6));
        mkdir($dir);

        return $dir;
    }

    /** Age everything in FileCache past its time. */
    protected function fileCacheExpired(): void
    {
        foreach (Files::in($this->app()->container()->get('files.cache')) as $file) {
            touch($file, time() - FileCache::KEEP_SECONDS - 1);
        }
    }

    /**
     * Run `$work` as at the end of a scheduler's turn (Budget): a task working through a queue stops before its next item.
     *
     * @param \Closure(): mixed $work
     */
    protected function withTheTurnOver(\Closure $work): void
    {
        $budget = $this->service(Budget::class);
        $budget->turn(0.0);
        try {
            $work();
        } finally {
            $budget->turn(null);
        }
    }

    private function logger(): Logger
    {
        $logger = $this->service(LoggerInterface::class);
        assert($logger instanceof Logger);

        return $logger;
    }

    /** The tests' mail server: the container's `mail.transport` from the boot on. */
    private static function mailServer(): RecordingMailTransport
    {
        $server = self::$app?->container()->get('mail.transport');
        assert($server instanceof RecordingMailTransport);

        return $server;
    }

    /** @return HandlerStack<callable(RequestInterface, array<array-key, mixed>): PromiseInterface> */
    private static function transport(string $id): HandlerStack
    {
        $transport = self::$app?->container()->get($id);
        assert($transport instanceof HandlerStack);

        return $transport;
    }

    /** No network in a test: a call no fake answers fails at once, as to an unreachable host. */
    private static function offline(RequestInterface $request): PromiseInterface
    {
        return new RejectedPromise(new ConnectException("No network in the tests: {$request->getMethod()} {$request->getUri()} (a test hands the app a fake: panelHttp(), telegram()).", $request));
    }

    private static function runDir(): string
    {
        if (self::$runDir === null) {
            self::$runDir = sys_get_temp_dir() . '/amobot-tests-' . getmypid() . '-' . bin2hex(random_bytes(3));
            mkdir(self::$runDir);
            register_shutdown_function(static function (string $dir): void {
                foreach ([$dir, $dir . '-routes'] as $folder) {
                    if (is_dir($folder)) {
                        self::empty($folder);
                        @rmdir($folder);
                    }
                }
                Files::delete($dir . '-php-errors.log');
            }, self::$runDir);
        }

        return self::$runDir;
    }

    /**
     * Everything in a folder — files, folders and what they hold — deleted; the folder stays. A link a test left goes as
     * a link, never followed: one to a folder reads as a folder only while that folder is still there — which of the two
     * comes first is the disk's order —, and is no folder to remove (but on Windows, where it goes as one).
     */
    private static function empty(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $folder = $entry->isDir() && (!$entry->isLink() || PHP_OS_FAMILY === 'Windows');
            $folder ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
    }
}
