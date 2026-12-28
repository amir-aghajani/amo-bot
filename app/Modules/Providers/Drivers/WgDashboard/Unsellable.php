<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\WgDashboard;

use App\Modules\Providers\Support\Raw;

/**
 * Why the shop sells nothing on one of a WGDashboard's configurations: it is listed as an inbound that is off, with the
 * reason beside its name (label()), and a panel with nothing else is refused at the connection test (hint()).
 */
enum Unsellable
{
    /**
     * AmneziaWG: the panel empties the list of such a tunnel's peers and fills it again every ten seconds
     * (AmneziaConfiguration.getPeers()), while another of its threads runs the jobs: each peer it misses counts against
     * its job, for good, and past ten the job is dropped — its customer has no limit any more. A new peer may be given
     * the address of one that was missing just then, too.
     */
    case Amnezia;
    /** The address the customers' files connect to is one of a private network or of the host itself, or none. */
    case Endpoint;
    /** The panel makes peers with this MTU and then refuses every change of them (Peer.updatePeer()). */
    case Mtu;
    /** The same, of the networks a customer's file routes. */
    case Routes;

    /** The largest MTU the panel lets a peer keep as it is changed. */
    private const MTU_MOST = 1460;

    /**
     * Why nothing is sold on `$tunnel`, by its own settings for its peers and, where it has none, the panel's; null for
     * one that can be sold on. An address that is a name is never judged.
     *
     * @param array<string, mixed> $tunnel A configuration as the panel lists it
     * @param array<string, mixed> $settings The panel's settings for its peers
     */
    public static function of(array $tunnel, array $settings): ?self
    {
        $own = Raw::array(Raw::array($tunnel, 'Info'), 'OverridePeerSettings');
        $setting = static function (string $key, string $panels) use ($own, $settings): string {
            $value = trim(Raw::string($own, $key));

            return $value !== '' ? $value : trim(Raw::string($settings, $panels));
        };

        return match (true) {
            Raw::string($tunnel, 'Protocol') === 'awg' => self::Amnezia,
            self::isInside($setting('PeerRemoteEndpoint', 'remote_endpoint')) => self::Endpoint,
            // Anything but a number is 0 to the panel: none.
            ctype_digit($setting('MTU', 'peer_mtu')) && (int) $setting('MTU', 'peer_mtu') > self::MTU_MOST => self::Mtu,
            $setting('EndpointAllowedIPs', 'peer_endpoint_allowed_ip') === '' => self::Routes,
            default => null,
        };
    }

    /** A word or two beside the inbound's name. */
    public function label(): string
    {
        return match ($this) {
            self::Amnezia => "فروخته نمی‌شود: \u{2068}AmneziaWG\u{2069}",
            self::Endpoint => 'فروخته نمی‌شود: آدرس اتصال داخلی است',
            self::Mtu => "فروخته نمی‌شود: \u{2068}MTU\u{2069} بیشتر از 1460",
            self::Routes => "فروخته نمی‌شود: \u{2068}Endpoint Allowed IPs\u{2069} خالی است",
        };
    }

    /** What the owner does about it. */
    public function hint(): string
    {
        return match ($this) {
            self::Amnezia => "همه تونل‌های این \u{2068}WGDashboard\u{2069} از نوع \u{2068}AmneziaWG\u{2069} هستند یا مشکل دیگری دارند، و فروشگاه روی این پنل فقط تونل \u{2068}WireGuard\u{2069} می‌فروشد: پنل محدودیت حجم و زمان را روی تونل \u{2068}AmneziaWG\u{2069} گم می‌کند. یک \u{2068}Configuration\u{2069} از نوع \u{2068}WireGuard\u{2069} بسازید.",
            self::Endpoint => "آدرسی که \u{2068}WGDashboard\u{2069} در فایل مشتری‌ها می‌نویسد (\u{2068}Peer Remote Endpoint\u{2069}) داخلی یا خالی است و مشتری از بیرون با آن وصل نمی‌شود. در \u{2068}Settings\u{2069} › \u{2068}Peers Settings\u{2069} پنل آن را آدرس عمومی یا دامنه سرور بگذارید، بدون پورت.",
            self::Mtu => "\u{2068}MTU\u{2069} پیش‌فرض \u{2068}Peer\u{2069}ها در \u{2068}WGDashboard\u{2069} بیشتر از 1460 است و پنل اجازه تغییر چنین \u{2068}Peer\u{2069}هایی را نمی‌دهد. در \u{2068}Settings\u{2069} › \u{2068}Peers Settings\u{2069} پنل آن را 1420 بگذارید.",
            self::Routes => "\u{2068}Endpoint Allowed IPs\u{2069} در \u{2068}WGDashboard\u{2069} خالی است و پنل اجازه تغییر چنین \u{2068}Peer\u{2069}هایی را نمی‌دهد. در \u{2068}Settings\u{2069} › \u{2068}Peers Settings\u{2069} پنل آن را \u{2068}0.0.0.0/0\u{2069} بگذارید.",
        };
    }

    /**
     * Whether nobody outside reaches `$endpoint`: none, the host itself, or a literal address of a private or link-local
     * network or of a carrier's NAT (100.64.0.0/10) — one typed with a port too.
     */
    private static function isInside(string $endpoint): bool
    {
        $host = strtolower($endpoint);
        if (preg_match('/^\[([^\]]*)\](?::\d+)?\z/', $host, $parts) === 1 || preg_match('/^([^:]*):\d+\z/', $host, $parts) === 1) {
            $host = $parts[1];
        }
        if ($host === '' || $host === 'localhost') {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $number = ip2long($host);

        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
            || ($number !== false && ($number & 0xFFC00000) === 0x64400000);
    }
}
