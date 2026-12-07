<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Providers\Drivers\Custom\CustomPass;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Drivers\Custom\RecipeField;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Telegram\Admin\Sections\Owner\Servers\ServerFormScreen;
use App\Modules\Telegram\Admin\Ui\Nav;
use Tests\BotTestCase;
use Tests\Support\FakeCustomPanel;
use Tests\Unit\Providers\Custom\RecipeTest;

/**
 * «پنل سفارشی» in the bot: its recipe is the web panel's to write and test, so a new one is pointed there and an edit
 * never draws it — the rest of its settings still edited here, the recipe and its pass kept by the save.
 */
final class OwnerCustomServerTest extends BotTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
    }

    public function testANewCustomServerIsPointedToTheWebPanel(): void
    {
        $this->send($this->tap(Nav::to('sva'), chat: self::OWNER));
        self::assertContains(Nav::to('svf', 'new', 'custom'), $this->callbacks(0), 'listed with the others');
        self::assertStringContainsString('از پنل وب اضافه می‌شود', $this->said()[0]);

        $this->send($this->tap(Nav::to('svf', 'new', 'custom'), chat: self::OWNER));
        self::assertStringContainsString(ServerFormScreen::ADD_ON_WEB, $this->said()[0]);
        self::assertContains(Nav::to('sva'), $this->callbacks(0), 'back to the connectors');
        self::assertNotContains(Nav::to('svf', 'save'), $this->callbacks(0), 'nothing to fill in');
    }

    public function testAnEditNeverDrawsTheRecipeAndItsSaveKeepsItAndItsPass(): void
    {
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        $recipe = Recipe::parse(RecipeTest::marzban());
        $fingerprint = CustomPass::fingerprint($recipe, 'https://panel.example', Delivery::Subscription);
        $server = $this->panelServer('CP', [
            'driver' => 'custom', 'base_url' => 'https://panel.example', 'api_token' => null, 'username' => FakeCustomPanel::USERNAME, 'password' => FakeCustomPanel::PASSWORD, 'serves_subscriptions' => true,
            'meta' => ['recipe' => $recipe->toArray(), CustomPass::META => $fingerprint],
        ]);

        $this->send($this->tap(Nav::to('svf', 'edit', $server->id), chat: self::OWNER));
        $card = implode("\n", $this->said());
        self::assertStringContainsString(ServerFormScreen::WEB_ONLY, $card);
        self::assertStringNotContainsString('دستورهای پنل', $card, 'the recipe is no field here');
        self::assertStringContainsString('نام کاربری', $card, 'its other fields are');
        self::assertStringContainsString('ذخیره شده', $card, 'the password kept, never shown');

        $this->send($this->tap(Nav::to('svf', 'e', 0), chat: self::OWNER));
        $this->send($this->message('CP-2', chat: self::OWNER));
        $this->send($this->tap(Nav::to('svf', 'test'), chat: self::OWNER));
        self::assertStringContainsString('اتصال برقرار شد', implode("\n", $this->said()), 'tested with the recipe kept: the get of a name no user has');
        $this->send($this->tap(Nav::to('svf', 'save'), chat: self::OWNER));
        self::assertStringContainsString('CP-2', implode("\n", $this->said()), 'on its page');

        $server->refresh();
        self::assertSame('CP-2', $server->name);
        self::assertSame($recipe->toArray(), $server->meta['recipe'] ?? null, 'the recipe kept');
        self::assertSame($fingerprint, $server->meta[CustomPass::META] ?? null, 'its pass kept: it still sells');
        self::assertSame(FakeCustomPanel::PASSWORD, $server->password);
        self::assertNotContains('POST /api/user', $panel->calls, 'a save writes nothing on the panel');
    }

    public function testARefusalOfTheRecipeIsSaidOnTheCardThoughItIsNoFieldThere(): void
    {
        $this->outgoingFake(FakeCustomPanel::class);
        $recipe = Recipe::parse(RecipeTest::marzban());
        $server = $this->panelServer('CP', [
            'driver' => 'custom', 'base_url' => 'https://panel.example', 'api_token' => null, 'username' => FakeCustomPanel::USERNAME, 'password' => FakeCustomPanel::PASSWORD,
            'meta' => ['recipe' => $recipe->toArray()],
        ]);

        $this->send($this->tap(Nav::to('svf', 'edit', $server->id), chat: self::OWNER));
        $username = (string) (array_values(array_filter(array_merge(...$this->inlineKeyboard(0)), static fn(array $one): bool => str_starts_with((string) ($one['text'] ?? ''), '✏️ نام کاربری')))[0]['callback_data'] ?? self::fail('no «نام کاربری»'));
        $this->send($this->tap(Nav::to('svf', 'x', substr($username, strlen(Nav::to('svf', 'e')) + 1)), chat: self::OWNER));
        $this->send($this->tap(Nav::to('svf', 'save'), chat: self::OWNER));

        self::assertSame(RecipeField::NO_LOGIN, $this->popup(), 'the sign-in needs a username');
        self::assertStringContainsString('⚠️ ' . RecipeField::NO_LOGIN, implode("\n", $this->said()), 'said on the card, the recipe drawn nowhere');
        self::assertSame(FakeCustomPanel::USERNAME, $server->refresh()->username);
    }
}
