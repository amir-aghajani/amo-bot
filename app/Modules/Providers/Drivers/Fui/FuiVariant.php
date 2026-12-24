<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Fui;

use App\Modules\Providers\Drivers\Sui\SuiApiException;
use App\Modules\Providers\Drivers\Sui\SuiConfig;
use App\Modules\Providers\Drivers\Sui\SuiVariant;
use Random\Randomizer;

/**
 * F-UI (rahaanet2025/f-ui) as the S-UI connector speaks to it, read at commit fc3b2d0: its patches on S-UI 1.6.11 (commit
 * 6c0724a), as tag v1.6.11.0 has them too — the source of both reports itself as 1.6.10.5 —, and at tag v1.6.10.5, the
 * same patches on S-UI 1.6.10 (44a3f59).
 *
 * F-UI is an S-UI release with patches: the same API, client row, subscription link and rules of a save. What it does
 * otherwise, for the shop, is here: its own version numbers (S-UI's and a fourth part); a setting S-UI has not, which
 * tells the two apart; three protocols with a login of each client's own (mieru, mtproto — a Telegram proxy —, and
 * trusttunnel), and three with one key for everyone (sudoku, cottendns, soar); and a Telegram proxy's link, which is a
 * web address there.
 *
 * A client's `iranRule` (F-UI's routing of Iranian sites for that client) needs nothing here: it is a column of the row,
 * which a change sends back whole.
 */
final class FuiVariant extends SuiVariant
{
    public const NAME = 'F-UI';

    /**
     * The oldest F-UI the shop works with: 1.6.10.4 gives Hiddify plain links, without TrustTunnel (it reads no `tt://`),
     * and releases are built over under their number, so an early build of it may lack OWN_SETTING.
     */
    public const FLOOR = '1.6.10.5';

    /**
     * The protocols one key opens for everyone (InboundService::isAttachable()). F-UI lets a client be put on one, so that
     * its subscription carries the link, but its core knows no users there: their traffic is counted for no one, and a
     * client switched off, out of quota, past its end or deleted keeps connecting with the key it has.
     */
    private const ONE_KEY = ['sudoku', 'cottendns', 'soar'];

    /** The server's Iran routing of domains: a setting only F-UI's code answers with. */
    private const OWN_SETTING = 'fuiIranDomains';

    /** The length of the mieru and trusttunnel passwords F-UI's page makes. */
    private const PASSWORD_LENGTH = 16;

    private const ALPHABET = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /** How F-UI writes a Telegram proxy's link (util/fuiTelegram.go), and how its page opens it in Telegram. */
    private const TELEGRAM_WEB = 'https://t.me/proxy?';
    private const TELEGRAM_APP = 'tg://proxy?';

    private const HINT_TOO_OLD = "فروشگاه با \u{2068}F-UI\u{2069} نسخه \u{2068}" . self::FLOOR . "\u{2069} و بالاتر کار می‌کند و این پنل قدیمی‌تر است یا نسخه‌اش را نگفت؛ آخرین نسخه را نصب کنید.";
    private const HINT_ANOTHER = "این پنل، \u{2068}F-UI\u{2069} شناخته نشد. اگر پنل شما \u{2068}S-UI\u{2069} است، سرور را با نوع «\u{2068}S-UI\u{2069}» اضافه کنید؛ اگر \u{2068}F-UI\u{2069} است، آخرین نسخه آن را نصب کنید.";

    public function name(): string
    {
        return self::NAME;
    }

    public function floor(): string
    {
        return self::FLOOR;
    }

    /**
     * F-UI told from S-UI first, by the server's Iran routing among its settings (OWN_SETTING), then its version held to the
     * floor. The panel's code answers `settings` with only the keys it knows itself (SettingService::GetAllSetting()), so
     * a database that came from F-UI does not make an S-UI pass for one.
     */
    public function check(\Closure $version, \Closure $settings): void
    {
        if (!array_key_exists(self::OWN_SETTING, $settings())) {
            throw new SuiApiException('GET', 'settings', 200, "the panel is not F-UI: its settings have none of F-UI's own", self::HINT_ANOTHER, self::NAME);
        }
        $this->holdToFloor($version());
    }

    protected function tooOld(string $version): SuiApiException
    {
        return new SuiApiException('GET', 'status', 200, $version !== '' ? self::NAME . " {$version} is older than " . self::FLOOR : self::NAME . ' did not say its version', self::HINT_TOO_OLD, self::NAME);
    }

    /**
     * S-UI's 15 sets and F-UI's three (own()): without its set, a client is left out of an inbound of that protocol,
     * silently, until the panel's next start gives it one.
     */
    public function credentials(string $name): array
    {
        return SuiConfig::fresh($name) + self::own($name);
    }

    /**
     * F-UI's own sets a client lacks — one made as an S-UI's, or through the API since the panel's last start — added, all
     * else as it was. A set that is null counts as lacking: the panel puts no such client on an inbound, and its start
     * takes the key for a set, so it would never give one.
     */
    public function completed(array $config, string $name): array
    {
        return array_replace($config, array_filter(self::own($name), static fn(string $protocol): bool => !isset($config[$protocol]), ARRAY_FILTER_USE_KEY));
    }

    /**
     * Fresh credentials for the protocols F-UI adds, as its own page makes them (frontend/src/types/clients.ts).
     *
     * @return array<string, array<string, string>>
     */
    private static function own(string $name): array
    {
        $random = new Randomizer(); // the system's secure generator

        return [
            'mieru' => ['username' => $name, 'password' => $random->getBytesFromString(self::ALPHABET, self::PASSWORD_LENGTH)],
            'mtproto' => ['name' => $name, 'secret' => bin2hex(random_bytes(16))],
            'trusttunnel' => ['username' => $name, 'password' => $random->getBytesFromString(self::ALPHABET, self::PASSWORD_LENGTH)],
        ];
    }

    /** Those the panel lists clients on, but the protocols with one key for everyone (ONE_KEY): nothing sold there ends. */
    public function takesClients(array $inbound): bool
    {
        return parent::takesClients($inbound) && !in_array($inbound['type'] ?? null, self::ONE_KEY, true);
    }

    /**
     * A Telegram proxy's link as the one Telegram opens itself, as F-UI's page gives it: written as a web address, it
     * would be taken for a page or a subscription, never a config (ConfigLinks::clean()).
     */
    public function config(string $uri): string
    {
        return str_starts_with($uri, self::TELEGRAM_WEB) ? self::TELEGRAM_APP . substr($uri, strlen(self::TELEGRAM_WEB)) : $uri;
    }
}
