<?php

declare(strict_types=1);

/*
 * PHP-DI definitions. Anything not listed here is autowired by type-hint.
 * Keep this file for services that need configuration or a factory.
 */

use App\Console\Commands\BotPollCommand;
use App\Core\Application;
use App\Core\Captcha\Drivers\Altcha;
use App\Core\Captcha\Drivers\Turnstile;
use App\Core\Captcha\Verifier;
use App\Core\Config\ConfigFile;
use App\Core\Config\Repository as Config;
use App\Core\Database\DatabaseManager;
use App\Core\Database\Drivers\MySqlDriver;
use App\Core\Database\Drivers\SqliteDriver;
use App\Core\Database\KeyedRequests;
use App\Core\Database\Schema;
use App\Core\Drivers\Registry;
use App\Core\Http\BasePath;
use App\Core\Http\CorsPolicy;
use App\Core\Http\LinkLocal;
use App\Core\Http\Middleware\InstalledMiddleware;
use App\Core\Http\RequestOrigin;
use App\Core\Http\RouteCache;
use App\Core\Installation;
use App\Core\Logging\LoggerFactory;
use App\Core\Mail\Drivers\Native;
use App\Core\Mail\Drivers\Resend;
use App\Core\Mail\Drivers\Smtp;
use App\Core\Mail\Mailer;
use App\Core\Mail\MailTransport;
use App\Core\Scheduling\BackgroundRun;
use App\Core\Scheduling\Budget;
use App\Core\Scheduling\CronScript;
use App\Core\Scheduling\HeldTime;
use App\Core\Scheduling\Intervals;
use App\Core\Scheduling\Outcomes;
use App\Core\Scheduling\Scheduler;
use App\Core\Scheduling\Shops;
use App\Core\Scheduling\ShopWorks;
use App\Core\Security\Encrypter;
use App\Core\Security\RateLimiter;
use App\Core\Session\Session;
use App\Core\Sms\Drivers\IpPanel;
use App\Core\Sms\Sms;
use App\Core\Sms\SmsSender;
use App\Core\Sms\SmsSenders;
use App\Core\Support\FileCache;
use App\Core\Support\Sleeper;
use App\Core\Support\SystemSleeper;
use App\Modules\Accounts\Oidc\Jwks;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Auth\PanelAuthMiddleware;
use App\Modules\Auth\Services\AgentAuth;
use App\Modules\Auth\Services\OwnerAuth;
use App\Modules\Auth\Services\RecoveryKey;
use App\Modules\Backups\Backups;
use App\Modules\Backups\Contracts\AgentTraffic;
use App\Modules\Bots\Scheduling\BotShops;
use App\Modules\Bots\ShopScopeMiddleware;
use App\Modules\Catalog\Services\CustomServiceSettings;
use App\Modules\Catalog\Services\PlanRepricer;
use App\Modules\Catalog\Services\PlanService;
use App\Modules\Discounts\Services\DiscountSettings;
use App\Modules\Discounts\Services\LoyaltyStandings;
use App\Modules\Imports\Imports;
use App\Modules\Imports\Migrators\Faoxima\FaoximaMigrator;
use App\Modules\Imports\Migrators\MirzaBot\MirzaBotMigrator;
use App\Modules\Imports\Sources\Stager;
use App\Modules\Installer\Services\InstallKey;
use App\Modules\Metering\Services\MeteringSettings;
use App\Modules\Metering\Services\UnpaidUsageCharges;
use App\Modules\Payments\Contracts\RefundedOrders;
use App\Modules\Payments\Drivers\Aban\AbanDriver;
use App\Modules\Payments\Drivers\AqayePardakht\AqayePardakhtDriver;
use App\Modules\Payments\Drivers\AtlasPay\AtlasPayDriver;
use App\Modules\Payments\Drivers\BitPayIr\BitPayIrDriver;
use App\Modules\Payments\Drivers\Bluepal\BluepalDriver;
use App\Modules\Payments\Drivers\Chain\Bsc\BscChainDriver;
use App\Modules\Payments\Drivers\Chain\Ton\TonChainDriver;
use App\Modules\Payments\Drivers\Chain\Tron\TronChainDriver;
use App\Modules\Payments\Drivers\CoinPayments\CoinPaymentsDriver;
use App\Modules\Payments\Drivers\CryptoPay\CryptoPayDriver;
use App\Modules\Payments\Drivers\CubePay\CubePayDriver;
use App\Modules\Payments\Drivers\Manual\ManualDriver;
use App\Modules\Payments\Drivers\NextPay\NextPayDriver;
use App\Modules\Payments\Drivers\NowPayments\NowPaymentsDriver;
use App\Modules\Payments\Drivers\Outside\OutsideDriver;
use App\Modules\Payments\Drivers\OxaPay\OxaPayDriver;
use App\Modules\Payments\Drivers\PayPing\PayPingDriver;
use App\Modules\Payments\Drivers\PayStar\PayStarDriver;
use App\Modules\Payments\Drivers\Rialit\RialitDriver;
use App\Modules\Payments\Drivers\Rikhtam\RikhtamDriver;
use App\Modules\Payments\Drivers\Stars\StarsDriver;
use App\Modules\Payments\Drivers\Vandar\VandarDriver;
use App\Modules\Payments\Drivers\Variza\VarizaDriver;
use App\Modules\Payments\Drivers\Wallet\WalletDriver;
use App\Modules\Payments\Drivers\Zarinpal\ZarinpalDriver;
use App\Modules\Payments\Drivers\Zibal\ZibalDriver;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentSettings;
use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Drivers\Eylandoo\EylandooDriver;
use App\Modules\Providers\Drivers\Fui\FuiDriver;
use App\Modules\Providers\Drivers\Guard\GuardDriver;
use App\Modules\Providers\Drivers\Hiddify\HiddifyDriver;
use App\Modules\Providers\Drivers\HmPanel\HmPanelDriver;
use App\Modules\Providers\Drivers\Ibsng\IbsngDriver;
use App\Modules\Providers\Drivers\Marzban\MarzbanDriver;
use App\Modules\Providers\Drivers\Marzneshin\MarzneshinDriver;
use App\Modules\Providers\Drivers\NxPanel\NxPanelDriver;
use App\Modules\Providers\Drivers\PasarGuard\PasarGuardDriver;
use App\Modules\Providers\Drivers\Rebecca\RebeccaDriver;
use App\Modules\Providers\Drivers\Remnawave\RemnawaveDriver;
use App\Modules\Providers\Drivers\Sui\SuiDriver;
use App\Modules\Providers\Drivers\ThreeXui\ThreeXuiDriver;
use App\Modules\Providers\Drivers\VpnUi\VpnUiDriver;
use App\Modules\Providers\Drivers\WgDashboard\WgDashboardDriver;
use App\Modules\Providers\Drivers\WgEasy\WgEasyDriver;
use App\Modules\Providers\Drivers\Wui\WuiDriver;
use App\Modules\Providers\Drivers\XPanel\XPanelDriver;
use App\Modules\Providers\Drivers\Zagros\ZagrosDriver;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\PanelTokens;
use App\Modules\Rates\Drivers\ManualSource;
use App\Modules\Rates\Drivers\NobitexSource;
use App\Modules\Rates\Drivers\SarfeSource;
use App\Modules\Rates\Drivers\TgjuSource;
use App\Modules\Rates\Drivers\WallexSource;
use App\Modules\Rates\Services\ExchangeRates;
use App\Modules\Rates\Services\RateSettings;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Referrals\Services\ReferralSettings;
use App\Modules\Rewards\Services\CashbackSettings;
use App\Modules\Rewards\Services\GiftCodeSettings;
use App\Modules\Rewards\Services\GiftPlans;
use App\Modules\Rewards\Services\LotterySettings;
use App\Modules\Rewards\Services\PrizePlans;
use App\Modules\Rewards\Services\WheelSettings;
use App\Modules\Settings\Services\BotSettingsScreen;
use App\Modules\Settings\Services\DatabaseSettings;
use App\Modules\Settings\Services\MailSettings;
use App\Modules\Settings\Services\PriceSettings;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Settings\Services\Settings;
use App\Modules\Settings\Services\SmsSettings;
use App\Modules\Store\Http\WebsiteCorsPolicy;
use App\Modules\Store\Services\MiniApps;
use App\Modules\Subscriptions\Services\ClientNameSettings;
use App\Modules\Subscriptions\Services\ExpiredServicesSettings;
use App\Modules\Subscriptions\Services\ExtrasSettings;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\RefundedDeliveries;
use App\Modules\Subscriptions\Services\RefundSettings;
use App\Modules\Subscriptions\Services\ReminderSettings;
use App\Modules\Subscriptions\Services\RenewalSettings;
use App\Modules\Subscriptions\Services\ServiceClaimSettings;
use App\Modules\Subscriptions\Services\ServiceTransferSettings;
use App\Modules\Subscriptions\Services\TestAccountSettings;
use App\Modules\Telegram\Admin\Door\BotAdminDoor;
use App\Modules\Telegram\Admin\Ui\AdminHandler;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\BotSettings;
use App\Modules\Telegram\Contracts\MiniAppAddress;
use App\Modules\Telegram\Emoji\PremiumEmojiStatus;
use App\Modules\Telegram\Handlers\TicketMessageHandler;
use App\Modules\Telegram\Polling\LongPolls;
use App\Modules\Telegram\Polling\Poller;
use App\Modules\Telegram\Qr\QrBackground;
use App\Modules\Telegram\Reports\ReportSettings;
use App\Modules\Telegram\Reports\TaskOutcomes;
use App\Modules\Telegram\Update\Dispatcher;
use App\Modules\Tutorials\Services\TutorialFiles;
use App\Modules\Updates\AppFolders;
use App\Modules\Updates\HeldRequests;
use App\Modules\Updates\Http\UpdatingMiddleware;
use App\Modules\Updates\Maintenance;
use App\Modules\Updates\ReleaseKey;
use App\Modules\Updates\Updater;
use App\Modules\Updates\Workspace;
use App\Modules\Users\Contracts\CustomerTiers;
use App\Modules\Users\Contracts\UnpaidUsage;
use App\Modules\Users\Enums\PictureFolder;
use App\Modules\Users\Services\CustomerPictures;
use App\Modules\Users\Services\WalletSettings;
use App\Modules\Users\Services\WalletTransferSettings;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\StreamFactory;
use Symfony\Component\Mailer\Transport\TransportInterface;

use function DI\autowire;
use function DI\factory;
use function DI\get;

/**
 * A client for outgoing calls over `$transport`: the configured timeout — a host that does not answer at all is given up
 * on early, one that answers slowly gets the whole of it — and failures left to the caller to read.
 */
$outgoing = static fn(Config $config, HandlerStack $transport): GuzzleClient => new GuzzleClient([
    'handler' => $transport,
    'timeout' => (float) $config->get('app.http_timeout', 30),
    'connect_timeout' => min(10.0, (float) $config->get('app.http_timeout', 30)),
    'http_errors' => false,
    'headers' => ['User-Agent' => Application::NAME . '/' . Application::VERSION],
]);

/** A transport that calls no link-local address, typed as one or led to by its name. */
$guarded = static function (HandlerStack $transport): HandlerStack {
    $transport->push(LinkLocal::guard(), 'link_local');

    return $transport;
};

return [
    // --- PSR-7 factories -------------------------------------------------------------------
    ResponseFactoryInterface::class => autowire(ResponseFactory::class),
    StreamFactoryInterface::class => autowire(StreamFactory::class),

    // --- HTTP --------------------------------------------------------------------------------
    // The URL prefix requests arrive under ("/shop", "" at the root), which Slim strips before routing.
    'http.base_path' => factory(fn(Config $config) => BasePath::detect(
        (string) $config->get('app.base_path', ''),
        (string) ($_SERVER['SCRIPT_NAME'] ?? ''),
        PHP_SAPI,
    )),
    // The proxies whose forwarding headers say who the browser is (TRUSTED_PROXIES).
    RequestOrigin::class => factory(fn(Config $config) => RequestOrigin::trusting((string) $config->get('app.trusted_proxies', ''))),
    // The installer's routes, open only until the shop is installed (the shop's routes: InstalledMiddleware itself).
    'installer.open' => autowire(InstalledMiddleware::class)->constructorParameter('installer', true),
    // Around every route: the shop held while its database is behind the app's files.
    'shop.updating' => autowire(UpdatingMiddleware::class)->constructorParameter('inside', BotAdminDoor::PATH),
    // Each panel's API behind its own session: the owner's (/api/admin) and the agents' (/api/agent).
    'panel.admin' => autowire(PanelAuthMiddleware::class)->constructorParameter('auth', get(OwnerAuth::class)),
    'panel.agent' => autowire(PanelAuthMiddleware::class)->constructorParameter('auth', get(AgentAuth::class)),
    // The owner's sections that are the shop's as a whole: across every bot's services, or in the main bot's shop.
    'shop.everywhere' => autowire(ShopScopeMiddleware::class)->constructorParameter('scope', ShopScopeMiddleware::EVERYWHERE),
    'shop.main' => autowire(ShopScopeMiddleware::class)->constructorParameter('scope', ShopScopeMiddleware::MAIN),
    // The router's table, kept between requests (RouteCache).
    'routes.cache' => factory(fn(Application $app) => $app->storagePath('cache/routes')),
    RouteCache::class => autowire()->constructorParameter('directory', get('routes.cache')),
    // Which pages on other origins may call the API from a browser: the shops' websites, each its own (CorsMiddleware).
    CorsPolicy::class => autowire(WebsiteCorsPolicy::class)->constructorParameter('basePath', get('http.base_path')),

    // --- Infrastructure --------------------------------------------------------------------
    LoggerInterface::class => factory(LoggerFactory::class),

    // Outgoing HTTP — the panels, the checks — and, apart, the Bot API's (and bot:poll's long polls', below): each sends
    // through a transport (a handler stack) of its own held here, the one place a test puts its fake (FakePanel,
    // FakeTelegram) — so nothing built around a client is built again. None reaches a link-local address (LinkLocal).
    'http.transport' => factory(static fn(): HandlerStack => $guarded(HandlerStack::create())),
    'telegram.transport' => factory(static fn(): HandlerStack => $guarded(HandlerStack::create())),
    ClientInterface::class => factory(static fn(Config $config, ContainerInterface $c): GuzzleClient => $outgoing($config, $c->get('http.transport'))),

    // The databases the shop can run on, by what DB_CONNECTION holds (Core\Database\Drivers): register additional drivers here.
    'database.drivers' => factory(static fn(ContainerInterface $c): Registry => new Registry([$c->get(MySqlDriver::class), $c->get(SqliteDriver::class)])),
    SqliteDriver::class => factory(fn(Application $app) => new SqliteDriver($app->basePath())),
    DatabaseManager::class => autowire()->constructorParameter('drivers', get('database.drivers'))->constructorParameter('lockPath', get('installation.lock')),
    DatabaseSettings::class => autowire()->constructorParameter('drivers', get('database.drivers')),

    Connection::class => factory(fn(Capsule $capsule) => $capsule->getConnection()),
    ConnectionInterface::class => get(Connection::class),

    Encrypter::class => factory(fn(Config $config) => Encrypter::fromKey((string) $config->get('app.key', ''))),

    // Session files go to storage/sessions unless config.php names another folder: every host keeps and cleans them alike.
    // Its cookie goes only to the app's own addresses: under the prefix requests arrive under (Session::cookiePath()).
    Session::class => factory(function (Config $config, Application $app, ContainerInterface $c) {
        $settings = (array) $config->get('session', []);
        if ((string) ($settings['save_path'] ?? '') === '') {
            $settings['save_path'] = $app->storagePath('sessions');
        }
        $settings['cookie'] = ['path' => Session::cookiePath((string) $c->get('http.base_path'))] + (array) ($settings['cookie'] ?? []);

        return new Session($settings);
    }),

    // A request's work taken for dead past the longest a change of a service leaves unsaid that it is alive.
    KeyedRequests::class => autowire()->constructorParameter('diedAfter', ProvisioningService::LONGEST_SILENCE),
    // Sign-in attempts, counted in files (shared hosting has no cache server).
    'throttle.path' => factory(fn(Application $app) => $app->storagePath('cache/throttle')),
    RateLimiter::class => autowire()->constructorParameter('directory', get('throttle.path')),
    // The turns asks about an online payment take (Payments\Services\OnlinePayments), a lock file each.
    'payments.turns' => factory(fn(Application $app) => $app->storagePath('cache/payment-turns')),
    OnlinePayments::class => autowire()->constructorParameter('turns', get('payments.turns')),
    // The turns a chat's updates to the shop's management take (Telegram\Admin\Ui\AdminHandler), a lock file a chat.
    'bot_admin.turns' => factory(fn(Application $app) => $app->storagePath('cache/bot-admin-turns')),
    AdminHandler::class => autowire()->constructorParameter('turns', get('bot_admin.turns')),
    // The turns a chat's messages in a support ticket take (Telegram\Handlers\TicketMessageHandler), 32 lock files.
    'tickets.turns' => factory(fn(Application $app) => $app->storagePath('cache/ticket-turns')),
    TicketMessageHandler::class => autowire()->constructorParameter('turns', get('tickets.turns')),
    // What another service hands over and would hand over again unchanged — a picture Telegram keeps — kept a short while.
    'files.cache' => factory(fn(Application $app) => $app->storagePath('cache/files')),
    FileCache::class => autowire()->constructorParameter('directory', get('files.cache')),
    // The OpenID providers' signing keys a website's sign-in is checked with, kept a while rather than read every time.
    'jwks.path' => factory(fn(Application $app) => $app->storagePath('cache/jwks')),
    Jwks::class => autowire()->constructorParameter('directory', get('jwks.path')),
    // The captchas a website may ask of its forms (Core\Captcha\Drivers): register additional drivers here.
    'captcha.drivers' => factory(static fn(ContainerInterface $c): Registry => new Registry([$c->get(Turnstile::class), $c->get(Altcha::class)])),
    Verifier::class => autowire()->constructorParameter('drivers', get('captcha.drivers')),

    // The ways the shop's email goes out, by what MAIL_TRANSPORT holds (Core\Mail\Drivers): register additional drivers here.
    'mail.drivers' => factory(static fn(ContainerInterface $c): Registry => new Registry([$c->get(Smtp::class), $c->get(Native::class), $c->get(Resend::class)])),
    // How it goes out now (config.php's MAIL_*; null: none) — the one place a test puts its fake (RecordingMailTransport),
    // so the Mailer built around it is never built again.
    'mail.transport' => factory(static fn(Config $config, ContainerInterface $c, LoggerInterface $logger): ?TransportInterface => MailTransport::fromConfig($config, $c->get('mail.drivers'), $logger)),
    Mailer::class => autowire()->constructorParameter('transport', get('mail.transport'))->constructorParameter('drivers', get('mail.drivers')),
    MailSettings::class => autowire()->constructorParameter('drivers', get('mail.drivers')),

    // The ways one-time codes go out by SMS, by what SMS_DRIVER holds (Core\Sms\Drivers): register additional drivers here.
    'sms.drivers' => factory(static fn(ContainerInterface $c): Registry => new Registry([$c->get(IpPanel::class)])),
    // How they go out now (config.php's SMS_*; null: none) — the one place a test puts its fake (RecordingSmsSender), as
    // `mail.transport` is for email, so the Sms built around it is never built again.
    'sms.sender' => factory(static fn(Config $config, ContainerInterface $c, LoggerInterface $logger): ?SmsSender => SmsSenders::fromConfig($config, $c->get('sms.drivers'), $logger)),
    Sms::class => autowire()->constructorParameter('sender', get('sms.sender')),
    SmsSettings::class => autowire()->constructorParameter('drivers', get('sms.drivers')),

    Sleeper::class => autowire(SystemSleeper::class),

    // The lock the installer writes once the shop is set up.
    'installation.lock' => factory(fn(Application $app) => $app->storagePath('installed.lock')),
    // How long an update last held the shop, and what its gateways sent meanwhile (public/index.php writes both there too).
    'held.time' => factory(fn(Application $app) => $app->basePath(HeldTime::FILE)),
    HeldTime::class => autowire()->constructorParameter('path', get('held.time')),
    'held.requests' => factory(fn(Application $app) => $app->basePath(HeldRequests::FOLDER)),
    HeldRequests::class => autowire()->constructorParameter('folder', get('held.requests')),
    Installation::class => autowire()->constructorParameter('lockPath', get('installation.lock')),
    // The web installer's one-time key, read off the host's files by whoever installs the shop.
    'install.key' => factory(fn(Application $app) => $app->storagePath('install-key.txt')),
    InstallKey::class => autowire()->constructorParameter('path', get('install.key')),
    // The key that sets the panel's login again when it is lost (LoginRecovery), read off the host's files the same way.
    'recovery.key' => factory(fn(Application $app) => $app->storagePath('recovery-key.txt')),
    RecoveryKey::class => autowire()->constructorParameter('path', get('recovery.key')),

    // The shop's tables, on the database DB_CONNECTION names: a fresh install's as database/schema.php has them, an
    // installed shop's brought along by the upgrades every release that changes them ships (Upgrades).
    Schema::class => factory(fn(Connection $db, DatabaseManager $database, Application $app) => new Schema($db, $database->driver(), require $app->databasePath('schema.php'))),

    // The owner's one-press update (Modules\Updates): its folder, the flag that holds the shop while an update installs
    // (public/index.php reads it there), the key releases are signed with, and the app's own folder it swaps.
    'updates.path' => factory(fn(Application $app) => $app->storagePath('updates')),
    'updates.flag' => factory(fn(Application $app) => $app->basePath(Maintenance::FLAG)),
    'updates.app' => factory(fn(Application $app) => $app->basePath()),
    'release.key' => factory(fn(Application $app) => $app->basePath('resources/release-key.pub')),
    // One install, restore or import at a time (Core\Scheduling\ShopWorks): their locks, and the scheduler's own, which an
    // install and a restore hold so no scheduled run starts meanwhile.
    'schedule.lock' => factory(fn(ContainerInterface $c) => $c->get('schedule.state') . '.lock'),
    'shop.works' => factory(fn(Application $app) => $app->storagePath('cache/works')),
    ShopWorks::class => autowire()->constructorParameter('folder', get('shop.works'))->constructorParameter('schedulerLock', get('schedule.lock')),
    Workspace::class => autowire()->constructorParameter('folder', get('updates.path')),
    Maintenance::class => autowire()->constructorParameter('flag', get('updates.flag')),
    ReleaseKey::class => autowire()->constructorParameter('path', get('release.key')),
    AppFolders::class => factory(fn(ContainerInterface $c, Workspace $workspace) => new AppFolders($c->get('updates.app'), $workspace->previous())),
    Updater::class => autowire()
        ->constructorParameter('app', get('updates.app'))
        ->constructorParameter('routes', get('routes.cache')),

    // A refund takes back what its order gave a service: the services' side of it (Payments names no service).
    RefundedOrders::class => autowire(RefundedDeliveries::class),
    // The users table's loyalty tiers: the discounts' side of them (Users names no discount).
    CustomerTiers::class => autowire(LoyaltyStandings::class),
    // What a customer's metered services used, charged before money leaves their wallet: the meter's side of it (Users and
    // Payments name no meter).
    UnpaidUsage::class => autowire(UnpaidUsageCharges::class),
    // What gives a plan free as a prize or a gift, asked before its kind changes: the referral program's and the rewards'
    // side of it (Catalog names neither).
    PlanService::class => autowire()->constructorParameter('givers', [get(ReferralSettings::class), get(PrizePlans::class), get(GiftPlans::class)]),
    // The bot's buttons open the mini app the Store module keeps; the logos the panels upload for it, each shop's its own.
    'miniapp.logos' => factory(fn(Application $app) => $app->storagePath('uploads/logos')),
    MiniApps::class => autowire()->constructorParameter('logos', get('miniapp.logos')),
    MiniAppAddress::class => get(MiniApps::class),
    // The backups: one made to download, uploads waiting to be restored, the states kept from before a restore.
    'backups.path' => factory(fn(Application $app) => $app->storagePath('backups')),
    Backups::class => autowire()->constructorParameter('folder', get('backups.path')),
    // What a shop's restore draws from the agent's traffic: Agency's side of it (Backups names no agency).
    AgentTraffic::class => get(TrafficPool::class),
    // «انتقال از ربات دیگر»: each import's uploaded backup file and what is unpacked of it, and its step's lock.
    'imports.path' => factory(fn(Application $app) => $app->storagePath('imports')),
    Stager::class => autowire()->constructorParameter('folder', get('imports.path')),
    Imports::class => autowire()->constructorParameter('migrators', get('import.migrators'))->constructorParameter('folder', get('imports.path')),

    // Where the scheduler remembers when each task last ran; the shops it goes round are the bots'.
    'schedule.state' => factory(fn(Application $app) => $app->storagePath('cache/schedule.json')),
    Shops::class => autowire(BotShops::class),
    // How often each task runs: the owner's «زمان‌بندی کارها», kept with the main shop (the schedule's minutes the defaults).
    Intervals::class => get(ScheduleSettings::class),
    // A task that breaks, told to the main bot's report group once.
    Outcomes::class => get(TaskOutcomes::class),
    Scheduler::class => factory(function (Application $app, ContainerInterface $c, Shops $shops, Budget $budget, LoggerInterface $logger) {
        $scheduler = new Scheduler($c, $shops, $budget, $logger, $c->get('schedule.state'), $c->get(Intervals::class), $c->get(Installation::class), $c->get(HeldTime::class), $c->get(Outcomes::class));
        $register = require $app->basePath('bootstrap/schedule.php');
        $register($scheduler);

        return $scheduler;
    }),

    // --- Domain registries: register additional drivers here ---------------------------------
    // The panel connectors, by what servers.driver holds (Providers\Drivers) — and, on them, the client of each
    // server's panel, kept a while (ProviderRegistry).
    'panel.drivers' => factory(static fn(ContainerInterface $c): Registry => new Registry([$c->get(ThreeXuiDriver::class), $c->get(PasarGuardDriver::class), $c->get(HmPanelDriver::class), $c->get(MarzbanDriver::class), $c->get(RebeccaDriver::class), $c->get(RemnawaveDriver::class), $c->get(NxPanelDriver::class), $c->get(HiddifyDriver::class), $c->get(SuiDriver::class), $c->get(GuardDriver::class), $c->get(ZagrosDriver::class), $c->get(FuiDriver::class), $c->get(WuiDriver::class), $c->get(VpnUiDriver::class), $c->get(MarzneshinDriver::class), $c->get(EylandooDriver::class), $c->get(WgDashboardDriver::class), $c->get(WgEasyDriver::class), $c->get(XPanelDriver::class), $c->get(IbsngDriver::class), $c->get(CustomDriver::class)])),
    // What a panel's sign-in gives, kept encrypted across requests (PanelTokens: Marzban's, Zagros's and Marzneshin's
    // bearer tokens, Guard's API keys or tokens, VPN-UI's session cookie, and «پنل سفارشی»'s tokens or session cookies),
    // and what else a panel tells that outlives a request.
    'panel.tokens' => factory(fn(Application $app) => $app->storagePath('cache/panel-tokens')),
    PanelTokens::class => autowire()->constructorParameter('directory', get('panel.tokens')),
    // Hiddify keeps the user path its panel tells for the links beside them (Drivers\Hiddify\HiddifyPaths).
    HiddifyDriver::class => autowire()->constructorParameter('pathsFolder', get('panel.tokens')),
    ProviderRegistry::class => factory(static function (PanelHttp $http, ContainerInterface $c): ProviderRegistry {
        $registry = new ProviderRegistry($http);
        foreach ($c->get('panel.drivers')->all() as $driver) {
            $registry->register($driver);
        }

        return $registry;
    }),

    // The ways the shop takes money, by what payment_methods.driver holds (Payments\Drivers).
    'payment.drivers' => factory(static fn(ContainerInterface $c): Registry => new Registry([
        $c->get(WalletDriver::class),
        $c->get(OutsideDriver::class),
        $c->get(ManualDriver::class),
        $c->get(CubePayDriver::class),
        $c->get(ZarinpalDriver::class),
        $c->get(AtlasPayDriver::class),
        $c->get(AbanDriver::class),
        $c->get(AqayePardakhtDriver::class),
        $c->get(VarizaDriver::class),
        $c->get(BluepalDriver::class),
        $c->get(RialitDriver::class),
        $c->get(RikhtamDriver::class),
        $c->get(NowPaymentsDriver::class),
        $c->get(NextPayDriver::class),
        $c->get(VandarDriver::class),
        $c->get(PayPingDriver::class),
        $c->get(BitPayIrDriver::class),
        $c->get(ZibalDriver::class),
        $c->get(CryptoPayDriver::class),
        $c->get(PayStarDriver::class),
        $c->get(OxaPayDriver::class),
        $c->get(CoinPaymentsDriver::class),
        $c->get(StarsDriver::class),
        $c->get(TronChainDriver::class),
        $c->get(BscChainDriver::class),
        $c->get(TonChainDriver::class),
    ])),
    // Its rate is the shop's dollar's: the exchange rates are made of the scheduler, whose reports are made of the gateways.
    StarsDriver::class => autowire()->constructorParameter('rates', factory(static fn(ContainerInterface $c): \Closure => static fn(): ExchangeRates => $c->get(ExchangeRates::class))),
    GatewayRegistry::class => autowire()->constructorParameter('drivers', get('payment.drivers')),
    // Where «نرخ ارز» reads the exchange rates from, by what a currency's chain of sources names (Rates\Drivers); what is
    // told when a currency's prices may come to other Toman (Rates\Contracts\PricingRateListener): register them here;
    // and the lock one reading of the rates at a time holds (RateUpdater).
    'rates.drivers' => factory(static fn(ContainerInterface $c): Registry => new Registry([$c->get(WallexSource::class), $c->get(NobitexSource::class), $c->get(TgjuSource::class), $c->get(SarfeSource::class), $c->get(ManualSource::class)])),
    'rates.listeners' => factory(static fn(ContainerInterface $c): array => [$c->get(PlanRepricer::class)]),
    'rates.lock' => factory(fn(Application $app) => $app->storagePath('cache/rates.lock')),
    RateSettings::class => autowire()->constructorParameter('sources', get('rates.drivers')),
    RateUpdater::class => autowire()
        ->constructorParameter('sources', get('rates.drivers'))
        ->constructorParameter('listeners', get('rates.listeners'))
        ->constructorParameter('lock', get('rates.lock')),
    // The other bots an import reads, by what imports.migrator holds (Imports\Migrators).
    'import.migrators' => factory(static fn(ContainerInterface $c): Registry => new Registry([$c->get(FaoximaMigrator::class), $c->get(MirzaBotMigrator::class)])),
    // The pictures the shop is sent, each kind in a folder of its own (Users\Enums\PictureFolder): the receipts customers
    // upload from the shops' websites, the support tickets' — one sent in the bot stays Telegram's file.
    'receipts.path' => factory(fn(Application $app) => $app->storagePath('uploads/receipts')),
    'tickets.path' => factory(fn(Application $app) => $app->storagePath('uploads/tickets')),
    CustomerPictures::class => factory(static fn(BotApi $api, LoggerInterface $logger, RateLimiter $limiter, FileCache $fetched, ContainerInterface $c): CustomerPictures => new CustomerPictures($api, [
        PictureFolder::Receipts->value => $c->get('receipts.path'),
        PictureFolder::Tickets->value => $c->get('tickets.path'),
    ], $logger, CustomerPictures::ROOM, $limiter, $fetched)),
    // «آموزش»'s files — the pictures, videos and files of the shops' guides —, each shop in a sub-folder of its own.
    'tutorials.path' => factory(fn(Application $app) => $app->storagePath('uploads/tutorials')),
    TutorialFiles::class => autowire()->constructorParameter('folder', get('tutorials.path')),

    // The bot settings screen's groups, each module's own declaration: register another module's here.
    BotSettingsScreen::class => factory(fn(Settings $settings, ContainerInterface $c) => new BotSettingsScreen($settings, [
        $c->get(BotSettings::class),
        $c->get(WalletSettings::class),
        $c->get(RefundSettings::class),
        $c->get(WalletTransferSettings::class),
        $c->get(PaymentSettings::class),
        $c->get(RenewalSettings::class),
        $c->get(ExtrasSettings::class),
        $c->get(ReminderSettings::class),
        $c->get(ExpiredServicesSettings::class),
        $c->get(TestAccountSettings::class),
        $c->get(ServiceClaimSettings::class),
        $c->get(ServiceTransferSettings::class),
        $c->get(ClientNameSettings::class),
        $c->get(CustomServiceSettings::class),
        $c->get(MeteringSettings::class),
        $c->get(ReferralSettings::class),
        $c->get(ReportSettings::class),
        $c->get(DiscountSettings::class),
        $c->get(GiftCodeSettings::class),
        $c->get(WheelSettings::class),
        $c->get(CashbackSettings::class),
        $c->get(LotterySettings::class),
        $c->get(PriceSettings::class),
    ])),

    // The shop's configuration: config.php beside the app, as WordPress keeps wp-config.php — written by the
    // installer, the owner's settings screen and their login, one writer at a time (its lock).
    'config.file' => factory(fn(Application $app) => $app->configFile()),
    'config.lock' => factory(fn(Application $app) => $app->storagePath('cache/config.lock')),
    ConfigFile::class => autowire()->constructorParameter('path', get('config.file'))->constructorParameter('lock', get('config.lock')),

    // --- Telegram ----------------------------------------------------------------------------
    BotApi::class => factory(static fn(Config $config, Sleeper $sleeper, PremiumEmojiStatus $premiumEmoji, ContainerInterface $c): BotApi => BotApi::fromConfig(
        $outgoing($config, $c->get('telegram.transport')),
        $config,
        $sleeper,
        $premiumEmoji,
    )),

    // The QR backgrounds the admins upload, each bot's its own.
    'qr.backgrounds' => factory(fn(Application $app) => $app->storagePath('uploads/qr')),
    QrBackground::class => autowire()->constructorParameter('dir', get('qr.backgrounds')),

    Dispatcher::class => factory(function (ContainerInterface $c, Application $app) {
        $dispatcher = $c->get('telegram.dispatcher.base');
        $register = require $app->basePath('routes/bot.php');
        $register($dispatcher);

        return $dispatcher;
    }),
    'telegram.dispatcher.base' => autowire(Dispatcher::class),

    // bot:poll's long polls, over a curl multi handle of their own (LongPolls), and the file only one poller holds.
    'telegram.polling.curl' => factory(static fn(): CurlMultiHandler => new CurlMultiHandler(['select_timeout' => 1])),
    'telegram.polling' => factory(static fn(ContainerInterface $c): HandlerStack => $guarded(HandlerStack::create($c->get('telegram.polling.curl')))),
    LongPolls::class => autowire()->constructorParameter('transport', get('telegram.polling'))->constructorParameter('curl', get('telegram.polling.curl')),
    'poller.lock' => factory(fn(Application $app) => $app->storagePath('cache/bot-poll.lock')),
    BotPollCommand::class => autowire()->constructorParameter('lock', get('poller.lock')),
    // The cron job of a host that takes PHP scripts alone: this PHP's command line and the app's bin/cron.php.
    CronScript::class => factory(fn(Application $app) => new CronScript($app->basePath())),
    // The poller's scheduler runs, each in a process of its own (`schedule:run`); none where PHP starts no process.
    'schedule.background' => factory(fn(Application $app) => BackgroundRun::available() ? new BackgroundRun([PHP_BINARY, $app->basePath('bin/console'), 'schedule:run']) : null),
    Poller::class => autowire()->constructorParameter('background', get('schedule.background'))->constructorParameter('files', get('updates.app')),
];
