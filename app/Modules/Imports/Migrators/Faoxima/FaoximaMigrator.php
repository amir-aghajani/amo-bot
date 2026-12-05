<?php

declare(strict_types=1);

namespace App\Modules\Imports\Migrators\Faoxima;

use App\Core\Drivers\Descriptor;
use App\Core\Forms\Form;
use App\Modules\Imports\Contracts\Migrator;
use App\Modules\Imports\Migrators\MirzaBot\Cell;
use App\Modules\Imports\Migrators\MirzaBot\Config;
use App\Modules\Imports\Migrators\MirzaBot\Line;
use App\Modules\Imports\Migrators\MirzaBot\Notes;
use App\Modules\Imports\Migrators\MirzaBot\Payments;
use App\Modules\Imports\Migrators\MirzaBot\People;
use App\Modules\Imports\Migrators\MirzaBot\ShopSettings;
use App\Modules\Imports\Migrators\MirzaBot\Tickets;
use App\Modules\Imports\Migrators\MirzaBot\Tutorials;
use App\Modules\Imports\Records\ImportedDiscountCode;
use App\Modules\Imports\Records\ImportedGiftCode;
use App\Modules\Imports\Records\ImportedService;
use App\Modules\Imports\Records\ImportedTest;
use App\Modules\Imports\Records\ImportedTestUse;
use App\Modules\Imports\Staging\Schema;
use App\Modules\Imports\Staging\Staged;
use App\Modules\Imports\Staging\Table;
use App\Modules\Imports\Survey\LeftBehind;
use App\Modules\Imports\Survey\Recognition;
use App\Modules\Imports\Survey\Survey;
use App\Modules\Orders\Enums\OrderType;
use App\Support\Money;
use App\Support\Persian;

/**
 * Faoxima (https://github.com/Mmd-Amir/Faoxima), a Telegram VPN shop of PHP and MySQL descended from MirzaBot, read from
 * its tables as its table.php leaves them: its customers with their wallets and agent levels, their services on its
 * panels, its products as plans (its agents' prices paired in, Catalog), its discount and gift codes, required channels
 * and bank cards. Faoxima keeps no version in its database.
 */
final class FaoximaMigrator implements Migrator
{
    private const KEY = 'faoxima';

    /** What only Faoxima has, never MirzaBot, its ancestor: a table of its own, and its panels' sign-in modes. */
    private const ITS_OWN = 'wallet_ledger';
    private const SIGN_IN_MODES = ['pasarguard_auth_mode', 'xui_api_mode'];

    /** A service whose client is on its panel (`invoice.Status`); every other is unpaid, removed or gone from its panel. */
    private const LIVE = ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold', 'disabled', 'disablebyadmin'];

    /** Where a live service stands (standing()): a client on its panel, a config from stock or sold by hand, or on a panel Faoxima no longer has. */
    private const ON_PANEL = 'panel';
    private const STOCK = 'stock';
    private const GONE = 'gone';

    /** A purchase Faoxima never delivered (`invoice.Status`): every other made its customer one who had bought. */
    private const UNDELIVERED = ['unpaid', 'unsuccessful'];

    /** A test account whose time is up: Faoxima's test cron took its client off the panel (cronbot/configtest.php). */
    private const ENDED_TEST = 'disabled';

    /**
     * A service Faoxima marked gone from its panel when the panel said «User not found» (ServiceDetail.php L249, its
     * optimizer's scan) — on a lookup that sends the client's name unencoded (Drivers/Marzban.php L250, PasarGuard.php
     * L363), as MirzaBot's did when it set the same wrongly: looked for, and gone only when not there.
     */
    private const MAYBE_GONE = 'disabledn';

    /** A stock config whose customer asked for their money back, the request still waiting (`invoice.Status`). */
    private const REFUND_PENDING = 'nm_refund_pending';

    /** A test Faoxima made that failed, its quota given back (`invoice.Status`), or one never paid. */
    private const NO_TEST = ['unsuccessful', 'unpaid'];

    /** A test's traffic as Faoxima keeps it (`invoice.Volume`, MB) in bytes. */
    private const MEGABYTE = 1048576;

    /**
     * A payment of the customer's that has not reached their wallet yet (`Payment_report.payment_Status`, in lower case): a
     * card receipt awaiting an admin, a crypto hash being checked, a receipt being applied or reconciled, or held for a
     * person to review (Checkout.php L174's open payments; Recovery.php).
     */
    private const AWAITING = ['waiting', 'pending', 'awaitinghash', 'processing', 'reconciling', 'manual_review'];

    /** A renewal paid for and queued, not applied yet (`queued_renewal.status`, ReservationStore::unresolvedStatuses()). */
    private const QUEUED = ['pending', 'processing', 'retry', 'reconciling'];

    /** The product name Faoxima gives a free test account. */
    private const TEST = 'سرویس تست';

    /** Who a discount code is for (`DiscountSell.agent`): everyone, by these words or by naming every audience. */
    private const EVERYONE = ['allusers', 'all'];

    /** A discount code's audiences: customers (`f`) and the two agent levels. */
    private const AUDIENCES = ['f' => 'کاربران عادی', 'n' => 'نماینده‌های عادی', 'n2' => 'نماینده‌های پیشرفته'];

    /** What a discount code is taken for (`section`, formerly `type`); `charge`, a wallet top-up, no code here is. */
    private const SECTIONS = ['buy' => OrderType::Purchase, 'extend' => OrderType::Renewal, 'volume' => OrderType::ExtraTraffic, 'time' => OrderType::ExtraTime];

    /** A code or a switch Faoxima keeps on (`status`): blank, or this. */
    private const ON = 'active';

    // What a discount code's note says of what the shop's codes cannot (the code comes switched off for the first four).
    private const FOR_AGENTS = 'فقط برای نماینده‌ها بود.';
    private const FOR_SOME = 'فقط برای %s بود.';
    private const FOR_ONE = 'فقط برای کاربر %s بود.';
    private const TOP_UP_ONLY = 'فقط برای شارژ کیف پول بود.';
    private const TOP_UP_TOO = 'برای شارژ کیف پول هم بود.';

    private const CREDIT = 'سقف خرید اعتباری %s نماینده (خرید با موجودی منفی) منتقل نمی‌شود.';
    private const PERSONAL = '%s مشتری تخفیف شخصی دارند؛ ربات قبلی کد تخفیف را از آن‌ها نمی‌پذیرفت، ولی اینجا کدهای تخفیف برایشان هم کار می‌کند.';
    private const PLANLESS = '%s سرویس به هیچ پلنی وصل نشد (محصولش در ربات قبلی تغییر نام داده یا حذف شده بود)؛ بدون پلن می‌آید و با تمدید، پلن می‌گیرد.';
    private const LIMITED_CARDS = '%s کارت در ربات قبلی فقط به مشتری‌های انتخاب‌شده نشان داده می‌شد؛ اینجا هر کارت روشن به همه نشان داده می‌شود، پس پیش از روشن کردنشان دقت کنید.';
    private const QUEUED_RENEWALS = '%s تمدید رزروشده در ربات قبلی پولش پرداخت شده ولی هنوز روی سرویس اعمال نشده؛ رزروها منتقل نمی‌شوند: پیش از انتقال نهایی بگذارید آنجا اعمال شوند یا مبلغشان را به کیف پول مشتری برگردانید، و بعد پشتیبان تازه بگیرید.';

    public function key(): string
    {
        return self::KEY;
    }

    public function describe(): Descriptor
    {
        return new Descriptor(
            key: self::KEY,
            label: 'Faoxima',
            description: 'ربات فروش VPN تلگرامی از نسل MirzaBot. مشتری‌ها با موجودی کیف پول و سطح نمایندگی، سرویس‌هایشان روی همان پنل‌ها، پلن‌ها با قیمت نمایندگی، کدهای تخفیف و هدیه، کانال‌های اجباری، کارت‌ها و درگاه‌های پرداخت، تنظیمات، آموزش‌ها، تیکت‌ها و ایموجی‌های پرمیوم منتقل می‌شوند.',
            form: new Form(self::KEY, []),
            notes: [
                'نسخه 1 به بعد Faoxima خوانده می‌شود؛ Faoxima نسخه‌اش را در دیتابیس نگه نمی‌دارد.',
                'فایل پشتیبان همان backup.zip است که ربات قبلی هر چند ساعت به کانال گزارشش می‌فرستد؛ خروجی phpMyAdmin هم پذیرفته می‌شود.',
                "سرویس‌های پنل‌های \u{2068}Marzban\u{2069}، \u{2068}PasarGuard\u{2069}، \u{2068}3X-UI\u{2069}، \u{2068}Rebecca\u{2069} و \u{2068}Remnawave\u{2069} منتقل می‌شوند؛ \u{2068}Guard\u{2069}، \u{2068}WGDashboard\u{2069} و \u{2068}JovadPanel\u{2069} هنوز نه.",
                'آنچه پول جابه‌جا می‌کند یا دسترسی می‌دهد خاموش می‌آید؛ تاریخچه پرداخت‌ها و کیف پول، ربات‌های نمایندگی، متن‌های ربات و تنظیماتی که اینجا معادلی ندارند منتقل نمی‌شوند.',
            ],
            traits: [self::MARK => 'FX', self::VENDOR => 'https://github.com/Mmd-Amir/Faoxima'],
        );
    }

    /**
     * Only what the import uses; a reseller bot's token (`bottype`, `bot_token`) and a panel's credentials are secrets.
     * The history tables are staged by their ids alone (a payment with its state), for the counts of what stays behind.
     */
    public function tables(): array
    {
        return [
            'user' => new Table(['id', 'username', 'number', 'Balance', 'User_Status', 'agent', 'affiliates', 'register', 'pricediscount', 'bottype', 'maxbuyagent', 'expire', 'joinchannel', 'cardpayment', 'card_verify_bypass', 'limit_usertest', 'score'], secrets: ['bottype']),
            'invoice' => new Table(['id_invoice', 'id_user', 'username', 'Service_location', 'time_sell', 'name_product', 'price_product', 'Volume', 'Service_time', 'Status', 'notifctions', 'note', 'bottype', 'source_panel_code'], secrets: ['bottype']),
            'marzban_panel' => new Table(
                [
                    'name_panel', 'code_panel', 'type', 'status', 'url_panel', 'username_panel', 'password_panel', 'api_key', 'pasarguard_auth_mode', 'xui_api_token', 'xui_api_mode',
                    'remna_api_token', 'linksubx', 'version_panel', 'subvip', 'limit_panel', 'priceextravolume', 'priceextratime', 'pricecustomvolume', 'pricecustomtime',
                    'agent', 'hide_user', 'fx_pricing_config', 'test_settings', 'shop_features', 'rebecca_service_id', 'TestAccount', 'val_usertest', 'time_usertest', 'on_hold_test', 'Methodextend',
                    'MethodUsername', 'namecustom', 'customvolume', 'mainvolume', 'maxvolume', 'maintime', 'maxtime', 'status_extend', 'changeloc', 'priceChangeloc',
                    'custom_duration_pricing', 'inboundid',
                ],
                secrets: ['url_panel', 'password_panel', 'api_key', 'xui_api_token', 'remna_api_token', 'linksubx'],
            ),
            'product' => new Table(['id', 'code_product', 'name_product', 'price_product', 'Volume_constraint', 'Service_time', 'Location', 'agent', 'category', 'note', 'ip_limit', 'position', 'hwid_limit', 'one_buy_status', 'data_limit_reset', 'hide_panel']),
            'category' => new Table(['id', 'remark', 'position']),
            'admin' => new Table(['id_admin', 'rule']),
            'DiscountSell' => new Table(['id', 'codeDiscount', 'price', 'limitDiscount', 'usedDiscount', 'agent', 'usefirst', 'useuser', 'code_product', 'code_panel', 'time', 'type', 'section', 'value_type', 'target_user', 'status', 'targeting_mode', 'code_category']),
            'Discount' => new Table(['id', 'code', 'price', 'limituse', 'limitused', 'expire_at', 'status', 'target_user']),
            'channels' => new Table(['id', 'link', 'remark', 'linkjoin']),
            'card_number' => new Table(['id', 'cardnumber', 'namecard', 'is_active']),
            'card_whitelist' => new Table(['card_id', 'user_id']),
            'user_card_block' => new Table(['user_id', 'card_id']),
            'test_account_usage' => new Table(['user_id', 'code_panel', 'used_count', 'quota_generation', 'created_at', 'updated_at']),
            'test_account_user_override' => new Table(['user_id', 'remaining_limit', 'active']),
            'botsaz' => new Table(['id', 'id_user', 'username', 'bot_token'], secrets: ['bot_token']),
            'Payment_report' => new Table(['id', 'id_user', 'payment_Status', 'bottype'], secrets: ['bottype']),
            'support_message' => new Table(['id', 'Tracking', 'idsupport', 'iduser', 'name_departman', 'text', 'result', 'time', 'status']),
            'departman' => new Table(['id', 'idsupport', 'name_departman']),
            'help' => new Table(['id', 'name_os', 'Media_os', 'type_Media_os', 'category', 'Description_os', 'app_title', 'app_link']),
            'premium_emojis' => new Table(['id', 'emoji', 'custom_emoji_id', 'label', 'updated_at']),
            'affiliates' => new Table(['description', 'status_commission', 'Discount', 'price_Discount', 'porsant_one_buy', 'id_media', 'require_phone_verified', 'min_account_age_hours', 'daily_referral_cap', 'monthly_referral_cap']),
            'queued_renewal' => new Table(['id', 'status', 'state']),
            'cancel_service' => new Table(['id', 'id_user', 'username', 'description', 'status']),
            'wallet_ledger' => new Table(['id']),
            'service_other' => new Table(['id']),
            'Giftcodeconsumed' => new Table(['id']),
            ...Config::tables(['webhook_secret_token']),
        ];
    }

    /** The line's core tables (Line::missing()), and Faoxima's marks: a MirzaBot database has the first and not the second. */
    public function recognize(Schema $schema): Recognition
    {
        $missing = Line::missing($schema);
        if (!self::marked($schema)) {
            $missing[] = self::ITS_OWN;
        }

        return $missing === [] ? Recognition::yes() : Recognition::no($missing);
    }

    /**
     * Whether a database bears a mark of Faoxima's own — its own table, or its panels' sign-in modes —, which tells it
     * from MirzaBot's (whose recognize() asks this too).
     */
    public static function marked(Schema $schema): bool
    {
        return $schema->has(self::ITS_OWN) || array_filter(self::SIGN_IN_MODES, static fn(string $column): bool => $schema->hasColumns('marzban_panel', $column)) !== [];
    }

    /**
     * The counts as the generators yield them. A reseller bot's customers are counted apart (`resellers`) and left out
     * of the balances and groups: they come only when the owner says so.
     */
    public function survey(Staged $staged): Survey
    {
        $panels = Panels::of($staged);
        $catalog = Catalog::of($staged, $panels);
        $people = People::of($staged, self::bought(...));
        $census = $people->census();
        $counts = array_replace(array_fill_keys(Survey::KINDS, 0), ['customers' => $census->customers, 'resellers' => $census->resellers, 'balances' => $census->balances]);

        $onPanels = [];
        $stock = 0;
        $gone = 0;
        $stranded = 0;
        $planless = 0;
        $refunds = 0;
        $clients = null;
        foreach ($staged->rows('invoice') as $seq => $row) {
            $standing = self::standing($row, $panels);
            $refunds += self::status($row) === self::REFUND_PENDING ? 1 : 0;
            if ($standing === self::STOCK) {
                $stock++;
            } elseif ($standing === self::GONE) {
                $gone++;
            } elseif ($standing === self::ON_PANEL) {
                $service = self::service($row, $catalog, $people);
                $counts[$service->test ? 'tests' : 'services']++;
                $onPanels[$service->panelKey] = ($onPanels[$service->panelKey] ?? 0) + 1;
                $stranded += $panels->hasConnector($service->panelKey) ? 0 : 1;
                $planless += !$service->test && $service->planKey === null ? 1 : 0;
            } elseif (self::status($row) === self::MAYBE_GONE && self::maybeGone($row, $seq, $panels, $clients ??= self::clients($staged, $panels))) {
                // Looked for on its panel as the services stage yields it: counted with the panel's, so it is mapped.
                $service = self::service($row, $catalog, $people, maybeGone: true);
                $counts[$service->test ? 'tests' : 'services']++;
                $onPanels[$service->panelKey] = ($onPanels[$service->panelKey] ?? 0) + 1;
            }
        }
        // The bot's own payments awaiting approval: a reseller bot's (`bottype`) credit the wallets in its files.
        $awaiting = 0;
        foreach ($staged->rows('Payment_report') as $row) {
            $awaiting += in_array(strtolower(trim((string) ($row['payment_Status'] ?? ''))), self::AWAITING, true) && $people->reseller($row['bottype'] ?? null) === null ? 1 : 0;
        }

        $counts['plans'] = $catalog->count();
        $codes = iterator_to_array($this->discountCodes($staged), false);
        $counts['discount_codes'] = count($codes);
        $counts['gift_codes'] = iterator_count($this->giftCodes($staged));
        $counts['channels'] = iterator_count($this->channels($staged));
        $counts['cards'] = iterator_count($this->cards($staged));
        $counts['test_usage'] = iterator_count($this->testUsage($staged));
        $payments = Payments::faoxima($staged);
        $counts = array_replace($counts, $payments->counts());
        $shop = ShopSettings::of($staged, ShopSettings::FAOXIMA);
        $counts['settings'] = $shop->count();
        $counts['tutorials'] = iterator_count($this->tutorials($staged));
        $counts['tickets'] = Tickets::count($staged, marked: true);
        $counts['emojis'] = iterator_count($this->emojis($staged));
        $queued = 0;
        foreach ($staged->rows('queued_renewal') as $row) {
            $queued += in_array(strtolower(trim((string) ($row['status'] ?? ''))), self::QUEUED, true) ? 1 : 0;
        }

        $imported = $panels->imported($onPanels);
        // Only advanced agents buy on credit, down to `maxbuyagent` below zero; a limit is what does not come.
        // Faoxima took no discount code from a customer with a percent of their own (DiscountSupport::hasEligible()): told
        // when a code that comes would work for them here.
        $coming = array_filter($codes, static fn(ImportedDiscountCode $code): bool => !$code->usedUp() && !$code->ended());
        $limited = self::limitedCards($staged);
        $warnings = [
            ...$census->warnings(
                $census->creditCaps > 0 ? sprintf(self::CREDIT, Persian::number($census->creditCaps)) : null,
                $census->personal > 0 && $coming !== [] ? sprintf(self::PERSONAL, Persian::number($census->personal)) : null,
            ),
            ...array_filter([
                $catalog->seniorPrices ? Notes::SENIOR_PRICES : null,
                $planless > 0 ? sprintf(self::PLANLESS, Persian::number($planless)) : null,
                Notes::awaiting($awaiting),
                Notes::refunds($staged, $refunds),
                $queued > 0 ? sprintf(self::QUEUED_RENEWALS, Persian::number($queued)) : null,
                $panels->dollarPrices(),
            ]),
            ...$payments->warnings(),
            ...Notes::panels($panels->linkedThroughBot(), $panels->oldThreeXui(), $imported, $panels->adminKeyInLinks()),
            ...$panels->rebeccaServices($imported),
            ...array_filter([$panels->unfitTests($imported)]),
            ...$panels->hiding(),
            ...($limited > 0 ? [sprintf(self::LIMITED_CARDS, Persian::number($limited))] : []),
            ...$shop->warnings(),
            ...Tutorials::warnings($staged, $counts['tutorials']),
            ...Tickets::warnings($staged, marked: true),
            ...PremiumEmojis::warnings($staged, $counts['emojis']),
        ];

        return new Survey(
            version: null,
            counts: $counts,
            balanceTotal: $census->balanceTotal,
            panels: $imported,
            groups: $census->surveyGroups(),
            // Those the owner's «مدیرها» would make admins here — Faoxima's administrators alone; its Seller and support
            // staff are only a warning.
            admins: $census->admins,
            left: array_values(array_filter([
                new LeftBehind('تاریخچه پرداخت‌ها', $staged->count('Payment_report')),
                new LeftBehind('فایل‌های آموزش‌ها (عکس، ویدیو و فایلی که فقط ربات قبلی می‌توانست بفرستد)', Tutorials::withFiles($staged)),
                new LeftBehind('تاریخچه کیف پول', $staged->count('wallet_ledger')),
                new LeftBehind('تاریخچه تمدیدها و خریدهای اضافه سرویس‌ها', $staged->count('service_other')),
                new LeftBehind('ربات‌های نمایندگی', $staged->count('botsaz')),
                new LeftBehind('کیف پول مشتری‌های ربات‌های نمایندگی (در فایل‌های ربات قبلی است، نه دیتابیسش)', $census->resellers),
                new LeftBehind('کانفیگ‌های انبار و فروش دستی', $stock),
                new LeftBehind('سرویس‌های پنل‌هایی که این فروشگاه کانکتورشان را ندارد', $stranded),
                new LeftBehind('سرویس‌های پنل‌هایی که در ربات قبلی حذف شده بودند', $gone),
                new LeftBehind(Notes::EXTRAS_LEFT, $catalog->extrasLeft),
                new LeftBehind('تنظیمات محصول‌ها (محدودیت دستگاهی که پنل‌هایش جدا داشتند یا اینجا فرستاده نمی‌شود، خرید یک‌باره، ریست دوره‌ای حجم)', $catalog->withOptions),
                new LeftBehind('تاریخچه استفاده از کدهای تخفیف و هدیه (سقف استفاده هر مشتری از نو شمرده می‌شود)', $staged->count('Giftcodeconsumed')),
                ...$payments->left(),
                ...$shop->left(),
            ], static fn(LeftBehind $left): bool => $left->count > 0)),
            warnings: $warnings,
        );
    }

    /**
     * Each customer who had spent tests of a quota Faoxima still held them to (TestAccountPolicy): of the shop's — its
     * allowance (`limit_usertest_all`) less what they have left (`user.limit_usertest`), while a panel gives tests on the
     * old terms that count against it — and of each panel's own (`test_account_usage`, Panels::testsCounted()), unless an
     * admin gave them tests of their own still left (`test_account_user_override`), which Faoxima takes first — with their
     * tests Faoxima still keeps the invoices of, the newest first.
     */
    public function testUsage(Staged $staged, int $after = 0): iterable
    {
        $panels = Panels::of($staged);
        $allowance = $panels->testsOnShopQuota() ? Config::of($staged)->int(Config::SETTING, 'limit_usertest_all') : null;
        $counted = [];
        foreach ($staged->rows('test_account_usage') as $row) {
            $key = trim((string) ($row['user_id'] ?? ''));
            $counted[$key] = ($counted[$key] ?? 0) + $panels->testsCounted((string) Cell::text($row['code_panel'] ?? null), $row['quota_generation'] ?? null, $row['used_count'] ?? null);
        }
        foreach ($staged->rows('test_account_user_override') as $row) {
            if (Cell::whole($row['active'] ?? null) === 1 && Cell::whole($row['remaining_limit'] ?? null) > 0) {
                unset($counted[trim((string) ($row['user_id'] ?? ''))]);
            }
        }
        $people = People::of($staged);
        $tests = null;
        foreach ($staged->rows('user', $after) as $seq => $row) {
            $key = trim((string) ($row['id'] ?? ''));
            $left = Cell::number($row['limit_usertest'] ?? null);
            // Never more than the allowance: an admin takes tests past it, their count going below zero.
            $used = ($allowance !== null && $left !== null ? max(0, min($allowance, $allowance - (int) $left)) : 0) + ($counted[$key] ?? 0);
            if ($key !== '' && $used > 0) {
                $tests ??= self::testsTaken($staged, $panels);
                yield $seq => new ImportedTestUse($key, $key, $used, array_slice($tests[$key] ?? [], 0, $used), $people->customer($row)->reseller);
            }
        }
    }

    /** The gateways Faoxima kept on with their keys, and its card-to-card settings (Payments). */
    public function paymentMethods(Staged $staged, int $after = 0): iterable
    {
        return Payments::faoxima($staged)->methods($after);
    }

    /** Who Faoxima kept from its cards, or alone showed them (Payments). */
    public function methodRules(Staged $staged, int $after = 0): iterable
    {
        return Payments::faoxima($staged)->rules($after);
    }

    /** Its gateways' cashback, and its agents' on renewals (Payments). */
    public function cashbackRules(Staged $staged, int $after = 0): iterable
    {
        return Payments::faoxima($staged)->cashback($after);
    }

    /** Its shop-wide settings the shop has a home for (ShopSettings), a group at a time. */
    public function settings(Staged $staged, int $after = 0): iterable
    {
        return ShopSettings::settings($staged, $after, ShopSettings::FAOXIMA);
    }

    /** Its guides (`help`) with their install links, without their files (Tutorials). */
    public function tutorials(Staged $staged, int $after = 0): iterable
    {
        return Tutorials::tutorials($staged, $after, apps: false);
    }

    /** Its support conversations, one a customer's tracking code, its own marks read (Tickets). */
    public function tickets(Staged $staged, int $after = 0): iterable
    {
        return Tickets::tickets($staged, $after, marked: true);
    }

    /** Its premium emoji map (PremiumEmojis). */
    public function emojis(Staged $staged, int $after = 0): iterable
    {
        return PremiumEmojis::emojis($staged, $after);
    }

    public function customers(Staged $staged, int $after = 0): iterable
    {
        return People::of($staged, self::bought(...))->customers($after);
    }

    /** In Faoxima's own order (Catalog::plans()). */
    public function plans(Staged $staged, int $after = 0): iterable
    {
        return Catalog::of($staged, Panels::of($staged))->plans($after);
    }

    /**
     * Live services whose clients are on a panel — a config from stock or sold by hand is none —, and those Faoxima believed
     * gone from it (MAYBE_GONE), looked for there unless a live one has their client's name — of several of one name, the
     * newest.
     */
    public function services(Staged $staged, int $after = 0): iterable
    {
        $panels = Panels::of($staged);
        $catalog = Catalog::of($staged, $panels);
        $people = People::of($staged);
        $clients = null;
        foreach ($staged->rows('invoice', $after) as $seq => $row) {
            if (self::standing($row, $panels) === self::ON_PANEL) {
                yield $seq => self::service($row, $catalog, $people);
            } elseif (self::status($row) === self::MAYBE_GONE && self::maybeGone($row, $seq, $panels, $clients ??= self::clients($staged, $panels))) {
                yield $seq => self::service($row, $catalog, $people, maybeGone: true);
            }
        }
    }

    public function discountCodes(Staged $staged, int $after = 0): iterable
    {
        $panels = Panels::of($staged);
        $catalog = Catalog::of($staged, $panels);
        foreach ($staged->rows('DiscountSell', $after) as $seq => $row) {
            $code = Cell::text($row['codeDiscount'] ?? null);
            if ($code !== null) {
                yield $seq => self::discountCode($row, $code, $panels, $catalog);
            }
        }
    }

    /** A gift code Faoxima kept for one customer (`target_user`) names them: the shop's gift codes are anyone's. */
    public function giftCodes(Staged $staged, int $after = 0): iterable
    {
        foreach ($staged->rows('Discount', $after) as $seq => $row) {
            $code = Cell::text($row['code'] ?? null);
            if ($code === null) {
                continue;
            }
            $uses = Cell::whole($row['limituse'] ?? null);
            yield $seq => new ImportedGiftCode(
                key: $code,
                code: $code,
                amount: Cell::amount($row['price'] ?? null),
                usesLeft: $uses > 0 ? max(0, $uses - Cell::whole($row['limitused'] ?? null)) : null,
                expiresAt: Cell::moment($row['expire_at'] ?? null),
                enabled: self::on($row['status'] ?? null),
                forCustomer: self::forOne($row['target_user'] ?? null),
            );
        }
    }

    /** Each by the chat Faoxima checked membership in (Line::channels()). */
    public function channels(Staged $staged, int $after = 0): iterable
    {
        return Line::channels($staged, $after);
    }

    /** Each card by its digits (Line::cards()). */
    public function cards(Staged $staged, int $after = 0): iterable
    {
        return Line::cards($staged, $after);
    }

    /**
     * Whether an invoice made its customer one who had bought in Faoxima: one that is no test, of a price above 0, that
     * Faoxima delivered (any state but unpaid and unsuccessful).
     *
     * @param array<string, ?string> $row
     */
    private static function bought(array $row): bool
    {
        $status = strtolower(trim((string) ($row['Status'] ?? '')));

        return $status !== '' && !in_array($status, self::UNDELIVERED, true) && Cell::text($row['name_product'] ?? null) !== self::TEST && Money::isPositive(Cell::amount($row['price_product'] ?? null));
    }

    /**
     * Where a live service stands: a client on a panel (ON_PANEL), a config from stock (`source_panel_code`, Faoxima's
     * «شبکه ملی» stock) or sold by hand (STOCK), on a panel Faoxima no longer has (GONE); null for one not live — a test
     * whose time is up among them —, or with no client name to find it by.
     *
     * @param array<string, ?string> $row
     */
    private static function standing(array $row, Panels $panels): ?string
    {
        $status = trim((string) ($row['Status'] ?? ''));
        if (!in_array($status, self::LIVE, true) || Cell::text($row['username'] ?? null) === null) {
            return null;
        }
        if ($status === self::ENDED_TEST && Cell::text($row['name_product'] ?? null) === self::TEST) {
            return null;
        }
        $panel = Cell::text($row['Service_location'] ?? null);

        return match (true) {
            Cell::text($row['source_panel_code'] ?? null) !== null, $panels->isManual($panel) => self::STOCK,
            $panels->isPanel($panel) => self::ON_PANEL,
            default => self::GONE,
        };
    }

    /**
     * A live service on a panel (standing() ON_PANEL): its client's name there is the invoice's `username` (3x-ui's
     * client email), its plan the one it was sold under (Sold::planOf()) — none for a test —, its label the customer's own
     * note, the reminders Faoxima sent for its term (Line::reminded()).
     *
     * @param array<string, ?string> $row
     */
    private static function service(array $row, Catalog $catalog, People $people, bool $maybeGone = false): ImportedService
    {
        $product = Cell::text($row['name_product'] ?? null);
        $test = $product === self::TEST;
        $panel = (string) Cell::text($row['Service_location'] ?? null);
        $reminded = Line::reminded($row['notifctions'] ?? null);

        return new ImportedService(
            key: trim((string) ($row['id_invoice'] ?? '')),
            customerKey: trim((string) ($row['id_user'] ?? '')),
            panelKey: $panel,
            remoteName: (string) Cell::text($row['username'] ?? null),
            planKey: $test ? null : $catalog->sold->planOf($product, $row['Volume'] ?? null, $row['Service_time'] ?? null, $panel),
            label: Cell::text($row['note'] ?? null),
            test: $test,
            reseller: $people->reseller($row['bottype'] ?? null),
            maybeGone: $maybeGone,
            expiryReminded: $reminded['time'],
            trafficReminded: $reminded['volume'],
        );
    }

    /**
     * Whether an invoice (row `$seq`) is a service Faoxima believed gone from its panel (MAYBE_GONE) — no stock config —
     * on a panel it has, whose client's name no live service there carries, and the newest of those of that name there
     * (`$clients`, clients()): the client of that name on the panel now is the last one Faoxima made.
     *
     * @param array<string, ?string> $row
     * @param array{live: array<string, true>, newest: array<string, array{int, int}>} $clients
     */
    private static function maybeGone(array $row, int $seq, Panels $panels, array $clients): bool
    {
        $panel = Cell::text($row['Service_location'] ?? null);
        $name = Cell::text($row['username'] ?? null);
        $client = "{$panel}\0{$name}";

        return self::status($row) === self::MAYBE_GONE && $name !== null && Cell::text($row['source_panel_code'] ?? null) === null
            && $panels->isPanel($panel) && !isset($clients['live'][$client]) && ($clients['newest'][$client][1] ?? null) === $seq;
    }

    /**
     * The clients of the live services on a panel, each as its panel and name (`live`), and of the invoices Faoxima
     * believed gone (MAYBE_GONE; a stock config none) the newest of each client — by `time_sell`, then the order they
     * were kept in — as its moment and row (`newest`).
     *
     * @return array{live: array<string, true>, newest: array<string, array{int, int}>}
     */
    private static function clients(Staged $staged, Panels $panels): array
    {
        $live = [];
        $newest = [];
        foreach ($staged->rows('invoice') as $seq => $row) {
            $client = Cell::text($row['Service_location'] ?? null) . "\0" . Cell::text($row['username'] ?? null);
            if (self::standing($row, $panels) === self::ON_PANEL) {
                $live[$client] = true;
            } elseif (self::status($row) === self::MAYBE_GONE && Cell::text($row['source_panel_code'] ?? null) === null) {
                $newest[$client] = max($newest[$client] ?? [PHP_INT_MIN, PHP_INT_MIN], [Cell::moment($row['time_sell'] ?? null)?->getTimestamp() ?? 0, $seq]);
            }
        }

        return ['live' => $live, 'newest' => $newest];
    }

    /**
     * An invoice's state (`Status`), in lower case.
     *
     * @param array<string, ?string> $row
     */
    private static function status(array $row): string
    {
        return strtolower(trim((string) ($row['Status'] ?? '')));
    }

    /**
     * The free tests Faoxima made of each customer, by their key, the newest first — one still live before any ended, then
     * by `time_sell`, else the order they were kept in —: each on its panel with the terms it got there (`Volume` MB,
     * `Service_time` hours) and, while it lives, its service — not one whose making failed, its quota given back.
     *
     * @return array<string, list<ImportedTest>>
     */
    private static function testsTaken(Staged $staged, Panels $panels): array
    {
        $taken = [];
        foreach ($staged->rows('invoice') as $seq => $row) {
            $key = trim((string) ($row['id_user'] ?? ''));
            if ($key === '' || Cell::text($row['name_product'] ?? null) !== self::TEST || in_array(strtolower(trim((string) ($row['Status'] ?? ''))), self::NO_TEST, true)) {
                continue;
            }
            $panel = Cell::text($row['Service_location'] ?? null);
            $taken[$key][] = [self::standing($row, $panels) === self::ON_PANEL, Cell::moment($row['time_sell'] ?? null)?->getTimestamp() ?? 0, $seq, new ImportedTest(
                takenAt: Cell::moment($row['time_sell'] ?? null),
                panelKey: $panels->isPanel($panel) ? $panel : null,
                serviceKey: trim((string) ($row['id_invoice'] ?? '')),
                trafficBytes: max(0, Cell::whole($row['Volume'] ?? null)) * self::MEGABYTE,
                durationHours: max(0, Cell::whole($row['Service_time'] ?? null)),
                onHold: $panels->testsOnHold((string) $panel),
            )];
        }

        return array_map(static function (array $tests): array {
            usort($tests, static fn(array $a, array $b): int => [$b[0], $b[1], $b[2]] <=> [$a[0], $a[1], $a[2]]);

            return array_column($tests, 3);
        }, $taken);
    }

    /**
     * A purchase code. Faoxima scopes it by product and panel (targeting `none`), by panels, or by categories (those
     * categories, and the plans listed under them beside the first they are filed under here); what this shop's codes
     * cannot say comes in its note, the code switched off when it would reach
     * more customers here than there (one for some audiences — customers alone, agents alone —, or for one customer).
     *
     * @param array<string, ?string> $row
     */
    private static function discountCode(array $row, string $code, Panels $panels, Catalog $catalog): ImportedDiscountCode
    {
        $enabled = self::on($row['status'] ?? null);
        $notes = [];
        $for = array_map(strtolower(...), Cell::list($row['agent'] ?? null));
        if ($for !== [] && array_intersect($for, self::EVERYONE) === [] && array_diff(array_keys(self::AUDIENCES), $for) !== []) {
            $enabled = false;
            $notes[] = in_array('f', $for, true) ? sprintf(self::FOR_SOME, implode(' و ', array_intersect_key(self::AUDIENCES, array_flip($for)))) : self::FOR_AGENTS;
        }
        $one = self::forOne($row['target_user'] ?? null);
        if ($one !== null) {
            $enabled = false;
            $notes[] = sprintf(self::FOR_ONE, $one);
        }

        $orderTypes = null;
        $sections = array_map(strtolower(...), Cell::list(Cell::text($row['section'] ?? null) ?? $row['type'] ?? null));
        if ($sections !== [] && !in_array('all', $sections, true)) {
            $orderTypes = array_values(array_filter(array_map(static fn(string $section): ?OrderType => self::SECTIONS[$section] ?? null, $sections)));
            if (in_array('charge', $sections, true)) {
                $notes[] = $orderTypes === [] ? self::TOP_UP_ONLY : self::TOP_UP_TOO;
            }
            if ($orderTypes === []) {
                $orderTypes = null;
                $enabled = false;
            }
        }

        $type = match (strtolower(trim((string) ($row['value_type'] ?? '')))) {
            'amount' => 'fixed',
            'free' => 'free',
            default => 'percent',
        };
        [$planKeys, $panelKeys, $categoryKeys] = match (strtolower(trim((string) ($row['targeting_mode'] ?? '')))) {
            'panel' => [null, self::panelsOf($row['code_panel'] ?? null, $panels), null],
            'category' => self::categoryScope($row['code_category'] ?? null, $catalog),
            default => [self::productPlans($row['code_product'] ?? null, $catalog), self::panelsOf($row['code_panel'] ?? null, $panels), null],
        };
        $uses = Cell::whole($row['limitDiscount'] ?? null);
        $perUser = Cell::whole($row['useuser'] ?? null);

        return new ImportedDiscountCode(
            key: $code,
            code: $code,
            type: $type,
            value: $type === 'free' ? '0' : Cell::number($row['price'] ?? null) ?? '0',
            usesLeft: $uses > 0 ? max(0, $uses - Cell::whole($row['usedDiscount'] ?? null)) : null,
            perUser: $perUser > 0 ? $perUser : null,
            firstPurchaseOnly: trim((string) ($row['usefirst'] ?? '')) === '1',
            endsAt: Cell::moment($row['time'] ?? null),
            orderTypes: $orderTypes,
            planKeys: $planKeys,
            panelKeys: $panelKeys,
            enabled: $enabled,
            note: $notes === [] ? null : implode(' ', $notes),
            categoryKeys: $categoryKeys,
        );
    }

    /**
     * The panels a discount code names (`code_panel`: their codes, or «/all»); null for every one. A code Faoxima no
     * longer has a panel of is none.
     *
     * @return list<string>|null
     */
    private static function panelsOf(?string $value, Panels $panels): ?array
    {
        $codes = Cell::list($value);
        if ($codes === [] || in_array('/all', $codes, true)) {
            return null;
        }

        return array_values(array_unique(array_filter(array_map(static fn(string $code): ?string => $panels->nameOf($code) ?? ($panels->isPanel($code) ? $code : null), $codes))));
    }

    /**
     * What a code of categories holds for (`code_category`: their names, or «all» — DiscountRules::targetingClause()): the
     * plans listed under them beside their first category, on every panel, and the categories, as the plans file under
     * them; nulls for every plan.
     *
     * @return array{list<string>|null, null, list<string>|null} Its plans, panels and categories
     */
    private static function categoryScope(?string $value, Catalog $catalog): array
    {
        $named = Cell::list($value);
        if ($named === [] || in_array('all', array_map(strtolower(...), $named), true)) {
            return [null, null, null];
        }
        $categories = $catalog->categoriesNamed($named);

        return [$catalog->alsoIn($categories), null, $categories];
    }

    /**
     * The plan of the product a discount code names (`code_product`, or «all»); null for every one.
     *
     * @return list<string>|null
     */
    private static function productPlans(?string $value, Catalog $catalog): ?array
    {
        $code = Cell::text($value);
        if ($code === null || in_array(strtolower($code), ['all', '0'], true)) {
            return null;
        }
        $plan = $catalog->sold->planOfProduct($code);

        return $plan === null ? [] : [$plan];
    }

    /** Whether Faoxima keeps a code on (`status` blank or active; «expired» and the like are off). */
    private static function on(?string $status): bool
    {
        return in_array(strtolower(trim((string) $status)), ['', self::ON], true);
    }

    /** The customer a code is only for (`target_user`, a Telegram id); null for anyone. */
    private static function forOne(?string $target): ?string
    {
        $target = Cell::text($target);

        return $target === null || $target === '0' ? null : $target;
    }

    /** How many of Faoxima's cards it showed only to the customers listed for them (`card_whitelist`). */
    private static function limitedCards(Staged $staged): int
    {
        $limited = [];
        foreach ($staged->rows('card_whitelist') as $row) {
            $limited[(string) Cell::text($row['card_id'] ?? null)] = true;
        }

        return count(array_filter($staged->all('card_number'), static fn(array $row): bool => isset($limited[(string) Cell::text($row['id'] ?? null)])));
    }
}
