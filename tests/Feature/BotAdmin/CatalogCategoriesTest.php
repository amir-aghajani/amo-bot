<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Catalog\Models\PlanCategory;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Users\Enums\UserRole;
use Tests\BotTestCase;

/**
 * «🗂 دسته‌بندی‌ها» in the bot's management: the list, a category added by its name, renamed with a premium emoji, its
 * switch, its place, its plans, a delete asked first — the shop's admins as the owner.
 */
final class CatalogCategoriesTest extends BotTestCase
{
    private const STAFF = 7100;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
    }

    public function testTheOwnerAddsRenamesAndSwitchesACategory(): void
    {
        $this->owner();

        $this->tapAs(Nav::to('ct'));
        self::assertStringContainsString('هنوز دسته‌ای تعریف نشده است', $this->said()[0]);
        $this->tapAs(Nav::to('ctv', 'new'));
        self::assertStringContainsString('نام دسته', $this->said()[0]);
        $this->sayAs('اقتصادی');

        $category = PlanCategory::query()->sole();
        self::assertSame(['اقتصادی', true], [$category->name, $category->is_active]);
        self::assertStringContainsString('دسته اضافه شد', $this->said()[0]);
        self::assertContains(Nav::to('ctv', 'tog', $category->id, 0), $this->offered(), 'the switch carries what it sets');

        $this->tapAs(Nav::to('ctv', 'name', $category->id));
        self::assertStringContainsString('مقدار فعلی: <code>اقتصادی</code>', $this->said()[0], 'the name it has, to copy');
        $this->send($this->message('⭐ ویژه', ['entities' => [['type' => 'custom_emoji', 'offset' => 0, 'length' => 1, 'custom_emoji_id' => '5368324170671202286']]], chat: self::OWNER));
        $category->refresh();
        self::assertSame(['⭐ ویژه', '5368324170671202286'], [$category->name, $category->emoji_id], 'the premium emoji typed is the name\'s');

        $this->tapAs(Nav::to('ctv', 'emx', $category->id));
        self::assertNull($category->refresh()->emoji_id);
        self::assertSame('⭐ ویژه', $category->name, 'its plain emoji stays');

        $this->tapAs(Nav::to('ctv', 'tog', $category->id, 0));
        self::assertFalse($category->refresh()->is_active);
        self::assertSame('⏸ غیرفعال شد', $this->popup());
        self::assertStringContainsString('⏸ غیرفعال', $this->said()[0]);
        self::assertContains(Nav::to('ctv', 'tog', $category->id, 1), $this->offered());

        $this->tapAs(Nav::to('ctv', 'tog', $category->id, 0));
        self::assertFalse($category->refresh()->is_active, 'a second tap, or a stale window, sets it the same: never flipped back');
    }

    public function testAPlaceAPlansListAndADeleteAskedFirst(): void
    {
        $this->owner();
        $first = $this->category(['name' => 'ماهانه']);
        $second = $this->category(['name' => 'سه‌ماهه']);
        $plan = $this->plan(['category_id' => $second->id], $this->sellingServer());

        $this->tapAs(Nav::to('ctv', 'show', $second->id));
        self::assertContains(Nav::to('ctv', 'up', $second->id, 2), $this->callbacks(0), 'the button carries the place it moves from');
        $this->tapAs(Nav::to('ctv', 'up', $second->id, 2));
        self::assertSame(['سه‌ماهه', 'ماهانه'], PlanCategory::query()->oldest('sort')->pluck('name')->all());
        $this->tapAs(Nav::to('ctv', 'up', $second->id, 2));
        self::assertSame(['سه‌ماهه', 'ماهانه'], PlanCategory::query()->oldest('sort')->pluck('name')->all(), 'a double tap moves it once');
        self::assertNull($this->popup(), 'and says nothing of the second');
        $this->tapAs(Nav::to('ctv', 'down', $first->id, 1));
        self::assertSame(['سه‌ماهه', 'ماهانه'], PlanCategory::query()->oldest('sort')->pluck('name')->all(), 'nor does an older window\'s button, drawn at another place');

        $this->tapAs(Nav::to('ctv', 'plans', $second->id));
        self::assertContains(Nav::to('plv', 'show', $plan->id), $this->callbacks(0), 'its plans, the list narrowed to it');

        $this->tapAs(Nav::to('ctv', 'del', $second->id));
        self::assertStringContainsString('این دسته حذف شود؟', $this->said()[0]);
        self::assertStringContainsString('پلن این دسته حذف نمی‌شود', $this->said()[0], 'what becomes of its plan');
        $this->tapAs(Nav::to('ctv', 'gone', $second->id));
        self::assertNull(PlanCategory::query()->find($second->id));
        self::assertNull($plan->refresh()->category_id, 'the plan stays, uncategorised');
        $this->tapAs(Nav::to('ctv', 'gone', $second->id));
        self::assertSame('این دسته دیگر نیست.', $this->popup(), 'a second «yes»: gone already');
        self::assertNotNull(PlanCategory::query()->find($first->id));
    }

    public function testANameThatShowsNothingOrIsTooLongIsAskedAgain(): void
    {
        $this->owner();
        $this->tapAs(Nav::to('ctv', 'new'));

        foreach (["\u{200B}\u{200C}" => 'zero-width characters alone', "\u{3164}" => 'a filler letter', str_repeat('آ', 5000) => 'past its most'] as $typed => $why) {
            $this->sayAs((string) $typed);
            self::assertStringStartsWith('<b>⚠️ نام دسته', $this->said()[0], "{$why}: said over the question");
        }
        $this->send($this->message(null, ['sticker' => ['file_id' => 'x']], chat: self::OWNER));
        self::assertSame(0, PlanCategory::query()->count(), 'no button without words in the customers\' list');

        $this->sayAs('ماهانه');
        self::assertSame('ماهانه', PlanCategory::query()->sole()->name, 'the question waited');
    }

    public function testAnAgentsButtonNamingTheMainShopsCategoryChangesNothing(): void
    {
        $category = $this->category(['name' => 'ماهانه']);
        $bot = $this->agentBot();

        foreach (['tog', 'gone', 'name'] as $action) {
            $this->sendTo($bot, $this->tap(Nav::to('ctv', $action, $category->id, 0), chat: self::AGENT_TELEGRAM_ID));
            self::assertSame('این دسته دیگر نیست.', $this->popup(), "{$action}: none of theirs");
        }
        self::assertSame(['ماهانه', true], [$category->refresh()->name, $category->is_active]);
    }

    public function testAShopsAdminChangesTheCategoriesAsTheOwnerDoes(): void
    {
        $this->customer(['telegram_id' => self::STAFF, 'role' => UserRole::Admin]);
        $category = $this->category();

        $this->send($this->tap(Nav::to('ct'), chat: self::STAFF));
        self::assertContains(Nav::to('ctv', 'show', $category->id), $this->callbacks(0));
        self::assertContains(Nav::to('ctv', 'new'), $this->callbacks(0), 'no grant of the catalogue asked');

        $this->send($this->tap(Nav::to('ctv', 'tog', $category->id, 0), chat: self::STAFF));
        self::assertFalse($category->refresh()->is_active, 'switched through the panel\'s route');

        $this->send($this->tap(Nav::to('ctv', 'new'), chat: self::STAFF));
        $this->send($this->message('ماهانه', chat: self::STAFF));
        self::assertSame(2, PlanCategory::query()->count());
    }
}
