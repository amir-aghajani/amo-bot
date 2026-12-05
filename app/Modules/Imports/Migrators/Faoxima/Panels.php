<?php

declare(strict_types=1);

namespace App\Modules\Imports\Migrators\Faoxima;

use App\Modules\Imports\Migrators\MirzaBot\Cell;
use App\Modules\Imports\Migrators\MirzaBot\Config;
use App\Modules\Imports\Migrators\MirzaBot\LinePanels;
use App\Modules\Imports\Migrators\MirzaBot\Notes;
use App\Modules\Imports\Records\ImportedPanel;
use App\Modules\Imports\Staging\Staged;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Support\PanelCredentials;
use App\Support\Money;

/**
 * Faoxima's panels (`marzban_panel`), by the name its services and plans give them: which of this shop's connectors
 * speaks to each kind, and the server form's values that add one — its address, its way in as Faoxima kept it (an API
 * token, or an admin's username and password) and the connection's options at their defaults (LinePanels). A «فروش دستی»
 * panel holds configs sold by hand, no clients: it is no panel here.
 */
final class Panels
{
    use LinePanels;

    /**
     * The connector each kind is added through (PanelDriver::key()); null for a kind none speaks to yet. Rebecca, Marzban's
     * descendant, is signed in to with the `rk_…` API key Faoxima kept (`api_key`), Remnawave with its API token
     * (`remna_api_token`).
     */
    private const DRIVERS = [
        'marzban' => 'marzban',
        'pasarguard' => 'pasarguard',
        'pasargard' => 'pasarguard',
        'x-ui_single' => '3x-ui',
        'rebecca' => 'rebecca',
        'remnawave' => 'remnawave',
        'guard' => null,
        'WGDashboard' => null,
        'jovadpanel' => null,
    ];

    /** The connectors that take a panel's API token alone, never an admin's login. */
    private const TOKEN_ONLY = ['rebecca', 'remnawave'];

    /** A panel Faoxima closed to new sales (`status`, «وضعیت فروش»); every other is `active`. */
    private const CLOSED = 'disable';

    /**
     * Faoxima's switches a panel keeps its own of (`shop_features`, "1" or "0"), each else the shop's — its setting and
     * the word that is on (PanelFeatures::panel_feature_registry()): the extras, and asking for a category first.
     */
    private const FEATURES = [
        'traffic' => ['extravolume', Config::SHOP, 'statusextra', 'onextra'],
        'time' => ['timeextra', Config::SHOP, 'statustimeextra', 'ontimeextraa'],
        'category' => ['categorygeneral', Config::SETTING, 'statuscategorygenral', 'oncategorys'],
    ];

    /** What Faoxima gives a test of a panel without terms of its own (RX_TEST_DEFAULT_HOURS, RX_TEST_DEFAULT_MB), and its bounds. */
    private const TEST_HOURS = 1;
    private const TEST_MB = 100;
    private const TEST_HOURS_MAX = 87600;
    private const TEST_MB_MAX = 10485760;
    private const TEST_LIMIT_MAX = 1000000;
    private const TEST_AUDIENCES = ['all_users', 'new_users_24h'];

    private const REBECCA_NUMBERED = "سرویس شماره \u{2068}%s\u{2069}";
    private const REBECCA_FIRST = 'اولین سرویس';
    private const REBECCA_SERVICE = "پنل %s در ربات قبلی کاربرهای تازه را در %s پنل \u{2068}Rebecca\u{2069} می‌ساخت؛ اینجا هر سرویس \u{2068}Rebecca\u{2069} یک اینباند است و پلن‌ها و اکانت‌های تست روی همه اینباندهای «فروش» ساخته می‌شوند: بعد از انتقال فقط همان سرویس را برای فروش علامت بزنید.";
    private const DOLLAR_PRICES = 'پنل %s در ربات قبلی قیمت‌ها را با نرخ روز دلار حساب می‌کرد (قیمت پایه ضرب در نسبت نرخ روز به نرخ پایه، به‌اضافه درصد سود)؛ اینجا قیمت‌ها ثابت و به تومان است: پلن‌ها و قیمت‌های حجم و زمان اضافه با همان قیمت پایه می‌آیند و نرخ دلار و درصد سود نمی‌آید، پس پیش از روشن کردنشان قیمت‌ها را بررسی کنید.';

    /** @param array<string, array<string, ?string>> $rows By name, in Faoxima's order */
    private function __construct(private readonly array $rows) {}

    /** The staged copy's panels (LinePanels::rowsOf()). */
    public static function of(Staged $staged): self
    {
        return new self(self::rowsOf($staged));
    }

    /** Whether Faoxima asked a panel's customers for a category first (`categorygeneral`, feature()). */
    public function asksCategory(string $name, Config $config): bool
    {
        return isset($this->rows[$name]) && self::feature($this->rows[$name], 'category', $config);
    }

    /**
     * A panel's test terms and quota as Faoxima reads them (TestAccountPolicy::rx_test_panel_settings()): its own
     * (`test_settings`, mode «panel»: a limit a panel, hours and MB — 0 for unlimited — and the quota's generation, which
     * a reset of it moves on), else the old ones (`time_usertest`, `val_usertest`; mode «legacy», the shop's quota
     * `user.limit_usertest`); mode «invalid» for settings it refused, which give no test at all.
     *
     * @param array<string, ?string> $row
     * @return array{mode: 'panel'|'legacy'|'invalid', limited: bool, hours: int, mb: int, generation: int}
     */
    public static function testSettings(array $row): array
    {
        $raw = $row['test_settings'] ?? null;
        if ($raw === null || trim($raw) === '') {
            return ['mode' => 'legacy', 'limited' => true, 'hours' => self::legacyTerm($row['time_usertest'] ?? null, self::TEST_HOURS, self::TEST_HOURS_MAX), 'mb' => self::legacyTerm($row['val_usertest'] ?? null, self::TEST_MB, self::TEST_MB_MAX), 'generation' => 1];
        }
        $invalid = ['mode' => 'invalid', 'limited' => true, 'hours' => 0, 'mb' => 0, 'generation' => 1];
        $data = json_decode($raw, true);
        if (!is_array($data) || array_filter(['limit_unlimited', 'time_unlimited', 'volume_unlimited'], static fn(string $flag): bool => !is_bool($data[$flag] ?? null)) !== []) {
            return $invalid;
        }
        $limit = $data['limit_unlimited'] ? 0 : self::within($data['limit'] ?? null, 1, self::TEST_LIMIT_MAX);
        $hours = $data['time_unlimited'] ? 0 : self::within($data['time_hours'] ?? null, 1, self::TEST_HOURS_MAX);
        $mb = $data['volume_unlimited'] ? 0 : self::within($data['volume_mb'] ?? null, 1, self::TEST_MB_MAX);
        $generation = array_key_exists('quota_generation', $data) ? self::within($data['quota_generation'], 1, 2000000000) : 1;
        if ($limit === null || $hours === null || $mb === null || $generation === null || !in_array($data['audience_mode'] ?? self::TEST_AUDIENCES[0], self::TEST_AUDIENCES, true)) {
            return $invalid;
        }

        return ['mode' => 'panel', 'limited' => !$data['limit_unlimited'], 'hours' => $hours, 'mb' => $mb, 'generation' => $generation];
    }

    /**
     * How many tests of its own quota a panel counts against a customer (`test_account_usage.used_count` at `$generation`):
     * the count, on a panel giving tests on terms of its own with a limit (testSettings()) and at its quota's generation
     * still — a reset moves it on, every count before it spent no more —; 0 for any other.
     */
    public function testsCounted(string $code, ?string $generation, ?string $count): int
    {
        $name = $this->nameOf($code);
        if ($name === null || trim((string) ($this->rows[$name]['TestAccount'] ?? '')) !== self::TESTS_ON) {
            return 0;
        }
        $settings = self::testSettings($this->rows[$name]);

        return $settings['mode'] === 'panel' && $settings['limited'] && max(1, Cell::whole($generation)) === $settings['generation'] ? max(0, Cell::whole($count)) : 0;
    }

    /** Whether a panel gives tests on the old terms, which count against the shop's quota (`user.limit_usertest`). */
    public function testsOnShopQuota(): bool
    {
        return array_filter($this->rows, static fn(array $row): bool => trim((string) ($row['TestAccount'] ?? '')) === self::TESTS_ON && self::testSettings($row)['mode'] === 'legacy') !== [];
    }

    /**
     * What the owner is told of the Rebecca panels of services the import would bring, or that would be added: Faoxima
     * made their users in one Rebecca service — the one it was set to (`rebecca_service_id`), else («auto», or none) the
     * panel's first (Rebecca::rebeccaResolveServiceId()) —; every service marked for sale takes them here.
     *
     * @param list<ImportedPanel> $panels
     * @return list<string>
     */
    public function rebeccaServices(array $panels): array
    {
        $notes = [];
        foreach ($panels as $panel) {
            $service = trim((string) ($this->rows[$panel->key]['rebecca_service_id'] ?? ''));
            if ($panel->driver === 'rebecca' && ($panel->services > 0 || $panel->addable())) {
                $numbered = preg_match('/^0*[1-9]\d{0,9}$/', $service) === 1;
                $notes[] = sprintf(self::REBECCA_SERVICE, Notes::names([$panel->key]), $numbered ? sprintf(self::REBECCA_NUMBERED, (int) $service) : self::REBECCA_FIRST);
            }
        }

        return $notes;
    }

    /**
     * What the owner is told of panels Faoxima priced by the dollar (`fx_pricing_config`, switched on with its base rate:
     * ExchangePricing::fxPanelEnabled()) — this shop keeps prices in Toman.
     */
    public function dollarPrices(): ?string
    {
        $priced = array_values(array_filter($this->panels(), function (string $name): bool {
            $config = json_decode((string) ($this->rows[$name]['fx_pricing_config'] ?? ''), true);
            $base = is_array($config) ? Cell::number(is_scalar($config['base_rate'] ?? null) ? (string) $config['base_rate'] : null) : null;

            return is_array($config) && in_array($config['enabled'] ?? null, [true, 1, '1', 'on'], true) && $base !== null && Money::isPositive($base);
        }));

        return $priced === [] ? null : sprintf(self::DOLLAR_PRICES, Notes::names($priced));
    }

    /**
     * The 3x-ui panels Faoxima signed in to with an admin's login (`xui_api_mode` legacy): its older API, which a panel
     * before 3x-ui v3 speaks — this shop's connector needs v3 or later.
     *
     * @return list<string>
     */
    public function oldThreeXui(): array
    {
        return array_values(array_filter($this->panels(), fn(string $name): bool => trim((string) ($this->rows[$name]['type'] ?? '')) === 'x-ui_single' && self::threeXuiToken($this->rows[$name]) === null));
    }

    /**
     * Its way in: the API token Faoxima signed in with, else the admin's login (never for Rebecca or Remnawave, whose
     * connectors take the token alone).
     *
     * @param array<string, ?string> $row
     * @return array<string, string>|null
     */
    private function way(string $driver, array $row): ?array
    {
        $token = match (trim((string) ($row['type'] ?? ''))) {
            'x-ui_single' => self::threeXuiToken($row),
            'pasarguard', 'pasargard' => self::pasarGuardToken($row),
            'rebecca' => Cell::text($row['api_key'] ?? null),
            'remnawave' => Cell::text($row['remna_api_token'] ?? null),
            default => null,
        };
        $username = Cell::text($row['username_panel'] ?? null);
        $password = Cell::text($row['password_panel'] ?? null);

        return match (true) {
            $token !== null => [PanelCredentials::MODE => AuthMode::Token->value, 'api_token' => $token],
            !in_array($driver, self::TOKEN_ONLY, true) && $username !== null && $password !== null => [PanelCredentials::MODE => AuthMode::Password->value, 'username' => $username, 'password' => $password],
            default => null,
        };
    }

    /** @param array<string, ?string> $row */
    private static function open(array $row): bool
    {
        return strtolower(trim((string) ($row['status'] ?? ''))) !== self::CLOSED;
    }

    /**
     * Whether Faoxima sold an extra on a panel's services (its `extravolume`, `timeextra` feature()).
     *
     * @param array<string, ?string> $row
     */
    private function sells(array $row, string $kind, Config $config): bool
    {
        return isset(self::FEATURES[$kind]) && $kind !== 'category' && self::feature($row, $kind, $config);
    }

    /**
     * A switch of Faoxima's as it reads it for a panel (PanelFeatures::panel_feature_enabled()): the panel's own when
     * its `shop_features` name it, else the shop's setting, on only when it says the word that is.
     *
     * @param array<string, ?string> $row
     */
    private static function feature(array $row, string $kind, Config $config): bool
    {
        [$feature, $scope, $setting, $on] = self::FEATURES[$kind];
        $own = json_decode((string) ($row['shop_features'] ?? ''), true);
        if (is_array($own) && array_key_exists($feature, $own) && is_scalar($own[$feature])) {
            return (string) $own[$feature] === '1';
        }

        return $config->get($scope, $setting) === $on;
    }

    /**
     * Faoxima's free tests on a panel (testSettings()): switched on (`TestAccount`), its terms — none it refused —, and
     * counted from the first connection unless `on_hold_test` is 0 (its drivers' rule).
     *
     * @param array<string, ?string> $row
     * @return array{test_enabled: bool, test_traffic_mb: int, test_duration_hours: int, test_on_hold: bool}|null
     */
    private static function test(array $row): ?array
    {
        $settings = self::testSettings($row);

        return $settings['mode'] === 'invalid' ? null : [
            'test_enabled' => trim((string) ($row['TestAccount'] ?? '')) === self::TESTS_ON,
            'test_traffic_mb' => $settings['mb'],
            'test_duration_hours' => $settings['hours'],
            'test_on_hold' => Cell::text($row['on_hold_test'] ?? null) !== self::NOT_ON_HOLD,
        ];
    }

    /**
     * An old-style test term (TestAccountPolicy::rx_test_legacy_number()): its digits up to `$most`, 0 for unlimited, and
     * Faoxima's default for anything else.
     */
    private static function legacyTerm(?string $raw, int $default, int $most): int
    {
        $raw = trim((string) $raw);

        return $raw === '' || !ctype_digit($raw) || strlen($raw) > 9 ? $default : min((int) $raw, $most);
    }

    /** A whole number of `test_settings` within its bounds, as Faoxima reads one (an int, or digits); null for any other. */
    private static function within(mixed $value, int $least, int $most): ?int
    {
        $int = match (true) {
            is_int($value) => $value,
            is_string($value) && $value !== '' && ctype_digit($value) && strlen($value) <= 9 => (int) $value,
            default => null,
        };

        return $int !== null && $int >= $least && $int <= $most ? $int : null;
    }

    /**
     * 3x-ui's API token when Faoxima signed in with it (`xui_api_mode` token, or no mode and a token kept); null for the
     * admin's login (legacy).
     *
     * @param array<string, ?string> $row
     */
    private static function threeXuiToken(array $row): ?string
    {
        return trim((string) ($row['xui_api_mode'] ?? '')) === 'legacy' ? null : Cell::text($row['xui_api_token'] ?? null);
    }

    /**
     * PasarGuard's API key unless Faoxima signed in with the admin's login (`pasarguard_auth_mode` password).
     *
     * @param array<string, ?string> $row
     */
    private static function pasarGuardToken(array $row): ?string
    {
        return trim((string) ($row['pasarguard_auth_mode'] ?? '')) === 'password' ? null : Cell::text($row['api_key'] ?? null);
    }
}
