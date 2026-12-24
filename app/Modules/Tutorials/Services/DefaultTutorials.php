<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Services;

use App\Core\Database\Sorting;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Support\Defaults;
use App\Modules\Tutorials\Support\Limits;
use App\Modules\Tutorials\Support\RowLocks;

/**
 * The default «آموزش» (Support\Defaults) put into the current shop: when an agent's shop opens (the main shop's come with
 * database/schema.php), and by «بازگرداندن پیش‌فرض‌ها».
 */
final class DefaultTutorials
{
    /**
     * Add each default platform the shop lacks, by name, after its own, and each default guide a platform of that name
     * lacks, by title, after its guides — switched on. Nothing the shop has is changed or deleted: a platform or guide of
     * a default's name keeps its own words, switch and order. What would pass the limits (Limits::PLATFORMS a shop,
     * Limits::GUIDES a platform) is left out. One transaction, the shop's row held (RowLocks) as an editor's add holds
     * it; run it in the shop (CurrentBot::run()).
     *
     * @return array{platforms: int, guides: int} How many of each it added
     */
    public function seed(): array
    {
        return TutorialPlatform::query()->getConnection()->transaction(static function (): array {
            RowLocks::shop();
            $added = ['platforms' => 0, 'guides' => 0];
            foreach (Defaults::platforms() as $default) {
                // By the database's comparison, as its unique index compares names.
                $platform = TutorialPlatform::query()->where('name', $default['name'])->first();
                if ($platform === null) {
                    if (TutorialPlatform::query()->count() >= Limits::PLATFORMS) {
                        continue;
                    }
                    $platform = TutorialPlatform::query()->create([
                        'name' => $default['name'], 'kind' => $default['kind'], 'is_active' => true, 'sort' => Sorting::next(TutorialPlatform::class),
                    ]);
                    $added['platforms']++;
                }

                foreach ($default['guides'] as $guide) {
                    if ($platform->guides()->where('title', $guide['title'])->exists() || $platform->guides()->count() >= Limits::GUIDES) {
                        continue;
                    }
                    $platform->guides()->create([
                        'title' => $guide['title'], 'body' => $guide['body'], 'links' => $guide['links'], 'import_url' => $guide['import_url'],
                        'featured' => $guide['featured'], 'is_active' => true, 'sort' => TutorialGuide::nextSort($platform->id),
                    ]);
                    $added['guides']++;
                }
            }

            return $added;
        });
    }
}
