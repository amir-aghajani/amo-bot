<?php

declare(strict_types=1);

namespace Tests\Feature\Imports\Core;

use App\Modules\Catalog\Models\PlanCategory;
use App\Modules\Imports\Links;
use App\Modules\Imports\Models\ImportLink;

/**
 * What an import remembers, by the other bot's own keys (Links): a plain key kept as it is, anything else as its hash —
 * MySQL's collation of the column takes most emoji, letters of either case and a space at the end for the same —, and a
 * key an earlier version kept as it was found again, exactly.
 */
final class LinksTest extends ImportTestCase
{
    public function testKeysTheColumnsCollationWouldTakeForOneAreKeptApart(): void
    {
        $links = $this->service(Links::class);
        $import = $this->reviewed();

        $links->add($import, Links::PLAN, '🔥 VIP', 1);
        $links->add($import, Links::PLAN, '💎 VIP', 2);
        $links->add($import, Links::DISCOUNT_CODE, 'SALE', 3);
        $links->add($import, Links::DISCOUNT_CODE, 'sale', 4);
        $links->add($import, Links::CUSTOMER, '5012345671', 5);

        self::assertSame([1, 2, 3, 4, 5], [
            $links->target($import, Links::PLAN, '🔥 VIP'),
            $links->target($import, Links::PLAN, '💎 VIP'),
            $links->target($import, Links::DISCOUNT_CODE, 'SALE'),
            $links->target($import, Links::DISCOUNT_CODE, 'sale'),
            $links->target($import, Links::CUSTOMER, '5012345671'),
        ]);
        self::assertSame(
            ['5012345671'],
            ImportLink::query()->where('kind', Links::CUSTOMER)->pluck('source_key')->all(),
            'a plain key as it is: a Telegram id the old link (`/start <id>`) is found by',
        );
        self::assertSame(0, ImportLink::query()->where('kind', Links::PLAN)->whereIn('source_key', ['🔥 VIP', '💎 VIP'])->count(), 'an emoji key as its hash');
        self::assertFalse($links->brought($import, Links::PLAN, '🚀 VIP'));
    }

    public function testAKeyAnEarlierVersionKeptAsItWasIsFoundExactlyAndDropped(): void
    {
        $links = $this->service(Links::class);
        $import = $this->reviewed();
        ImportLink::query()->create(['bot_id' => $import->bot_id, 'migrator' => $import->migrator, 'kind' => Links::PLAN, 'source_key' => 'یک ماهه ۵۰ گیگ', 'target_id' => 7, 'import_id' => $import->id]);

        self::assertTrue($links->brought($import, Links::PLAN, 'یک ماهه ۵۰ گیگ'));
        self::assertSame(7, $links->target($import, Links::PLAN, 'یک ماهه ۵۰ گیگ'));
        self::assertSame(['یک ماهه ۵۰ گیگ' => 7], $links->targets($import, Links::PLAN, ['یک ماهه ۵۰ گیگ', 'سه ماهه']));
        self::assertNull($links->target($import, Links::PLAN, 'یک ماهه ۵۰ گیگ '), 'a space at the end is another key');

        $links->drop($import, Links::PLAN, 'یک ماهه ۵۰ گیگ');
        self::assertFalse($links->brought($import, Links::PLAN, 'یک ماهه ۵۰ گیگ'));
    }

    /**
     * A plain key beside an earlier version's the column's collation takes for it ('Germany' kept as it was, 'germany'
     * now) is kept as its hash (MySQL alone matches the two; SQLite compares bytes) — and a plain key kept so is found.
     */
    public function testAPlainKeyKeptAsItsHashIsFound(): void
    {
        $links = $this->service(Links::class);
        $import = $this->reviewed();
        ImportLink::query()->create(['bot_id' => $import->bot_id, 'migrator' => $import->migrator, 'kind' => Links::SERVER, 'source_key' => 'Germany', 'target_id' => 8, 'import_id' => $import->id]);
        ImportLink::query()->create(['bot_id' => $import->bot_id, 'migrator' => $import->migrator, 'kind' => Links::SERVER, 'source_key' => 'sha256:' . hash('sha256', 'germany'), 'target_id' => 9, 'import_id' => $import->id]);

        self::assertSame([8, 9], [$links->target($import, Links::SERVER, 'Germany'), $links->target($import, Links::SERVER, 'germany')]);
        self::assertSame(['Germany' => 8, 'germany' => 9], $links->targets($import, Links::SERVER, ['Germany', 'germany', 'france']));

        $links->drop($import, Links::SERVER, 'germany');
        self::assertSame([true, false], [$links->brought($import, Links::SERVER, 'Germany'), $links->brought($import, Links::SERVER, 'germany')]);
    }

    /** Added beside an earlier version's 'Germany' (one key to MySQL's unique index): 'germany' is kept, each found apart. */
    public function testAPlainKeyAddedBesideAnEarlierVersionsKeyTheCollationTakesForItIsKept(): void
    {
        $links = $this->service(Links::class);
        $import = $this->reviewed();
        ImportLink::query()->create(['bot_id' => $import->bot_id, 'migrator' => $import->migrator, 'kind' => Links::SERVER, 'source_key' => 'Germany', 'target_id' => 8, 'import_id' => $import->id]);

        $links->add($import, Links::SERVER, 'germany', 9);

        self::assertSame([8, 9], [$links->target($import, Links::SERVER, 'Germany'), $links->target($import, Links::SERVER, 'germany')]);
        self::assertSame(['Germany' => 8, 'germany' => 9], $links->targets($import, Links::SERVER, ['Germany', 'germany']));
    }

    /**
     * A link whose row is gone, its id handed out again since to another shop's row (MySQL does after a restart): no row
     * of the import's shop — never one a plan would be filed under, nor counted as still there.
     */
    public function testARowOfAnotherShopUnderALinkedIdIsNoneOfTheImports(): void
    {
        $links = $this->service(Links::class);
        $import = $this->reviewed();
        $agents = PlanCategory::query()->forceCreate(['bot_id' => $this->agentBot()->id, 'name' => 'VIP', 'is_active' => true, 'sort' => 1]);
        $links->add($import, Links::CATEGORY, 'VIP', $agents->id);
        $links->add($import, Links::CARD, '6037991234567890', $agents->id);

        self::assertNull($links->row($import, Links::CARD, '6037991234567890', PlanCategory::class));
        self::assertNull($links->alive($import, Links::CATEGORY, 'VIP', PlanCategory::class));
        self::assertFalse($links->brought($import, Links::CATEGORY, 'VIP'), 'its link dropped: a category is made again for the plan');
    }
}
