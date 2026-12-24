<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Drivers\Custom\CustomPass;
use App\Modules\Providers\Drivers\Custom\CustomWaiver;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Models\Server;
use App\Modules\Telegram\Admin\Sections\Owner\Servers\ServerFormScreen;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Nav;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Support\FakeCustomPanel;
use Tests\Unit\Providers\Custom\RecipeTest;

/**
 * A «پنل سفارشی» server sold without a full test run («بدون آزمایش کامل بفروش», chosen in the web panel) in the bot's
 * «🖥 سرورها», as the panel shows it: said beside its name on the list and over its card — no error —, since when; the
 * bot's save of its other settings keeps the choice, and a server without either reads why it does not sell.
 */
final class OwnerCustomServerUntriedTest extends BotTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(new Carbon('2026-12-12 09:30:00', 'UTC'));
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
    }

    public function testTheListAndTheCardSayItSellsWithoutAFullTestRunSinceWhen(): void
    {
        $this->outgoingFake(FakeCustomPanel::class);
        $waived = $this->custom('CP', chosen: true);
        $untried = $this->custom('CP-2', chosen: false);

        $this->send($this->tap(Nav::to('sv'), chat: self::OWNER));
        $list = implode("\n", $this->said());
        self::assertStringContainsString('ℹ️ <b>' . Fmt::name('CP') . '</b>: ' . CustomWaiver::SOLD, $list, 'no error: that it sells so');
        self::assertStringContainsString('⚠️ <b>' . Fmt::name('CP-2') . '</b>: ' . CustomDriver::UNTRIED, $list, 'one without a pass or the choice does not sell');

        $this->send($this->tap(Nav::to('svv', 'show', $waived->id), chat: self::OWNER));
        $card = implode("\n", $this->said());
        self::assertStringContainsString('ℹ️ <b>' . CustomWaiver::SOLD . '</b>: ' . CustomWaiver::MEANS, $card);
        self::assertStringContainsString('(از ' . Fmt::date(now()->toIso8601String(), true) . ')', $card, 'since when');
        self::assertStringNotContainsString('فعلا چیزی روی این سرور فروخته', $card);

        $this->send($this->tap(Nav::to('svv', 'show', $untried->id), chat: self::OWNER));
        $card = implode("\n", $this->said());
        self::assertStringContainsString(CustomDriver::UNTRIED, $card);
        self::assertStringNotContainsString(CustomWaiver::SOLD . '</b>', $card);
    }

    public function testTheBotsSaveOfItsOtherSettingsKeepsTheChoice(): void
    {
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $server = $this->custom('CP', chosen: true);
        $kept = $server->meta[CustomWaiver::META] ?? null;

        $this->send($this->tap(Nav::to('svf', 'edit', $server->id), chat: self::OWNER));
        self::assertStringContainsString(ServerFormScreen::WEB_ONLY, implode("\n", $this->said()));
        $this->send($this->tap(Nav::to('svf', 'e', 0), chat: self::OWNER));
        $this->send($this->message('CP-2', chat: self::OWNER));
        $this->send($this->tap(Nav::to('svf', 'save'), chat: self::OWNER));

        $server->refresh();
        self::assertSame('CP-2', $server->name);
        self::assertSame($kept, $server->meta[CustomWaiver::META] ?? null, 'the choice kept: it still sells');
        self::assertSame([], $panel->calls, 'nothing asked of the panel');
        self::assertStringContainsString(CustomWaiver::SOLD, implode("\n", $this->said()), 'its page says so');
    }

    /** A custom server on the fake panel, sold without a full test run as the owner chose (`$chosen`), or not sellable. */
    private function custom(string $name, bool $chosen): Server
    {
        $recipe = Recipe::parse(RecipeTest::marzban());
        $fingerprint = CustomPass::fingerprint($recipe, 'https://panel.example', Delivery::Subscription);

        return $this->panelServer($name, [
            'driver' => 'custom', 'base_url' => 'https://panel.example', 'api_token' => null, 'username' => FakeCustomPanel::USERNAME, 'password' => FakeCustomPanel::PASSWORD, 'serves_subscriptions' => true,
            'meta' => ['recipe' => $recipe->toArray()] + ($chosen ? [CustomWaiver::META => CustomWaiver::of($fingerprint, 'the-owner')] : []),
        ]);
    }
}
