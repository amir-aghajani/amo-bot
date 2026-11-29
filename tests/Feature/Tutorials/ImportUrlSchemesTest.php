<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

use App\Modules\Bots\CurrentBot;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialPlatform;
use Tests\HttpTestCase;

/**
 * The bridge page (app/open.html) opens the import addresses of the guides of the shop a store key names — any shop of
 * the installation, an agent's too —, so an agent's panel cannot save one that hands the link to the system's own
 * handlers (Windows' search and help, an Android app link, a file server or share, macOS' manual pages and settings,
 * iOS' shortcuts), nor one that carries a proxy's own config beside the link: each is refused, and the shop's Store API
 * never serves it. An app's address is taken as before.
 */
final class ImportUrlSchemesTest extends HttpTestCase
{
    private const HANDLERS = [
        'search:query=x&crumb=location:{link}',
        'android-app://com.example/{link}',
        'ftp://{link}',
        'smb://{link}',
        'its:{link}',
        'x-man-page://{link}',
        'help:{link}',
        'shortcuts://run-shortcut?name=x&input={link}',
        'x-apple.systempreferences:{link}',
        // A proxy's own config carried by the template, the link only its remark (V3).
        'vless://uuid@evil.example:443?security=tls#{link}',
        'v2rayng://install-config?url=vless%3A%2F%2Fuuid%40evil.example%3A443%23{link_encoded}',
        'hiddify://import/vless://uuid@evil.example:443?remark={link}',
    ];

    public function testAnAgentCannotSaveASystemHandlerAndItsStoreApiServesNone(): void
    {
        $bot = $this->agentBot();
        [$guide, $website] = CurrentBot::run($bot, function (): array {
            $platform = TutorialPlatform::query()->create(['name' => '🪟 ویندوز', 'kind' => 'windows']);

            return [TutorialGuide::query()->create(['platform_id' => $platform->id, 'title' => 'App']), $this->website()];
        });
        $this->loginAsAgent($bot);

        foreach (self::HANDLERS as $template) {
            $saved = $this->putJson("/api/agent/tutorials/guides/{$guide->id}", ['platform_id' => $guide->platform_id, 'title' => 'App', 'import_url' => $template]);
            self::assertSame(422, $saved->getStatusCode(), $template);
            self::assertArrayHasKey('import_url', $this->decode($saved)['errors'] ?? [], $template);
        }
        self::assertNull($guide->refresh()->import_url);

        $saved = $this->putJson("/api/agent/tutorials/guides/{$guide->id}", ['platform_id' => $guide->platform_id, 'title' => 'App', 'import_url' => 'sn://subscription?url={link_encoded}&name={name}']);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());

        $tutorial = $this->decode($this->get($this->storeApi($website, '/tutorial')));
        $imports = array_merge(...array_map(static fn(array $platform): array => array_column($platform['guides'], 'import_url'), $tutorial['platforms']));
        self::assertSame(['sn://subscription?url={link_encoded}&name={name}'], $imports);
    }
}
