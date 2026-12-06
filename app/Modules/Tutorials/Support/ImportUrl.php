<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Support;

use App\Support\Validation;

/**
 * A guide's `import_url` (the mini app's «اتصال سریع»): the address that hands an app a subscription link, a template the
 * mini app fills — `{link}` the link as it is, `{link_encoded}` URL-encoded, `{name}` the service's name URL-encoded; one
 * that ends in `#{name}` drops that end when the link has a `#` of its own. It opens an app by its own scheme, so a page's
 * schemes (javascript, data…), the system's handlers, any that starts or installs another app and a proxy's config are
 * never one, and its own words hold no other address than the link it hands over. The bot does not use it.
 */
final class ImportUrl
{
    /** Its longest. */
    public const MAX = 512;

    /** What it must start with: an app's scheme (`v2rayng:`, `happ:`). */
    private const SCHEME = '/^([a-z][a-z0-9+.-]{1,31}):/D';

    /**
     * Schemes that are no VPN app's, never one whatever the shop writes — the panels', the mini app's and its bridge
     * page's own list too (resources/panel/src/lib/import-address.ts, which ImportUrlTest holds this to, and
     * lib/import-address.test the bridge page's copy): what runs a script, reads the device's files or is no app's
     * address (a browser's own pages, Java's and Windows' archives and help files); what starts or installs any app (an Android intent or app link, iOS's app
     * installs, App Store and shortcuts, Java's jnlp, a shell); the system's searches, help, manual pages and settings;
     * network shares and file servers, remote logins; the system's own handlers — mail, texts, calls, Telegram, the app
     * store, calendars; a proxy's own config (vless, vmess, ss, trojan…), which is no app's address but the server it would
     * connect to.
     */
    private const REFUSED_SCHEMES = [
        'javascript', 'data', 'vbscript', 'file', 'blob', 'about', 'view-source',
        'chrome', 'chrome-extension', 'edge', 'microsoft-edge', 'moz-extension', 'resource', 'res', 'jar', 'mhtml', 'mk', 'its', 'content',
        'intent', 'android-app', 'itms', 'itms-apps', 'itms-services', 'shortcuts', 'workflow', 'jnlp', 'shell',
        'search', 'search-ms', 'help', 'x-man-page', 'app-settings', 'prefs',
        'smb', 'afp', 'nfs', 'ftp', 'ftps', 'sftp', 'ssh', 'telnet', 'vnc', 'rdp',
        'mailto', 'sms', 'tel', 'callto', 'facetime', 'facetime-audio', 'sip', 'webcal', 'tg', 'market',
        'vless', 'vmess', 'ss', 'ssr', 'trojan', 'tuic', 'hysteria', 'hysteria2', 'hy2', 'wireguard', 'wg', 'socks', 'socks4', 'socks5',
        'juicity', 'naive', 'naive+https', 'naive+quic', 'anytls', 'shadowtls', 'brook', 'mieru',
    ];

    /**
     * Every scheme that starts with one of them is refused too: Windows' own handlers (ms-settings:, ms-appinstaller:,
     * ms-its:, ms-word:…) and Apple's (x-apple.systempreferences:, x-apple-reminder:…).
     */
    private const REFUSED_PREFIXES = ['ms-', 'x-apple'];

    /** The placeholders it may hold. */
    private const PLACEHOLDERS = ['link', 'link_encoded', 'name'];

    /** What is wrong with a template, worded for the admin, or null when it is fine. */
    public static function problem(string $template): ?string
    {
        if (mb_strlen($template) > self::MAX) {
            return Validation::tooLong('آدرس اتصال سریع', self::MAX);
        }
        if (preg_match('/[\s\p{Cc}]/u', $template) === 1) {
            return 'آدرس اتصال سریع فاصله یا نویسه نامرئی ندارد؛ آن را بدون فاصله بنویسید.';
        }
        if (preg_match(self::SCHEME, $template, $scheme) !== 1 || self::refused($scheme[1])) {
            return 'آدرس اتصال سریع با نام برنامه شروع می‌شود؛ مثلا v2rayng://install-sub?url={link_encoded}#{name} یا happ://add/{link}.';
        }
        preg_match_all('/\{([^{}]*)\}/', $template, $placeholders);
        foreach ($placeholders[1] as $placeholder) {
            if (!in_array($placeholder, self::PLACEHOLDERS, true)) {
                return "{{$placeholder}} در آدرس اتصال سریع شناخته نیست؛ فقط {link}، {link_encoded} و {name} پر می‌شوند.";
            }
        }
        if (!in_array('link', $placeholders[1], true) && !in_array('link_encoded', $placeholders[1], true)) {
            return 'آدرس اتصال سریع باید {link} یا {link_encoded} را داشته باشد؛ لینک اشتراک جای آن می‌نشیند.';
        }
        if (self::holdsAddress($template)) {
            return 'آدرس اتصال سریع جز لینک اشتراک آدرس دیگری (مثل vless:// یا https://) ندارد؛ لینک فقط جای {link} یا {link_encoded} می‌نشیند.';
        }

        return null;
    }

    /**
     * Whether a template's own words — its placeholders and the `scheme:` or `scheme://` it starts with apart — hold
     * another address (`://`: a proxy's config, another link), as written or decoded once, twice or three times as an app
     * may decode a parameter (the panel's import-address.ts and the bridge page hold the same rule). The subscription link
     * is the one address it hands over.
     */
    private static function holdsAddress(string $template): bool
    {
        $words = preg_replace(['/^[a-z][a-z0-9+.-]*:(\/\/)?/i', '/\{(link_encoded|link|name)\}/'], ['', ' '], $template) ?? $template;
        for ($round = 0; $round < 3; $round++) {
            if (str_contains($words, '://')) {
                return true;
            }
            $words = preg_replace_callback('/%([0-7][0-9a-f])/i', static fn(array $escape): string => chr((int) hexdec($escape[1])), $words) ?? $words;
        }

        return str_contains($words, '://');
    }

    /** Whether an import address may never have the scheme: a page's, a system handler's, one that starts any app. */
    private static function refused(string $scheme): bool
    {
        foreach (self::REFUSED_PREFIXES as $prefix) {
            if (str_starts_with($scheme, $prefix)) {
                return true;
            }
        }

        return in_array($scheme, self::REFUSED_SCHEMES, true);
    }
}
