<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Support\Defaults;
use App\Modules\Tutorials\Support\ImportUrl;
use Tests\HttpTestCase;

/**
 * Every shop starts with the default «آموزش»: an agent's as the owner approves them and their shop opens — once: a shop
 * that opens again keeps what its agent made of it. The defaults' quick-connect addresses are ones the editors take.
 */
final class NewShopTutorialsTest extends HttpTestCase
{
    public function testAnAgentsShopOpensWithTheDefaults(): void
    {
        $this->loginAsAdmin();
        $this->agencyProgram();
        $level = $this->agencyLevel();
        $customer = $this->customer(['username' => 'ali']);
        $request = $this->agencyRequest($customer);

        $approved = $this->postJson("/api/admin/agency/requests/{$request->id}/approve", ['level_id' => $level->id, 'credit_limit' => '0']);
        self::assertSame(200, $approved->getStatusCode(), (string) $approved->getBody());

        $bot = Bot::query()->where('user_id', $customer->id)->sole();
        $theirs = CurrentBot::run($bot, static fn(): array => TutorialPlatform::query()->with('guides')->oldest('sort')->get()
            ->map(static fn(TutorialPlatform $platform): array => [$platform->name, $platform->guides->pluck('title')->all()])->all());
        self::assertSame(array_map(static fn(array $platform): array => [$platform['name'], array_column($platform['guides'], 'title')], Defaults::platforms()), $theirs);
        self::assertSame(12, CurrentBot::run($bot, static fn(): int => TutorialGuide::query()->count()));
        self::assertSame(4, TutorialPlatform::query()->count(), 'the main shop\'s own stay as they were');
    }

    public function testEveryDefaultQuickConnectAddressIsOneTheEditorsTake(): void
    {
        $templates = [];
        foreach (Defaults::platforms() as $platform) {
            foreach ($platform['guides'] as $guide) {
                if ($guide['import_url'] !== null) {
                    $templates[$guide['title']] = $guide['import_url'];
                    self::assertNull(ImportUrl::problem($guide['import_url']), $guide['title']);
                }
            }
        }

        self::assertSame([
            'v2rayNG' => 'v2rayng://install-sub?url={link_encoded}#{name}',
            'Happ' => 'happ://add/{link}',
            'Hiddify' => 'hiddify://import/{link}#{name}',
            'Streisand' => 'streisand://import/{link}#{name}',
        ], $templates, 'today\'s apps exactly; v2rayN takes none');
    }
}
