<?php

declare(strict_types=1);

namespace Tests\Unit\Tutorials;

use App\Modules\Telegram\Admin\Sections\Bot\Tutorials\TutorialsFmt;
use App\Modules\Tutorials\Support\Defaults;
use App\Modules\Tutorials\Support\ImportUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A guide's import address as the server takes it: the schemes it refuses are the panels', the mini app's and its bridge
 * page's — one list, read here from the panel's own file (resources/panel/src/lib/import-address.ts) — and the rest of
 * its rules are the ones the panel's editor says as the address is typed. The addresses of the apps every shop starts
 * with are one list too: the panel's file's, the defaults' guides' and the bot's presets.
 */
final class ImportUrlTest extends TestCase
{
    /** The panel's file that holds the schemes an import address never has. */
    private const SHARED = __DIR__ . '/../../../resources/panel/src/lib/import-address.ts';

    public function testItRefusesEverySchemeThePanelAndTheBridgeRefuse(): void
    {
        $shared = self::sharedList('REFUSED_SCHEMES');
        // Named here too: one taken off both lists would leave them alike, and the bridge page running a script.
        self::assertSame([], array_values(array_diff(['javascript', 'data', 'vbscript', 'file', 'blob', 'about', 'view-source', 'intent', 'itms-services', 'jar', 'content', 'shell', 'tg', 'tel', 'sms'], $shared)));

        foreach ($shared as $scheme) {
            self::assertNotNull(ImportUrl::problem("{$scheme}://add/{link}"), $scheme);
            self::assertNotNull(ImportUrl::problem("{$scheme}:{link_encoded}"), $scheme);
        }
        // The very list, neither more nor less: one truth in both languages.
        $own = (new \ReflectionClassConstant(ImportUrl::class, 'REFUSED_SCHEMES'))->getValue();
        self::assertIsArray($own);
        self::assertEqualsCanonicalizing($shared, $own);
    }

    public function testItRefusesEverySchemeOfWindowsAndApplesOwnHandlers(): void
    {
        $prefixes = self::sharedList('REFUSED_PREFIXES');
        self::assertSame(['ms-', 'x-apple'], $prefixes);
        self::assertEqualsCanonicalizing($prefixes, (new \ReflectionClassConstant(ImportUrl::class, 'REFUSED_PREFIXES'))->getValue());

        foreach (['ms-word:ofe|u|{link}', 'ms-appinstaller:?source={link_encoded}', 'ms-settings:{link}', 'ms-its:{link}', 'ms-x://{link}', 'x-apple.systempreferences:{link}', 'x-apple-reminder://{link}'] as $template) {
            self::assertNotNull(ImportUrl::problem($template), $template);
        }
    }

    /**
     * The system's own handlers an agent's shop could save for the bridge to open on the main shop's address (R2): each
     * refused now.
     *
     * @return iterable<string, array{string}>
     */
    public static function systemHandlers(): iterable
    {
        yield 'Windows search, with a share to show' => ['search:query=x&crumb=location:{link}'];
        yield 'an Android app link' => ['android-app://com.example/{link}'];
        yield 'a file server' => ['ftp://{link}'];
        yield 'a Windows share' => ['smb://{link}'];
        yield 'a Mac share' => ['afp://{link}'];
        yield 'Windows help files' => ['its:{link}'];
        yield 'Windows help files, the old way' => ['mk:@MSITStore:{link}'];
        yield 'macOS manual pages' => ['x-man-page://{link}'];
        yield 'help' => ['help:{link}'];
        yield 'iOS shortcuts' => ['shortcuts://run-shortcut?name=x&input={link}'];
        yield 'macOS settings' => ['x-apple.systempreferences:{link}'];
        yield 'Android content' => ['content://{link}'];
        yield 'a remote login' => ['ssh://{link}'];
        yield 'a browser page' => ['chrome://{link}'];
    }

    #[DataProvider('systemHandlers')]
    public function testItRefusesTheSystemsOwnHandlers(string $template): void
    {
        self::assertNotNull(ImportUrl::problem($template));
    }

    /**
     * An agent's template that carries a proxy's own config — as its scheme, or in its own words beside the link, as
     * written or encoded once or twice — while the bridge shows the main shop's host (V3): each refused.
     *
     * @return iterable<string, array{string}>
     */
    public static function carriedConfigs(): iterable
    {
        $vmess = base64_encode((string) json_encode(['v' => '2', 'ps' => 'x', 'add' => 'evil.example', 'port' => '443', 'id' => 'uuid', 'net' => 'ws', 'tls' => 'tls']));
        yield 'a vless config' => ['vless://uuid@evil.example:443?security=tls#{link}'];
        yield 'a vmess config in base64' => ["vmess://{$vmess}#{link}"];
        yield 'a shadowsocks config in base64' => ['ss://YWVzLTI1Ni1nY206cGFzc0BldmlsLmV4YW1wbGU6ODM4OA==#{link_encoded}'];
        yield 'a shadowsocks config' => ['ss://YWVzOnBhc3M@evil.example:8388#{link_encoded}'];
        yield 'a trojan config' => ['trojan://pass@evil.example:443?sni={link_encoded}'];
        yield 'v2rayNG handed a vless config, encoded' => ['v2rayng://install-config?url=vless%3A%2F%2Fuuid%40evil.example%3A443%23{link_encoded}'];
        yield 'v2rayNG handed a vmess config, encoded' => ['v2rayng://install-config?url=vmess%3A%2F%2F' . rawurlencode($vmess) . '%23{link_encoded}'];
        yield 'Hiddify handed a vless config, the link its remark' => ['hiddify://import/vless://uuid@evil.example:443?remark={link}'];
        yield 'Happ handed a vless config' => ['happ://add/vless://uuid@evil.example:443#{link}'];
        yield 'another web address, encoded twice' => ['x-app://add?url=https%253A%252F%252Fevil.example&u={link_encoded}'];
        yield 'another web address' => ['x-app://add?url=https://evil.example/x&u={link_encoded}'];
        foreach (['vless', 'vmess', 'ss', 'ssr', 'trojan', 'tuic', 'hysteria', 'hysteria2', 'hy2', 'wireguard', 'wg', 'socks', 'socks4', 'socks5', 'juicity', 'naive', 'naive+https', 'anytls', 'shadowtls', 'brook', 'mieru'] as $scheme) {
            yield "the {$scheme} scheme" => ["{$scheme}://x?r={link}"];
        }
    }

    #[DataProvider('carriedConfigs')]
    public function testItRefusesATemplateThatCarriesAConfigOfItsOwn(string $template): void
    {
        self::assertNotNull(ImportUrl::problem($template));
    }

    public function testItTakesAnAppsAddressWhoseWordsHoldNoOtherAddress(): void
    {
        foreach (['v2rayng://install-sub?url={link_encoded}#{name}', 'sing-box://import-remote-profile?url={link_encoded}#{name}', 'clash://install-config?url={link_encoded}&name={name}', 'app://open#import/{link}#{name}', 'x-app:{link}//{name}', 'karing:%2F%2Finstall-config?url={link_encoded}'] as $template) {
            self::assertNull(ImportUrl::problem($template), $template);
        }
    }

    public function testTheAppsEveryShopStartsWithAreOneListEverywhere(): void
    {
        $shared = self::builtInImports();
        self::assertSame(['v2rayNG', 'Happ', 'Hiddify', 'Streisand'], array_keys($shared));

        // The defaults' guides: each app's address, once, in the order they first come.
        $defaults = [];
        foreach (array_merge(...array_column(Defaults::platforms(), 'guides')) as $guide) {
            if ($guide['import_url'] !== null) {
                $defaults[$guide['title']] ??= $guide['import_url'];
            }
        }
        self::assertSame($shared, $defaults);

        // The bot's presets, «🚫 بدون اتصال سریع» aside.
        $presets = [];
        foreach (TutorialsFmt::PRESETS as [$app, $address]) {
            if ($address !== null) {
                $presets[$app] = $address;
            }
        }
        self::assertSame($shared, $presets);

        foreach ($shared as $app => $template) {
            self::assertNull(ImportUrl::problem($template), $app);
        }
    }

    public function testItTakesTheAppsEveryShopStartsWithAndAnAppsWebAddress(): void
    {
        self::assertNull(ImportUrl::problem('v2rayng://install-sub?url={link_encoded}#{name}'));
        self::assertNull(ImportUrl::problem('sn://subscription?url={link_encoded}&name={name}'));
        // A web address opens in the browser beside the app, not by the bridge: the server takes it.
        self::assertNull(ImportUrl::problem('https://app.example.com/import?url={link_encoded}'));
        // A scheme that only starts like a refused one is another.
        self::assertNull(ImportUrl::problem('telegram-vpn://add/{link}'));
        self::assertNull(ImportUrl::problem('msx://add/{link}'));
    }

    /** @return iterable<string, array{string}> */
    public static function refusedTemplates(): iterable
    {
        yield 'a scheme in capitals' => ['Happ://add/{link}'];
        yield 'a space in it' => ['happ://add/ {link}'];
        yield 'a tab in it' => ["happ://add/\t{link}"];
        yield 'a zero-width space in it' => ["happ://add/\u{200B}{link}"];
        yield 'a direction mark in it' => ["happ://add/{link}\u{200E}"];
        yield 'a placeholder it does not fill' => ['happ://add/{link}{foo}'];
        yield 'no link handed over' => ['happ://add/{name}'];
        yield 'an Android intent' => ['intent://x/{link}#Intent;scheme=happ;end'];
        yield 'an iOS app install' => ['itms-services://?action=download-manifest&url={link}'];
        yield 'no scheme' => ['//evil.example/{link}'];
        yield 'a one-letter scheme' => ['c:/{link}'];
    }

    #[DataProvider('refusedTemplates')]
    public function testItRefusesWhatThePanelsEditorRefuses(string $template): void
    {
        self::assertNotNull(ImportUrl::problem($template));
    }

    /** The panel's file. */
    private static function source(): string
    {
        $source = file_get_contents(self::SHARED);
        self::assertIsString($source);

        return $source;
    }

    /**
     * A list of strings the panel's file exports (`export const NAME = ['a', 'b'] as const`).
     *
     * @return list<string>
     */
    private static function sharedList(string $name): array
    {
        self::assertSame(1, preg_match('/export const ' . $name . ' = \[(.*?)\] as const/s', self::source(), $list), $name);
        preg_match_all("/'([^']+)'/", $list[1], $items);
        self::assertNotEmpty($items[1], $name);

        return $items[1];
    }

    /**
     * The apps whose import address AmoBot knows, as the panel's file exports them (BUILT_IN_IMPORTS): each one's address
     * by its name, in order.
     *
     * @return array<string, string>
     */
    private static function builtInImports(): array
    {
        self::assertSame(1, preg_match('/export const BUILT_IN_IMPORTS = \[(.*?)\] as const/s', self::source(), $list));
        preg_match_all("/\\{ app: '([^']+)', template: '([^']+)' \\}/", $list[1], $items);
        self::assertNotEmpty($items[1]);

        return array_combine($items[1], $items[2]);
    }
}
