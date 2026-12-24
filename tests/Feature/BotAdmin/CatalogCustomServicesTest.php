<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Bots\CurrentBot;
use App\Modules\Settings\Services\BotSettingsScreen;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Users\Enums\UserRole;
use Tests\BotTestCase;

/**
 * «🛠 سرویس دلخواه» in the bot's management (the main shop alone): the page with its switch, each quantity's tiers added,
 * typed anew and taken off, the settings card with its servers ticked, and the price calculator.
 */
final class CatalogCustomServicesTest extends BotTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
    }

    public function testTheOwnerSwitchesItOnAndSetsItsTiers(): void
    {
        $this->owner();

        $this->tapAs(Nav::to('hs'));
        self::assertContains(Nav::to('cs'), $this->callbacks(0));
        $this->tapAs(Nav::to('cs'));
        self::assertStringContainsString('بدون پله قیمت', $this->said()[0]);

        self::assertContains(Nav::to('cs', 'tog', 1), $this->callbacks(0), 'the switch carries what it sets');
        $this->tapAs(Nav::to('cs', 'tog', 1));
        self::assertTrue($this->setting('custom_enabled'));
        $this->tapAs(Nav::to('cs', 'tog', 1));
        self::assertTrue($this->setting('custom_enabled'), 'a second tap sets it the same');

        $this->tapAs(Nav::to('cst', 'add', 'traffic'));
        $this->sayAs('۱ ۳۰۰۰');
        $this->tapAs(Nav::to('cst', 'add', 'traffic'));
        $this->sayAs('از ۵۰: ۲٬۵۰۰ تومان');
        self::assertSame([['from' => 1, 'price' => '3000.00'], ['from' => 50, 'price' => '2500.00']], $this->setting('custom_traffic_tiers'));
        self::assertContains(Nav::to('cst', 'del', 'traffic', 50), $this->offered());

        $this->tapAs(Nav::to('cst', 'all', 'days'));
        $this->sayAs("1 1000\n30 800");
        self::assertCount(2, (array) $this->setting('custom_days_tiers'));

        $this->tapAs(Nav::to('cst', 'del', 'traffic', 50));
        self::assertStringContainsString('این پله حذف شود؟', $this->said()[0], 'asked first');
        self::assertCount(2, (array) $this->setting('custom_traffic_tiers'));
        $this->tapAs(Nav::to('cst', 'gone', 'traffic', 50));
        self::assertSame([['from' => 1, 'price' => '3000.00']], $this->setting('custom_traffic_tiers'));
        self::assertSame('🗑 پله حذف شد', $this->popup());
        $this->tapAs(Nav::to('cst', 'gone', 'traffic', 50));
        self::assertSame('این پله دیگر نیست.', $this->popup(), 'a second tap saves nothing and says nothing was done');
        self::assertSame([['from' => 1, 'price' => '3000.00']], $this->setting('custom_traffic_tiers'));

        $this->tapAs(Nav::to('cst', 'add', 'traffic'));
        $this->sayAs('۵۰');
        self::assertStringContainsString('هر پله دو عدد است', $this->said()[0], 'asked again');
        foreach (['۱٬۵ ۲۵۰۰' => 'a start of 15', '۵۰ ۲٬۵' => 'a price of 25', '50 2500 ریال' => 'another unit', '1.5' => 'a start and a price of one number'] as $typed => $never) {
            $this->sayAs((string) $typed);
            self::assertStringContainsString('هر پله دو عدد است', implode("\n", $this->said()), "{$typed}: never {$never}");
        }
        $this->sayAs('۱٬۰۰۰ ۲ هزار تومان');
        self::assertSame([['from' => 1, 'price' => '3000.00'], ['from' => 1000, 'price' => '2000.00']], $this->setting('custom_traffic_tiers'), 'thousands grouped, and «هزار» counted');
    }

    public function testTheCardTicksItsServersAndTheCalculatorPricesABuild(): void
    {
        $this->owner();
        $server = $this->sellingServer();
        $this->botSettings('custom_services', ['custom_traffic_tiers' => [['from' => 1, 'price' => '3000'], ['from' => 50, 'price' => '2500']], 'custom_days_tiers' => [['from' => 1, 'price' => '1000']]]);

        $this->tapAs(Nav::to('css'));
        self::assertStringContainsString('سرورها', $this->said()[0]);
        $this->tapAs(Nav::to('css', 'e', 'custom_servers'));
        $tick = $this->marked(Nav::to('css', 'm', 'custom_servers', 0, 1));
        $this->tapAs($tick);
        self::assertSame([$server->id], $this->setting('custom_servers'));

        // The first of the list deleted while its picker was open: another holds its place, and is not ticked for it.
        $second = $this->sellingServer('دوم');
        $this->tapAs($this->marked(Nav::to('css', 'm', 'custom_servers', 0, 0)));
        self::assertSame([], $this->setting('custom_servers'));
        $server->delete();
        $this->tapAs($tick);
        self::assertSame([], $this->setting('custom_servers'));
        $this->tapAs(Nav::to('css', 'e', 'custom_servers'));
        $this->tapAs($this->marked(Nav::to('css', 'm', 'custom_servers', 0, 1)));
        self::assertSame([$second->id], $this->setting('custom_servers'));

        $this->tapAs(Nav::to('csc'));
        self::assertStringContainsString('۱۵۵٬۰۰۰ تومان', $this->said()[0], '50 × 2,500 + 30 × 1,000');
        $this->tapAs(Nav::to('csc', 'gb'));
        $this->sayAs('۶۰۰ گیگ');
        self::assertStringContainsString('مشتری بین ۱ تا ۵۰۰ گیگابایت می‌سازد', $this->said()[0], 'past what may be built: why there is no price');
    }

    public function testThePageSaysWhyNothingIsBuiltAndWhichServerCannotSell(): void
    {
        $this->owner();
        $off = $this->sellingServer('خاموش', ['is_active' => false]);
        $this->botSettings('custom_services', [
            'custom_enabled' => true,
            'custom_traffic_tiers' => [['from' => 600, 'price' => '2000']],
            'custom_traffic_max' => 500,
            'custom_days_tiers' => [['from' => 1, 'price' => '1000']],
            'custom_servers' => [$off->id],
        ]);

        $this->tapAs(Nav::to('cs'));
        $page = $this->said()[0];
        self::assertStringContainsString('حجم: کمترین مقدار (یا شروع اولین پله) از بیشترین بیشتر است', $page, 'the first tier past the most: nothing to build');
        self::assertStringNotContainsString('مدت: کمترین', $page);
        self::assertStringContainsString('خاموش (الان نمی‌فروشد)', $page, 'a server that cannot take a client marked, as on the settings card');
    }

    public function testAShopsAdminSwitchesThemAsTheOwnerDoes(): void
    {
        $this->customer(['telegram_id' => 7100, 'role' => UserRole::Admin]);

        $this->send($this->tap(Nav::to('cs', 'tog', 1), chat: 7100));
        self::assertTrue($this->setting('custom_enabled'), 'switched on through the panel\'s route');
    }

    /** The main shop's alone: from an agent's shop — by the agent, or by the owner working it — nothing switches them. */
    public function testAnAgentsShopSwitchesNoCustomServices(): void
    {
        $this->owner();
        $bot = $this->agentBot();
        $setting = fn(string $name): mixed => $this->setting($name);

        $this->sendTo($bot, $this->tap(Nav::to('cs', 'tog', 1), chat: self::AGENT_TELEGRAM_ID));
        self::assertStringContainsString(Words::OLD_BUTTON, $this->lastSaid());
        $this->sendTo($bot, $this->tap(Nav::to('cst', 'add', 'traffic'), chat: self::AGENT_TELEGRAM_ID));
        $this->sendTo($bot, $this->message('1 3000', chat: self::AGENT_TELEGRAM_ID));

        $this->tapAs(Nav::to('shop', 'pick', $bot->id));
        $this->tapAs(Nav::to('cs', 'tog', 1));
        self::assertStringContainsString(Words::OLD_BUTTON, $this->lastSaid());

        self::assertSame([false, []], [$setting('custom_enabled'), $setting('custom_traffic_tiers')], 'the main shop\'s as they were');
        self::assertNotTrue(CurrentBot::run($bot, static fn(): mixed => $setting('custom_enabled')), 'nor any in the agent\'s');
    }

    private function setting(string $name): mixed
    {
        return $this->service(BotSettingsScreen::class)->present()[$name] ?? null;
    }
}
