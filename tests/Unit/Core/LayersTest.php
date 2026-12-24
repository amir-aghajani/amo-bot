<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;

/**
 * Core and Support name no module: what they need of one is an interface of theirs the module implements (the
 * scheduler's Shops is the Bots module's BotShops), so the domain can change without the ground under it moving. And a
 * module that another leans on does not lean back: the website's API (Store) calls the customer's account (Accounts),
 * whose sign-ins ask what they need of the website through an interface of their own (Accounts\Contracts\SignInSite,
 * the Store module's Website implementing it). Between the modules, what each names is a map (MODULES): a new
 * dependency is an edit of it, never an accident.
 */
final class LayersTest extends TestCase
{
    /**
     * The modules each module names (App\Modules\<Module>\…), exactly as the tree stands: a new dependency is added here
     * on purpose, and one the code gives up is removed, so the map says no more than the code does. The doors to the
     * whole shop — the panels' API (Admin), the website's (Store), the bot and its report group (Telegram) — name most of
     * it. Telegram is also where the report group is told what happened (Telegram\Reports\ShopReports) and Telegram is
     * spoken to (Telegram\Api), so a module whose news the group hears, or that calls Telegram itself, names it. An edge
     * that is more than a plain use of the other module's rows or services says why.
     */
    private const MODULES = [
        // A merge offer counts the other account's services (Subscriptions); its housekeeping keeps the notices as long as the
        // owner's «زمان‌بندی کارها» says (Settings).
        'Accounts' => ['Auth', 'Bots', 'Notifications', 'Settings', 'Subscriptions', 'Telegram', 'Users'],
        'Admin' => ['Accounts', 'Agency', 'Auth', 'Backups', 'Bots', 'Catalog', 'Discounts', 'Imports', 'Metering', 'Orders', 'Payments', 'Providers', 'Rates', 'Referrals', 'Reviews', 'Rewards', 'Settings', 'Store', 'Subscriptions', 'Support', 'Telegram', 'Users'],
        // An agent's shop opens with a wallet of its own (Payments' built-in method) and the default «آموزش» (Tutorials); an
        // order's traffic, drawn from the agent's pool (Orders), as is what a restore of the shop's backup removes used
        // (Backups' AgentTraffic, which the pool implements).
        'Agency' => ['Auth', 'Backups', 'Bots', 'Notifications', 'Orders', 'Payments', 'Settings', 'Subscriptions', 'Telegram', 'Tutorials', 'Users'],
        // An actor may be a customer — one of the shop's admins —, named by who reads the decision (Users). A new panel login
        // lets go of every Telegram account linked as the owner, as it ends every other session (Telegram's OwnerLinks).
        'Auth' => ['Bots', 'Telegram', 'Users'],
        // A backup is of a shop (Bots) or of the whole installation, as the panel's principal works in it (Auth); it goes to
        // the shop's report group (Telegram), when it went kept with the shop's settings (Settings). The guides' files are
        // in none: a restore puts aside the ones no restored row names, and the daily backup run deletes them once no kept
        // state can name them (Tutorials).
        'Backups' => ['Auth', 'Bots', 'Settings', 'Telegram', 'Tutorials'],
        // A bot's agent, its traffic — and whether it pays for a sale, in Agency's TrafficShortException's words and the bot's
        // for traffic (Bot::trafficRefusal(), Telegram's Messages) — and what it sold (Bot::stats()); a token's bot id
        // (Telegram's BotToken).
        'Bots' => ['Agency', 'Orders', 'Subscriptions', 'Telegram', 'Users'],
        // A plan sold or in use is not deleted: its orders and services counted (Orders, Subscriptions); its button in the
        // bot's plan list is drawn in one of the bot's colours (Telegram's KeyboardLayout::STYLES); the custom builder's
        // price list is a bot setting (Settings). A price written in another currency than Toman comes to Toman at that
        // currency's pricing rate, kept so as the rate moves, and sells only while it is usable (Rates). A usage plan is
        // offered while its shop sells them («پرداخت به ازای مصرف», Metering's settings).
        'Catalog' => ['Bots', 'Metering', 'Orders', 'Providers', 'Rates', 'Settings', 'Subscriptions', 'Telegram'],
        // A customer's loyalty tier is by what they spent: their orders (Orders). A code holds for the plans and the servers
        // named (Catalog, Providers), for a customer who bought nothing (Orders), its uses its orders; its hold is a bot
        // setting (Settings); a customer's own discount is set under whoever set it (Auth's Actor).
        'Discounts' => ['Auth', 'Bots', 'Catalog', 'Orders', 'Providers', 'Settings', 'Users'],
        // Another bot's data brought into the main shop: what it writes is each module's own rows, through each module's
        // services — customers and their wallets (Users), servers and their clients, only read (Providers), plans
        // (Catalog), services adopted as a claimed one is (Subscriptions), codes (Discounts, Rewards), a code's order
        // types (Orders), cards of the card-to-card method (Payments), required channels, which Telegram is asked about
        // (Telegram); a referral it brings is marked as decided, so no start gift is paid for it (Referrals); a backup file too
        // large is refused in the backups' words of the host's limit (Backups). Who started an import is read as its reader
        // sees them (Auth's Reviewers); an account linked as the owner keeps its standing (Telegram's OwnerLinks). Its
        // payment methods, their rules and cashback (Payments, Rewards), settings through each card's own form (Settings),
        // guides (Tutorials), tickets kept as history (Support) and premium emoji (Telegram's EmojiMap) are theirs too. A
        // list's prices kept in another currency than they come in are named with both currencies (Rates' Currency).
        'Imports' => ['Auth', 'Backups', 'Bots', 'Catalog', 'Discounts', 'Orders', 'Payments', 'Providers', 'Rates', 'Referrals', 'Rewards', 'Settings', 'Subscriptions', 'Support', 'Telegram', 'Tutorials', 'Users'],
        'Installer' => ['Auth', 'Settings', 'Telegram'],
        // «پرداخت به ازای مصرف»: a service's wallet charges (Subscriptions, Users), each its shop's (Bots), on its server
        // (Providers), gathered into its customer's month's order (Orders); its rules are a bot settings group (Settings).
        // That order is paid by the wallet row as it is (Payments' recordUsage()) and earns what a wallet-paid purchase
        // earns (Rewards' OrderRewards); the customer is told their wallet runs low, and of the switch (Notifications). In an
        // agent's shop the agent's traffic gives the bytes charged (Agency's TrafficPool); a charge's wallet line names
        // them as the bot words traffic (Telegram's Messages). A referral's first month of usage brings their referrer's
        // gifts, as a wallet-paid purchase does (Referrals).
        'Metering' => ['Agency', 'Bots', 'Notifications', 'Orders', 'Payments', 'Providers', 'Referrals', 'Rewards', 'Settings', 'Subscriptions', 'Telegram', 'Users'],
        // A loyalty tier reached is announced with its name and perks (Discounts' LoyaltyTier); a refund says the cashback it took
        // back (Rewards' Cashback). A notice whose customer's account was merged into another meanwhile goes to the one that
        // stays (Accounts' AccountMerge).
        'Notifications' => ['Accounts', 'Bots', 'Discounts', 'Orders', 'Payments', 'Referrals', 'Rewards', 'Settings', 'Subscriptions', 'Support', 'Telegram', 'Users'],
        // What a customer pays is their price less the discounts (Discounts), an order made with a code taking one of its uses;
        // a delivered order earns its customer their cashback and the loyalty tier it reached, after its commit (Rewards); an
        // unpaid one is dropped after the owner's minutes («زمان‌بندی کارها», Settings); a paid renewal not delivered (a
        // renewal ahead its checkout did not show) is no sale: the referral commission it earned comes back (Referrals). A
        // price written exactly in other currencies is kept with the order at each currency's scale (Rates' Currency). A
        // «پرداخت به ازای مصرف» plan is not bought while one of the customer's usage services is off for their wallet, as
        // the meter says it (Metering).
        'Orders' => ['Agency', 'Auth', 'Bots', 'Catalog', 'Discounts', 'Metering', 'Notifications', 'Payments', 'Providers', 'Rates', 'Referrals', 'Rewards', 'Settings', 'Subscriptions', 'Telegram', 'Users'],
        // A refund takes an agent's traffic back (Agency), and the cashback the order earned out of what it gives (Rewards);
        // money that came in earns a referrer (Referrals). A checkout may meet a code whose last use went to someone else in
        // the same moment (Discounts' refusal, which it lets through to its door). A method in another currency than Toman
        // asks each order in it at the shop's rate (without the markup), and is offered only while it is usable (Rates).
        'Payments' => ['Agency', 'Auth', 'Bots', 'Discounts', 'Notifications', 'Orders', 'Rates', 'Referrals', 'Rewards', 'Settings', 'Telegram', 'Users'],
        // A server with services is not deleted (Subscriptions); a panel down or up is the report group's news (Telegram).
        'Providers' => ['Bots', 'Subscriptions', 'Telegram'],
        // «نرخ ارز»: one set of rates for the whole installation, kept with the main shop's settings (Bots, Settings); a rate
        // too old, held or waiting for the owner, and a source down, are the report group's news (Telegram).
        'Rates' => ['Bots', 'Settings', 'Telegram'],
        // A renewal earns at a rate of its own and a referral's first purchase is one of their orders (Orders); the start
        // gift and the plan reward are given as every gift is (Rewards: the plan a Catalog's) and told (Notifications); an
        // alert on referrals that look made up goes to the report group (Telegram), and no admin clears one on themselves
        // (Auth's Actor).
        'Referrals' => ['Auth', 'Bots', 'Catalog', 'Notifications', 'Orders', 'Payments', 'Rewards', 'Settings', 'Telegram', 'Users'],
        'Reviews' => ['Auth', 'Bots', 'Telegram', 'Users'],
        // A prize or a gift is a wallet's line, a service's grant (in an agent's shop out of their pool: Agency) or a
        // plan's service given free — an order the shop's wallet settles (Orders, Payments), sent as any order is
        // (Notifications), worded as the bot words traffic (Telegram's Messages). A gift code, a wheel's slice and spin are
        // each shop's own rows (Bots), the wheel and the codes switched in its bot settings (Settings); a prize a panel
        // failed to give is said in a word (Providers' ProviderErrorPresenter). Cashback adds the customer's loyalty tier's
        // percent, and the nightly draw's entries are what customers spent on (Discounts' Loyalty). The task that gives the
        // gifts a dead process left gives a referral reward's too (Referrals).
        'Rewards' => ['Agency', 'Auth', 'Bots', 'Catalog', 'Discounts', 'Metering', 'Notifications', 'Orders', 'Payments', 'Providers', 'Referrals', 'Settings', 'Subscriptions', 'Telegram', 'Users'],
        // Each bot's own rows (Bots' CurrentBot); the owner's «تنظیمات پنل» checks the main bot's token (Telegram's BotToken),
        // and asks the owner's password (Auth's AdminAccount) before every bot's token goes to another Bot API address.
        'Settings' => ['Auth', 'Bots', 'Telegram'],
        // The prices it words for customers are in the shop's web style («نمایش قیمت», Settings' PriceDisplay).
        'Store' => ['Accounts', 'Auth', 'Bots', 'Catalog', 'Discounts', 'Metering', 'Notifications', 'Orders', 'Payments', 'Providers', 'Referrals', 'Reviews', 'Rewards', 'Settings', 'Subscriptions', 'Support', 'Telegram', 'Tutorials', 'Users'],
        // Traffic given in an agent's shop is the agent's (Agency); «تمدید خودکار» pays from the wallet, and a refund
        // takes back what its order gave a service through Payments' RefundedOrders, which RefundedDeliveries
        // implements (Payments). A prorated refund on a delete counts what each order paid less the cashback it earned
        // and kept (Rewards' Cashback rows). An extras list written in another currency than Toman sells at its pricing
        // rate (Rates). A service its customer deletes is theirs still when their account is merged into another meanwhile
        // (Accounts' AccountMerge).
        'Subscriptions' => ['Accounts', 'Agency', 'Auth', 'Bots', 'Catalog', 'Metering', 'Notifications', 'Orders', 'Payments', 'Providers', 'Rates', 'Rewards', 'Settings', 'Telegram', 'Users'],
        // A closed ticket's pictures are kept as long as the owner's «زمان‌بندی کارها» says (Settings).
        'Support' => ['Auth', 'Bots', 'Notifications', 'Settings', 'Subscriptions', 'Telegram', 'Users'],
        // A customer's card in the report group shows their website sign-in and its devices (Accounts). «📚 آموزش» shows the
        // shop's devices and sends its guides (Tutorials). A newcomer through the imported bot's own link (`/start <Telegram
        // id>`) is the referral of the customer an import brought under that id (Imports' ImportedReferrers). A rate's alert names
        // its currency (Rates' Currency). The daily report says the day's usage charges (Metering).
        'Telegram' => ['Accounts', 'Agency', 'Auth', 'Bots', 'Catalog', 'Discounts', 'Imports', 'Metering', 'Notifications', 'Orders', 'Payments', 'Providers', 'Rates', 'Referrals', 'Reviews', 'Rewards', 'Settings', 'Subscriptions', 'Support', 'Tutorials', 'Users'],
        // «آموزش»: each shop's own devices, guides and their media (Bots' BelongsToBot); their words are Telegram HTML as the
        // bot texts take it, and a guide is sent in the bot, its files kept by their Telegram file ids (Telegram).
        'Tutorials' => ['Bots', 'Telegram'],
        // The newest release read last is the installation's runtime state: the main bot's settings rows (Bots, Settings);
        // rolling an update back is the owner's alone (Auth). What a gateway says while an update holds the shop is kept — a
        // payment's callback once its secret is right (Payments) — and heard after; one never heard is said in the report
        // group (Telegram).
        'Updates' => ['Auth', 'Bots', 'Payments', 'Settings', 'Telegram'],
        // Support signs a customer out or turns their two-factor sign-in off (Accounts); a newcomer's referrer (Referrals);
        // a newcomer reported, a picture fetched from Telegram (Telegram).
        'Users' => ['Accounts', 'Agency', 'Auth', 'Bots', 'Notifications', 'Orders', 'Payments', 'Referrals', 'Settings', 'Subscriptions', 'Telegram'],
    ];

    public function testCoreAndSupportNameNoModule(): void
    {
        $files = 0;
        foreach (['app/Core', 'app/Support'] as $layer) {
            foreach (self::phpFiles($layer) as $path => $source) {
                $files++;
                self::assertSame([], self::modulesNamed($source), $path);
            }
        }
        self::assertGreaterThan(10, $files, 'the layers were read');
    }

    public function testTheAccountsNameNoWebsite(): void
    {
        $files = 0;
        foreach (self::phpFiles('app/Modules/Accounts') as $path => $source) {
            $files++;
            self::assertNotContains('Store', self::modulesNamed($source), $path);
        }
        self::assertGreaterThan(10, $files, 'the module was read');
    }

    public function testEachModuleNamesTheModulesTheMapSaysAndNoOther(): void
    {
        $modules = [];
        foreach (new \DirectoryIterator(dirname(__DIR__, 3) . '/app/Modules') as $folder) {
            if ($folder->isDir() && !$folder->isDot()) {
                $modules[] = $folder->getFilename();
            }
        }
        sort($modules);
        self::assertSame(array_keys(self::MODULES), $modules, 'every module is in the map, in order, and only a module');

        foreach ($modules as $module) {
            $named = [];
            foreach (self::phpFiles("app/Modules/{$module}") as $source) {
                array_push($named, ...self::modulesNamed($source));
            }
            $named = array_values(array_diff(array_unique($named), [$module]));
            sort($named);

            self::assertSame(self::MODULES[$module], $named, "{$module}: a module it names newly is a decision of MODULES; one it no longer names leaves it");
        }
    }

    /** What the tests above read of a file: every way PHP code names a module, and no comment that speaks of one. */
    public function testAModuleIsNamedByCodeHoweverItIsWrittenAndByNoComment(): void
    {
        foreach ([
            'use App\Modules\Orders\Models\Order;',
            'use App\Modules\Orders\{Models\Order, Enums\OrderType};',
            'use App\Modules\{Orders\Models\Order};',
            'use App\{Modules\Orders\Models\Order};',
            'use App\Modules\Orders;',
            'return new \App\Modules\Orders\Models\Order();',
            'return \'App\Modules\Orders\Models\Order\';',
            'return "\\\\App\\\\Modules\\\\Orders\\\\Models\\\\Order";',
        ] as $code) {
            self::assertSame(['Orders'], self::modulesNamed("<?php\n{$code}"), $code);
        }

        self::assertSame(['Orders', 'Users'], self::modulesNamed("<?php\nuse App\\Modules\\{Orders\\Models\\Order, Users\\Models\\User};"));
        self::assertSame([], self::modulesNamed("<?php\n/** {@see \\App\\Modules\\Orders\\Models\\Order} */\n// App\\Modules\\Orders\\Models\\Order\nreturn 1;"), 'a comment keeps no edge of the map');
    }

    /**
     * The modules a source names in its code — imports, grouped or not, names in place and class names in strings —, each
     * once, by name. Comments name none: what a docblock's type names is imported.
     *
     * @return list<string>
     */
    private static function modulesNamed(string $source): array
    {
        $code = '';
        foreach (\PhpToken::tokenize($source) as $token) {
            $code .= $token->isIgnorable() ? ' ' : $token->text;
        }
        // A string's escaped backslash is one of the name's.
        $code = str_replace('\\\\', '\\', $code);
        // A grouped import is each of its names in full, from the innermost prefix out.
        $code = (string) preg_replace_callback(
            '/\b(App(?:\\\\\w+)*)\\\\\{([^{}]*)\}/',
            static fn(array $group): string => implode(', ', array_map(static fn(string $name): string => $group[1] . '\\' . trim($name), explode(',', $group[2]))),
            $code,
        );
        preg_match_all('/\bApp\\\\Modules\\\\(\w+)/', $code, $matches);
        $modules = array_values(array_unique($matches[1]));
        sort($modules);

        return $modules;
    }

    /** @return iterable<string, string> Every PHP file under the folder, by its path: its source. */
    private static function phpFiles(string $folder): iterable
    {
        $base = dirname(__DIR__, 3);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("{$base}/{$folder}", \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                yield $file->getPathname() => (string) file_get_contents($file->getPathname());
            }
        }
    }
}
