<?php

declare(strict_types=1);

namespace App\Modules\Imports\Migrators\MirzaBot;

use App\Modules\Imports\Staging\Staged;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Support\PanelCredentials;

/**
 * MirzaBot's panels (`marzban_panel`), by the name its services and products give them, in its order (`display_order`,
 * then id): which of this shop's connectors speaks to each kind, and the server form's values that add one — its address,
 * its way in as MirzaBot kept it, the connection's options at their defaults (LinePanels). A «فروش دستی» panel holds
 * configs sold by hand, no clients: it is no panel here.
 */
final class Panels
{
    use LinePanels;

    /**
     * The connector each kind is added through (PanelDriver::key()); null for a kind that does not come: one the shop has
     * a connector for but the import does not read yet (LinePanels::NOT_BROUGHT), or one none speaks to — among them
     * alireza_single, which MirzaBot dropped and an old database may still have. Nexora is NX-Panel (so named from its
     * 0.1.0; MirzaBot speaks its API v1, as the connector does); s_ui is one MirzaBot dropped too, its API the connector's.
     * Rebecca, Nexora and S-UI are signed in to with the API key or token MirzaBot kept in `password_panel`; Hiddify with
     * the admin's UUID it kept in `secret_code`.
     */
    private const DRIVERS = [
        'marzban' => 'marzban',
        'x-ui_single' => '3x-ui',
        'marzneshin' => null,
        'hiddify' => 'hiddify',
        'WGDashboard' => null,
        'ibsng' => null,
        'mikrotik' => null,
        'mirza_agent' => null,
        'rebecca' => 'rebecca',
        'nexora' => 'nxpanel',
        'wg_mate' => null,
        'alireza_single' => null,
        's_ui' => 's-ui',
    ];

    /** The connectors MirzaBot reached with the API key or token it kept in `password_panel` alone. */
    private const TOKEN_IN_PASSWORD = ['rebecca', 'nxpanel', 's-ui'];

    /** A panel open to new sales (`status`); every other was closed. */
    private const OPEN = 'active';

    /**
     * Each extra's shop-wide switch (`shop` scope), the word that switches it off, and what MirzaBot seeds it with
     * (db/tables/config.php: extra traffic off, extra days on) — what a database that never kept the row had.
     */
    private const EXTRA_SWITCHES = ['traffic' => ['statusextra', 'offextra', 'offextra'], 'time' => ['statustimeextra', 'offtimeextraa', 'ontimeextraa']];

    /**
     * @param array<string, array<string, ?string>> $rows By name, in MirzaBot's order
     * @param bool $later Whether the database is of a MirzaBot later than its move to 3x-ui's API tokens (0.1.9)
     */
    private function __construct(
        private readonly array $rows,
        private readonly bool $later,
    ) {}

    /**
     * The staged copy's panels (LinePanels::rowsOf()). Whether the bot is later than 0.1.9 its tables say: the edited
     * texts its settings kept from 0.2.x (`setting.text_edit`), or the `config` table its settings moved into in 0.9.3.
     */
    public static function of(Staged $staged): self
    {
        $rows = self::rowsOf($staged);
        $order = static fn(array $row): array => [Cell::whole($row['display_order'] ?? null), Cell::whole($row['id'] ?? null)];
        uasort($rows, static fn(array $a, array $b): int => $order($a) <=> $order($b));
        $later = $staged->count('config') > 0 || array_filter($staged->all('setting'), static fn(array $row): bool => ($row['text_edit'] ?? null) !== null) !== [];

        return new self($rows, $later);
    }

    /**
     * The 3x-ui panels signed in to with an admin's login, as a MirzaBot before 0.1.9 did: 3x-ui's older API, which a
     * panel before v3 speaks — this shop's connector needs v3 or later.
     *
     * @return list<string>
     */
    public function oldThreeXui(): array
    {
        return array_values(array_filter($this->panels(), fn(string $name): bool => trim((string) ($this->rows[$name]['type'] ?? '')) === 'x-ui_single' && !$this->onToken($this->rows[$name])));
    }

    /**
     * Whether MirzaBot signed in to a 3x-ui panel with an API token (in `password_panel`): every one of a MirzaBot since
     * 0.1.9, and any it added with no username (as it adds them since). Before, with the admin's username and password.
     *
     * @param array<string, ?string> $row
     */
    private function onToken(array $row): bool
    {
        return $this->later || Cell::text($row['username_panel'] ?? null) === null;
    }

    /**
     * Its way in: a Hiddify panel's admin UUID (`secret_code`, or the one the address ends with — LinePanels::hiddifyAdmin());
     * a Rebecca, Nexora or S-UI panel's API key or token, or a 3x-ui panel's API token (onToken()), kept in
     * `password_panel`; else the admin's login MirzaBot kept. None for a Hiddify, Rebecca, Nexora or S-UI panel without
     * its key: those connectors take no login from MirzaBot.
     *
     * @param array<string, ?string> $row
     * @return array<string, string>|null
     */
    private function way(string $driver, array $row): ?array
    {
        $username = Cell::text($row['username_panel'] ?? null);
        $password = Cell::text($row['password_panel'] ?? null);
        if ($driver === 'hiddify') {
            $uuid = Cell::text($row['secret_code'] ?? null) ?? self::hiddifyAdmin(rtrim((string) Cell::text($row['url_panel'] ?? null), '/'))[1];

            return $uuid === null ? null : [PanelCredentials::MODE => AuthMode::Token->value, 'api_token' => strtolower($uuid)];
        }

        return match (true) {
            $password !== null && (in_array($driver, self::TOKEN_IN_PASSWORD, true) || ($driver === '3x-ui' && $this->onToken($row))) => [PanelCredentials::MODE => AuthMode::Token->value, 'api_token' => $password],
            in_array($driver, self::TOKEN_IN_PASSWORD, true) => null,
            $username !== null && $password !== null => [PanelCredentials::MODE => AuthMode::Password->value, 'username' => $username, 'password' => $password],
            default => null,
        };
    }

    /** @param array<string, ?string> $row */
    private static function open(array $row): bool
    {
        $status = strtolower(trim((string) ($row['status'] ?? '')));

        return $status === '' || $status === self::OPEN;
    }

    /**
     * Whether MirzaBot sold an extra: its shop-wide switch, which hides the extra's button only once it is the word that
     * switches it off (index.php's service menu), its seed where it kept none — with no settings staged at all, nothing
     * tells it was sold.
     *
     * @param array<string, ?string> $row
     */
    private function sells(array $row, string $kind, Config $config): bool
    {
        [$name, $off, $seed] = self::EXTRA_SWITCHES[$kind];

        return $config->any() && ($config->get(Config::SHOP, $name) ?? $seed) !== $off;
    }

    /**
     * MirzaBot's free tests on a panel: switched on (`TestAccount`), its traffic in MB (`val_usertest`) and hours
     * (`time_usertest`), as MirzaBot makes a test of them, and counted from the first connection unless `on_hold_test`
     * is 0 (its drivers' rule; blank, its default, 1).
     *
     * @param array<string, ?string> $row
     * @return array{test_enabled: bool, test_traffic_mb: int, test_duration_hours: int, test_on_hold: bool}
     */
    private static function test(array $row): array
    {
        return [
            'test_enabled' => trim((string) ($row['TestAccount'] ?? '')) === self::TESTS_ON,
            'test_traffic_mb' => Cell::whole($row['val_usertest'] ?? null),
            'test_duration_hours' => Cell::whole($row['time_usertest'] ?? null),
            'test_on_hold' => Cell::text($row['on_hold_test'] ?? null) !== self::NOT_ON_HOLD,
        ];
    }
}
