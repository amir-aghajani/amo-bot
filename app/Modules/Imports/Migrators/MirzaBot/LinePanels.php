<?php

declare(strict_types=1);

namespace App\Modules\Imports\Migrators\MirzaBot;

use App\Modules\Imports\Records\ImportedPanel;
use App\Modules\Imports\Staging\Staged;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Subscriptions\Services\TestServers;
use App\Support\Money;

/**
 * What the panels of every bot of MirzaBot's line (its Panels: its `marzban_panel` rows by name, in the bot's order, as
 * `$rows`) answer alike: which hold clients and which configs sold by hand, a panel by the code its discount codes name it
 * by, the connector each kind is added through (the class's DRIVERS), who a panel was shown to, the extras it sold, and
 * the panels as the import takes them. What each bot keeps its own way the class says: its way in to a panel (way()),
 * whether a panel was open to new sales (open()), whether an extra was switched on for it (sells()) and the free tests
 * it gave (test()).
 */
trait LinePanels
{
    /** Configs sold by hand («فروش دستی»): no panel behind them. */
    private const MANUAL = 'Manualsale';

    /** A Marzban panel whose «نسخه پنل» is 1 speaks PasarGuard's API (as the bot adds a PasarGuard panel). */
    private const PASARGUARD_DIALECT = '1';

    /** Customers' links went through the old bot's own address (its «لینک ساب اختصاصی»), which goes with it. */
    private const LINKS_THROUGH_BOT = 'onsubvip';

    /** The extras the bot sold on a panel beside its products, by this shop's kind (ExtraKind): their prices' column, for each audience. */
    private const EXTRAS = ['traffic' => 'priceextravolume', 'time' => 'priceextratime'];

    /** A panel the bot closed to renewals and extras (`status_extend`). */
    private const NO_EXTEND = 'off_extend';

    /** The customers' audience, whom a panel's prices are kept for beside its agents' levels (Twins::TIERS). */
    private const CUSTOMERS = 'f';

    /** Who a panel was shown to (`agent`): everyone; else one audience alone — customers, or an agents' level. */
    private const EVERYONE = 'all';

    /** A panel's free tests switched on (`TestAccount`); and a test's term counted from its making, not the first connection (`on_hold_test`). */
    private const TESTS_ON = 'ONTestAccount';
    private const NOT_ON_HOLD = '0';

    /**
     * Kinds without a connector to add them through (DRIVERS null) though the shop has one for that panel: its import does
     * not read what these bots kept of it. A kind is here by name, since one alone does not tell: Faoxima's `guard` is not
     * the Guard the shop's connector speaks to.
     */
    public const NOT_BROUGHT = ['marzneshin', 'WGDashboard', 'ibsng'];

    /** The services of the panels no server is added for (hasConnector() false), among what an import leaves behind. */
    public const STRANDED = 'سرویس‌های پنل‌هایی که انتقال هنوز آن‌ها را نمی‌آورد';

    // Why a panel is not brought; the screens say after it that its services are not either.
    private const NO_CONNECTOR = 'این فروشگاه هنوز کانکتوری برای این نوع پنل ندارد.';
    private const NOT_YET = 'انتقال هنوز این نوع پنل را نمی‌آورد؛ برای فروش روی آن، خودتان سرورش را در «سرورها» اضافه کنید.';

    private const FOR_SOME = 'پنل %s در ربات قبلی فقط به بخشی از مشتری‌ها (کاربران عادی یا یکی از سطح‌های نمایندگی) نشان داده می‌شد؛ اینجا پلن‌های روی آن به همه فروخته می‌شوند، پس پیش از روشن کردنشان بررسی کنید.';
    private const HIDDEN_FROM = 'پنل %s در ربات قبلی از چند مشتری انتخاب‌شده پنهان بود؛ اینجا از کسی پنهان نمی‌ماند.';
    private const UNFIT_TESTS = 'پنل %s در ربات قبلی اکانت تست با حجم یا زمان نامحدود، یا بیش از ۳۰ روز یا ۱۰۰ گیگ می‌داد که اینجا ممکن نیست؛ سرور تازه‌اش با حجم و زمان پیش‌فرض اکانت تست اضافه می‌شود: پیش از روشن کردن اکانت تستش، حجم و زمانش را خودتان تعیین کنید.';

    /**
     * A UUID as one part of an address's path, and whatever follows it: a Hiddify admin link pasted whole, its admin's
     * UUID after the admin path (`…/AdminPath/UUID`, or a page under it: `…/AdminPath/UUID/admin/`).
     */
    private const UUID_SEGMENT = '#/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})(?:[/?\#].*)?\z#is';

    /** A UUID, as a Hiddify admin's key is. */
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di';

    /** Whether `$name` is a panel with clients on it (not a «فروش دستی» one, nor one the bot no longer has). */
    public function isPanel(?string $name): bool
    {
        return $name !== null && isset($this->rows[$name]) && !$this->isManual($name);
    }

    /** Whether the panel `$name`'s tests count their term from the first connection (`on_hold_test` but 0, as both bots' drivers read it). */
    public function testsOnHold(string $name): bool
    {
        return Cell::text($this->rows[$name]['on_hold_test'] ?? null) !== self::NOT_ON_HOLD;
    }

    /** Whether `$name` is a «فروش دستی» panel: configs sold by hand. */
    public function isManual(?string $name): bool
    {
        return $name !== null && trim((string) ($this->rows[$name]['type'] ?? '')) === self::MANUAL;
    }

    /** Whether the panel `$name` comes: one of this shop's connectors is given for its kind (DRIVERS). */
    public function hasConnector(string $name): bool
    {
        return $this->driver($name) !== null;
    }

    /** The connector the panel `$name` is added through (PanelDriver::key()); null for none, or a panel the bot does not have. */
    public function driver(string $name): ?string
    {
        return isset($this->rows[$name]) ? self::driverOf($this->rows[$name]) : null;
    }

    /** The name of the panel the bot's code `$code` (`code_panel`, what its discount codes name a panel by) is; null for none. */
    public function nameOf(string $code): ?string
    {
        foreach ($this->names() as $name) {
            if (Cell::text($this->rows[$name]['code_panel'] ?? null) === $code) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Every panel with clients, by name, in the bot's order.
     *
     * @return list<string>
     */
    public function panels(): array
    {
        return array_values(array_filter($this->names(), $this->isPanel(...)));
    }

    /**
     * The rows of the panels with clients, by name, in the bot's order.
     *
     * @return array<string, array<string, ?string>>
     */
    public function rows(): array
    {
        return array_filter($this->rows, fn(string|int $name): bool => $this->isPanel((string) $name), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Of those rows, the panels' open to new sales (open()).
     *
     * @return array<string, array<string, ?string>>
     */
    public function onSale(): array
    {
        return array_filter($this->rows(), self::open(...));
    }

    /**
     * The panels the bot had closed to renewals and extras (`status_extend`).
     *
     * @return list<string>
     */
    public function closedToRenewals(): array
    {
        return array_values(array_filter($this->panels(), fn(string $name): bool => self::noExtend($this->rows[$name])));
    }

    /**
     * The Hiddify panels whose customers' links in the bot carried the admin's key (carriesAdminKey()): anyone with one
     * could run the panel.
     *
     * @return list<string>
     */
    public function adminKeyInLinks(): array
    {
        return array_values(array_filter($this->panels(), fn(string $name): bool => strtolower(trim((string) ($this->rows[$name]['type'] ?? ''))) === 'hiddify'
            && self::carriesAdminKey(rtrim((string) Cell::text($this->rows[$name]['linksubx'] ?? null), '/'), $this->rows[$name])));
    }

    /**
     * The panels whose customers' links went through the old bot.
     *
     * @return list<string>
     */
    public function linkedThroughBot(): array
    {
        return array_values(array_filter($this->panels(), fn(string $name): bool => trim((string) ($this->rows[$name]['subvip'] ?? '')) === self::LINKS_THROUGH_BOT));
    }

    /**
     * What the panel `$name`'s customers paid for an extra (`traffic` a GB, `time` a day), whole Toman; '' when the bot
     * sold it there no more though it was switched on (the panel closed to extras — `status_extend` — or no price); null
     * when the bot had it switched off for the panel (sells()), its price never charged.
     */
    public function extraPrice(string $name, string $kind, Config $config): ?string
    {
        $row = $this->rows[$name] ?? null;
        if ($row === null || !isset(self::EXTRAS[$kind]) || !$this->sells($row, $kind, $config)) {
            return null;
        }
        $price = self::audiencePrices($row[self::EXTRAS[$kind]] ?? null)[self::CUSTOMERS] ?? '0';

        return self::noExtend($row) || !Money::isPositive($price) ? '' : $price;
    }

    /** Whether the panel `$name`'s agents paid otherwise than its customers for an extra it sold (extraPrice()). */
    public function agentsPaidOtherwise(string $name, string $kind, Config $config): bool
    {
        $price = $this->extraPrice($name, $kind, $config);
        if ($price === null || $price === '') {
            return false;
        }
        $prices = self::audiencePrices($this->rows[$name][self::EXTRAS[$kind]] ?? null);

        return array_filter(Twins::TIERS, static fn(string $level): bool => isset($prices[$level]) && Money::compare($prices[$level], $price) !== 0) !== [];
    }

    /**
     * What each panel charged customers for a unit of the extra `$kind` (extraPrice()), the shop's one price of it to
     * come from (ShopSettings::extras()): a panel that sold it, its price; one with a connector here that did not, '' —
     * one price here would sell it on that panel's plans and services too, so it disagrees. Empty when no panel sold it.
     *
     * @return array<string, string> By panel, in the bot's order
     */
    public function extraWays(string $kind, Config $config): array
    {
        $ways = [];
        foreach ($this->panels() as $name) {
            $price = $this->extraPrice($name, $kind, $config) ?? '';
            if ($price !== '' || $this->hasConnector($name)) {
                $ways[$name] = $price;
            }
        }

        return array_filter($ways, static fn(string $price): bool => $price !== '') === [] ? [] : $ways;
    }

    /**
     * The panels whose prices of the extras do not come: for an extra the panels disagreed on (extraWays()), so none of
     * theirs is the shop's, each that sold it; and each with a connector here whose agents paid otherwise
     * (agentsPaidOtherwise()). In the bot's order.
     *
     * @return list<string>
     */
    public function extrasLeft(Config $config): array
    {
        $left = [];
        foreach (array_keys(self::EXTRAS) as $kind) {
            $ways = $this->extraWays($kind, $config);
            if (count(array_unique($ways)) > 1) {
                $left += array_fill_keys(array_keys(array_filter($ways, static fn(string $price): bool => $price !== '')), true);
            }
            foreach ($this->panels() as $name) {
                if ($this->hasConnector($name) && $this->agentsPaidOtherwise($name, $kind, $config)) {
                    $left[$name] = true;
                }
            }
        }

        return array_values(array_filter($this->panels(), static fn(string $name): bool => isset($left[$name])));
    }

    /**
     * What the owner is told of panels the bot showed to some customers alone — one audience (`agent`), or all but those
     * it hid it from (`hide_user`) —, which this shop does not keep.
     *
     * @return list<string>
     */
    public function hiding(): array
    {
        $forSome = array_values(array_filter($this->panels(), fn(string $name): bool => !in_array(strtolower(trim((string) ($this->rows[$name]['agent'] ?? ''))), ['', self::EVERYONE], true)));
        $hidden = array_values(array_filter($this->panels(), fn(string $name): bool => Cell::json($this->rows[$name]['hide_user'] ?? null) !== []));

        return array_values(array_filter([
            $forSome !== [] ? sprintf(self::FOR_SOME, Notes::names($forSome)) : null,
            $hidden !== [] ? sprintf(self::HIDDEN_FROM, Notes::names($hidden)) : null,
        ]));
    }

    /**
     * What the owner is told of the panels a server would be added of (`$panels`) whose free tests were switched on
     * there with terms this shop's servers cannot hold (test(), fit()): such a server comes with the servers' default terms.
     *
     * @param list<ImportedPanel> $panels
     */
    public function unfitTests(array $panels): ?string
    {
        $unfit = [];
        foreach ($panels as $panel) {
            $terms = isset($this->rows[$panel->key]) ? self::test($this->rows[$panel->key]) : null;
            if ($panel->addable() && $terms !== null && $terms['test_enabled'] && self::fit($terms) === null) {
                $unfit[] = $panel->key;
            }
        }

        return $unfit === [] ? null : sprintf(self::UNFIT_TESTS, Notes::names($unfit));
    }

    /**
     * Every panel with clients, as the import takes it: switched off when the bot had closed it to new sales (open()), as
     * full as its sales limit (`limit_panel`: a number, or «unlimited») when it had one, with the free tests it gave
     * (test()).
     *
     * @param array<string, int> $services The services the import would bring of each, by name
     * @return list<ImportedPanel>
     */
    public function imported(array $services): array
    {
        $panels = [];
        foreach ($this->panels() as $name) {
            $row = $this->rows[$name];
            $driver = self::driverOf($row);
            $panels[] = new ImportedPanel(
                key: $name,
                name: $name,
                type: trim((string) ($row['type'] ?? '')),
                url: self::address($row),
                driver: $driver,
                unsupported: match (true) {
                    $driver !== null => null,
                    in_array(trim((string) ($row['type'] ?? '')), self::NOT_BROUGHT, true) => self::NOT_YET,
                    default => self::NO_CONNECTOR,
                },
                connection: $driver === null ? [] : $this->connection($driver, $row),
                services: $services[$name] ?? 0,
                active: self::open($row),
                capacity: preg_match('/^\d{1,9}$/D', trim((string) ($row['limit_panel'] ?? ''))) === 1 ? (int) trim((string) $row['limit_panel']) : null,
                test: $driver === null ? null : self::fit(self::test($row)),
            );
        }

        return $panels;
    }

    /**
     * Test terms as a server keeps them, or null for terms its form cannot hold (TestServers: a test's traffic from 1 MB
     * to TRAFFIC_MAX_MB, its hours from 1 to HOURS_MAX — none unlimited).
     *
     * @param array{test_enabled: bool, test_traffic_mb: int, test_duration_hours: int, test_on_hold: bool}|null $terms
     * @return array{test_enabled: bool, test_traffic_mb: int, test_duration_hours: int, test_on_hold: bool}|null
     */
    private static function fit(?array $terms): ?array
    {
        return $terms !== null && $terms['test_traffic_mb'] >= 1 && $terms['test_traffic_mb'] <= TestServers::TRAFFIC_MAX_MB && $terms['test_duration_hours'] >= 1 && $terms['test_duration_hours'] <= TestServers::HOURS_MAX ? $terms : null;
    }

    /**
     * A panel's prices of an extra for each audience (`{"f":"4000","n":…}`), in whole Toman (a fraction is cut); an older
     * bot's single number is every audience's.
     *
     * @return array<string, string>
     */
    private static function audiencePrices(?string $value): array
    {
        $read = [];
        foreach (Cell::json($value) ?: array_fill_keys([self::CUSTOMERS, ...Twins::TIERS], $value) as $audience => $price) {
            $price = is_scalar($price) ? Cell::number((string) $price) : null;
            if ($price !== null) {
                $read[(string) $audience] = bcadd($price, '0', 0);
            }
        }

        return $read;
    }

    /**
     * Whether the bot had closed a panel to renewals and extras.
     *
     * @param array<string, ?string> $row
     */
    private static function noExtend(array $row): bool
    {
        return trim((string) ($row['status_extend'] ?? '')) === self::NO_EXTEND;
    }

    /**
     * The staged copy's panels by name, the first row of a name; a row without a name is none (nothing names it).
     *
     * @return array<string, array<string, ?string>>
     */
    private static function rowsOf(Staged $staged): array
    {
        $rows = [];
        foreach ($staged->all('marzban_panel') as $row) {
            $name = Cell::text($row['name_panel'] ?? null);
            if ($name !== null && !isset($rows[$name])) {
                $rows[$name] = $row;
            }
        }

        return $rows;
    }

    /**
     * The panels' names in the bot's order, as text (PHP keeps a key of digits alone as a number).
     *
     * @return list<string>
     */
    private function names(): array
    {
        return array_map(strval(...), array_keys($this->rows));
    }

    /**
     * The connector a panel is added through (PanelDriver::key(), by its kind in the class's DRIVERS); null for a kind
     * that does not come: none speaks to it, or it is NOT_BROUGHT.
     *
     * @param array<string, ?string> $row
     */
    private static function driverOf(array $row): ?string
    {
        $type = trim((string) ($row['type'] ?? ''));
        if ($type === 'marzban' && trim((string) ($row['version_panel'] ?? '')) === self::PASARGUARD_DIALECT) {
            return 'pasarguard';
        }

        return self::DRIVERS[$type] ?? null;
    }

    /**
     * The connector's form values that add the panel as a server (ServerService::create() with its `driver` and a
     * name): its address (a Hiddify admin link without the admin's UUID: hiddifyAdmin()), its way in as the bot kept it
     * (way()), the TLS check, the default timeout, the subscription links' prefix 3x-ui's and Hiddify's links were built
     * on, no proxy. Empty without an address or a way in.
     *
     * @param array<string, ?string> $row
     * @return array<string, mixed>
     */
    private function connection(string $driver, array $row): array
    {
        $url = Cell::text($row['url_panel'] ?? null);
        $way = $this->way($driver, $row);
        if ($url === null || $way === null) {
            return [];
        }
        $url = rtrim($url, '/');
        if ($driver === 'hiddify') {
            $url = self::hiddifyAdmin($url)[0];
        }

        return [PanelConnection::ADDRESS => $url] + $way + [
            'verify_tls' => true,
            'timeout' => PanelConnection::DEFAULT_TIMEOUT,
            'subscription_url' => in_array($driver, ['3x-ui', 'hiddify'], true) ? self::linksOf($row, $url, $driver === 'hiddify') : '',
            PanelConnection::PROXY => false,
        ];
    }

    /**
     * A Hiddify admin address as its connector takes it — up to the admin path —, and the admin's UUID in its path, if
     * any (pasted whole, `…/AdminPath/UUID`, or a page under it): cut at the first, nothing of the key left to show or
     * keep. MirzaBot calls the API under it, so a working one ends at the admin path.
     *
     * @return array{string, ?string}
     */
    private static function hiddifyAdmin(string $url): array
    {
        return preg_match(self::UUID_SEGMENT, $url, $uuid, PREG_OFFSET_CAPTURE) === 1 ? [substr($url, 0, $uuid[0][1]), $uuid[1][0]] : [$url, null];
    }

    /**
     * What 3x-ui's and Hiddify's links started with in the bot (`linksubx`: a client's link is it, a slash and its subId
     * — or, on Hiddify, its UUID), so a customer's link stays the one they have; blank for the panel's own when it was
     * never set (the bot starts it as the panel's address, where no link is served) — the address as the bot kept it,
     * or as it is added (`$url`). On Hiddify (`$hiddify`) blank too for an admin address — its path the admin's, or the
     * admin's UUID in it (the bot keeps the address the panel was added with there, the whole admin link pasted
     * included, while «ویرایش آدرس پنل» changes `url_panel` alone): no customer's link may carry the admin's key.
     *
     * @param array<string, ?string> $row
     */
    private static function linksOf(array $row, string $url, bool $hiddify = false): string
    {
        $links = rtrim((string) Cell::text($row['linksubx'] ?? null), '/');
        $given = rtrim((string) Cell::text($row['url_panel'] ?? null), '/');
        $path = static fn(string $address): string => rtrim((string) parse_url($address, PHP_URL_PATH), '/');
        if ($hiddify && (self::carriesAdminKey($links, $row) || strcasecmp($path($links), $path($url)) === 0)) {
            return '';
        }

        return preg_match('#^https?://#i', $links) === 1 && strcasecmp($links, $url) !== 0 && strcasecmp($links, $given) !== 0 ? $links : '';
    }

    /**
     * A panel's address as the owner sees it (ImportedPanel::$url) — a Hiddify admin link without the admin's UUID
     * (hiddifyAdmin()), which is its key.
     *
     * @param array<string, ?string> $row
     */
    private static function address(array $row): ?string
    {
        $url = Cell::text($row['url_panel'] ?? null);

        return $url !== null && strtolower(trim((string) ($row['type'] ?? ''))) === 'hiddify' ? self::hiddifyAdmin(rtrim($url, '/'))[0] : $url;
    }

    /**
     * Whether a Hiddify panel's links (`linksubx`) carry an admin's UUID: one they end with, the one the bot kept
     * (`secret_code`), or the one its address ends with.
     *
     * @param array<string, ?string> $row
     */
    private static function carriesAdminKey(string $links, array $row): bool
    {
        if ($links === '') {
            return false;
        }
        $keys = array_filter([Cell::text($row['secret_code'] ?? null), self::hiddifyAdmin(rtrim((string) Cell::text($row['url_panel'] ?? null), '/'))[1]]);

        return self::hiddifyAdmin($links)[1] !== null || array_filter($keys, static fn(string $key): bool => preg_match(self::UUID, $key) === 1 && stripos($links, $key) !== false) !== [];
    }

    /**
     * The connection form's way in to a panel the connector `$driver` adds, as the bot kept it: an API token's fields, or
     * an admin's login's; null for none.
     *
     * @param array<string, ?string> $row
     * @return array<string, string>|null
     */
    abstract private function way(string $driver, array $row): ?array;

    /**
     * Whether the bot kept a panel open to new sales (`status`).
     *
     * @param array<string, ?string> $row
     */
    abstract private static function open(array $row): bool;

    /**
     * Whether the bot had an extra (`traffic`, `time`) switched on for a panel's services — its price charged there.
     *
     * @param array<string, ?string> $row
     */
    abstract private function sells(array $row, string $kind, Config $config): bool;

    /**
     * The free tests a panel gave, as a server's test form takes them; null when the bot kept none it could tell.
     *
     * @param array<string, ?string> $row
     * @return array{test_enabled: bool, test_traffic_mb: int, test_duration_hours: int, test_on_hold: bool}|null
     */
    abstract private static function test(array $row): ?array;
}
