<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

use App\Modules\Bots\CurrentBot;
use App\Modules\Tutorials\Enums\PlatformKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\DefaultTutorials;
use App\Modules\Tutorials\Support\Defaults;
use App\Modules\Tutorials\Support\Limits;
use Tests\DatabaseTestCase;

/**
 * The default «آموزش» a shop starts with: the main shop's from a fresh install, an agent's put in by DefaultTutorials, and
 * «بازگرداندن پیش‌فرض‌ها» adding back what a shop lacks by name and title — never changing, moving or deleting what it
 * has, and never past the limits.
 */
final class DefaultTutorialsTest extends DatabaseTestCase
{
    public function testAFreshInstallGivesTheMainShopTheDefaults(): void
    {
        self::assertSame(self::defaults(), $this->tutorials());
        self::assertSame(['platforms' => 0, 'guides' => 0], $this->seed(), 'nothing is missing');
    }

    public function testAnAgentsShopGetsTheDefaultsOnce(): void
    {
        $bot = $this->agent()->ownBot;
        self::assertNotNull($bot);

        self::assertSame(['platforms' => 4, 'guides' => 12], CurrentBot::run($bot, fn(): array => $this->seed()));
        self::assertSame(['platforms' => 0, 'guides' => 0], CurrentBot::run($bot, fn(): array => $this->seed()), 'run again, it adds nothing');

        self::assertSame(self::defaults(), CurrentBot::run($bot, fn(): array => $this->tutorials()));
        self::assertSame(self::defaults(), $this->tutorials(), 'the main shop\'s stay its own');
        self::assertSame(PlatformKind::Android, CurrentBot::run($bot, static fn(): ?PlatformKind => TutorialPlatform::query()->oldest('sort')->first()?->kind));
        self::assertSame([['label' => 'Google Play', 'url' => 'https://play.google.com/store/apps/details?id=com.v2ray.ang'], ['label' => 'GitHub', 'url' => 'https://github.com/2dust/v2rayNG/releases']], CurrentBot::run($bot, static fn(): ?array => TutorialGuide::query()->where('title', 'v2rayNG')->first()?->links));
    }

    public function testWhatTheShopLacksIsAddedBackAfterItsOwnAndWhatItHasStaysAsItIs(): void
    {
        $android = TutorialPlatform::query()->where('name', '🤖 اندروید')->firstOrFail();
        $android->guides()->where('title', 'Happ')->delete();
        $android->guides()->where('title', 'v2rayNG')->update(['body' => 'متن خودم', 'is_active' => false, 'sort' => 9]);
        TutorialPlatform::query()->where('name', '💻 ویندوز')->delete();
        TutorialPlatform::query()->where('name', '🍎 مک')->update(['name' => 'مک']);
        TutorialPlatform::query()->create(['name' => '📺 تلویزیون', 'kind' => PlatformKind::Tv, 'sort' => 5]);

        self::assertSame(['platforms' => 2, 'guides' => 1 + 3 + 3], $this->seed());

        self::assertSame(['🤖 اندروید', '🍏 آیفون و آیپد', 'مک', '📺 تلویزیون', '💻 ویندوز', '🍎 مک'], TutorialPlatform::query()->oldest('sort')->oldest('id')->pluck('name')->all(), 'the missing ones after the shop\'s own, by name');
        $guides = $android->guides()->get()->keyBy('title');
        self::assertSame(['Hiddify', 'v2rayNG', 'Happ'], $android->guides()->pluck('title')->all(), 'a guide it lacked after its own');
        self::assertSame(['متن خودم', false], [$guides['v2rayNG']->body, $guides['v2rayNG']->is_active], 'never overwritten');
        self::assertTrue($guides['Happ']->is_active);
        self::assertSame(['platforms' => 0, 'guides' => 0], $this->seed());
    }

    public function testNothingIsAddedPastTheLimits(): void
    {
        TutorialPlatform::query()->where('name', '🤖 اندروید')->delete();
        foreach (range(1, Limits::PLATFORMS - 3) as $n) {
            TutorialPlatform::query()->create(['name' => "دستگاه {$n}", 'kind' => PlatformKind::Other, 'sort' => 10 + $n]);
        }
        $ios = TutorialPlatform::query()->where('name', '🍏 آیفون و آیپد')->firstOrFail();
        $ios->guides()->where('title', 'Hiddify')->delete();
        foreach (range(1, Limits::GUIDES - 2) as $n) {
            $ios->guides()->create(['title' => "برنامه {$n}", 'sort' => 10 + $n]);
        }

        self::assertSame(['platforms' => 0, 'guides' => 0], $this->seed(), 'a shop at its most devices, a device at its most guides');
        self::assertSame(Limits::PLATFORMS, TutorialPlatform::query()->count());
        self::assertSame(Limits::GUIDES, $ios->guides()->count());
    }

    /** @return array{platforms: int, guides: int} */
    private function seed(): array
    {
        return $this->service(DefaultTutorials::class)->seed();
    }

    /**
     * The current shop's «آموزش»: each device in order, its guides in order.
     *
     * @return list<array<string, mixed>>
     */
    private function tutorials(): array
    {
        return TutorialPlatform::query()->with('guides')->oldest('sort')->oldest('id')->get()->map(static fn(TutorialPlatform $platform): array => [
            'name' => $platform->name, 'kind' => $platform->kind->value, 'is_active' => $platform->is_active,
            'guides' => $platform->guides->map(static fn(TutorialGuide $guide): array => [
                'title' => $guide->title, 'body' => $guide->body, 'links' => $guide->links, 'import_url' => $guide->import_url,
                'featured' => $guide->featured, 'is_active' => $guide->is_active,
            ])->all(),
        ])->all();
    }

    /** @return list<array<string, mixed>> Support\Defaults as tutorials() reads a shop that has them. */
    private static function defaults(): array
    {
        return array_map(static fn(array $platform): array => [
            'name' => $platform['name'], 'kind' => $platform['kind']->value, 'is_active' => true,
            'guides' => array_map(static fn(array $guide): array => [
                'title' => $guide['title'], 'body' => $guide['body'], 'links' => $guide['links'], 'import_url' => $guide['import_url'],
                'featured' => $guide['featured'], 'is_active' => true,
            ], $platform['guides']),
        ], Defaults::platforms());
    }
}
