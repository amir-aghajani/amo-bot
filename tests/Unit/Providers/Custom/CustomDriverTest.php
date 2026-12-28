<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Custom;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Core\Forms\FieldType;
use App\Modules\Providers\Contracts\PanelDriver;
use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Drivers\Custom\CustomPass;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Drivers\Custom\RecipeField;
use App\Modules\Providers\Drivers\Custom\UnreadyProvider;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Services\ServerReadiness;
use App\Modules\Providers\Support\PanelHttp;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;
use Tests\TestCase;

/**
 * «پنل سفارشی»'s card and form — its address refusing no page, its credentials optional and held to the recipe's
 * sign-in, its recipe checked and kept as it is when a save leaves it out —, what one of its servers can do by its
 * recipe, and the pass that lets it sell: none, one of another recipe, address or delivery, or the right one.
 */
final class CustomDriverTest extends TestCase
{
    /** The shared options a form is sent with. */
    private const OPTIONS = ['verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false];

    public function testItsCardSaysWhatACustomServerCanDoAtMost(): void
    {
        $about = $this->driver()->describe();

        self::assertSame('custom', $about->key);
        self::assertSame('پنل سفارشی', $about->label);
        self::assertSame(['mark' => 'CP', 'vendor' => 'تعریف‌شده توسط شما', 'inbounds' => false, 'link_rotation' => true, 'configs' => true, 'packages' => true, 'add_days' => true, 'credentials' => true], $about->traits, 'inbounds none on the card: a terms panel\'s server is sold whole');
        self::assertSame(['base_url', 'api_token', 'username', 'password', 'recipe', 'verify_tls', 'timeout', 'subscription_url', 'proxy_enabled', 'proxy_host', 'proxy_port', 'proxy_username', 'proxy_password'], array_map(static fn(Field $field): string => $field->name, $about->form->fields));
        $recipe = $about->form->describe()[4];
        self::assertSame(['type' => FieldType::Recipe->value, 'required' => true, 'secret' => false, 'default' => null], ['type' => $recipe['type'], 'required' => $recipe['required'], 'secret' => $recipe['secret'], 'default' => $recipe['default']]);
        self::assertSame(['base_url', 'proxy_host', 'proxy_port', 'verify_tls'], $about->form->describe()[1]['bound_to'], 'the token kept for the address and the way there');
    }

    public function testItsFormKeepsTheRecipeAsItIsCheckedAndHoldsItToItsCredentials(): void
    {
        $form = $this->driver()->describe()->form;
        $nothing = static fn(): mixed => null;

        $kept = $form->check(self::OPTIONS + ['base_url' => 'https://panel.example/api/', 'username' => 'admin', 'password' => 'Secret-Pass1', 'recipe' => RecipeTest::marzban()], $nothing);
        self::assertSame('https://panel.example/api', $kept['base_url'], 'no page of the panel is refused');
        self::assertSame(Recipe::parse(RecipeTest::marzban())->toArray(), $kept['meta.recipe']);

        $refused = self::refused(static fn() => $form->check(self::OPTIONS + ['base_url' => 'https://panel.example', 'recipe' => RecipeTest::marzban()], $nothing));
        self::assertSame([RecipeField::NO_LOGIN], $refused['recipe'], 'a sign-in by password needs both');

        $token = RecipeTest::marzban();
        $token['auth'] = ['mode' => 'token', 'token' => ['in' => 'header', 'name' => 'X-Key', 'value' => '{{token}}']];
        self::assertSame([RecipeField::NO_TOKEN], self::refused(static fn() => $form->check(self::OPTIONS + ['base_url' => 'https://panel.example', 'recipe' => $token], $nothing))['recipe']);

        $broken = RecipeTest::marzban();
        $broken['requests']['get']['path'] = 'api/user';
        self::assertStringStartsWith('درخواست خواندن کاربر › مسیر:', self::refused(static fn() => $form->check(self::OPTIONS + ['base_url' => 'https://panel.example', 'username' => 'a', 'password' => 'b', 'recipe' => $broken], $nothing))['recipe'][0]);

        self::assertSame([RecipeField::MISSING], self::refused(static fn() => $form->check(self::OPTIONS + ['base_url' => 'https://panel.example'], $nothing))['recipe']);

        // A save that leaves it out (the bot's) keeps the one kept.
        $stored = ['meta.recipe' => Recipe::parse($token)->toArray(), 'api_token' => 'kept-token-123456', 'base_url' => 'https://panel.example'];
        $again = $form->check(self::OPTIONS + ['base_url' => 'https://panel.example'], static fn(Field $field): mixed => $stored[$field->key] ?? null);
        self::assertSame($stored['meta.recipe'], $again['meta.recipe']);
    }

    public function testAServersAbilitiesAreItsRecipes(): void
    {
        $driver = $this->driver();
        $full = $driver->capabilitiesOf(self::server(RecipeTest::marzban()));
        self::assertFalse($full->inbounds);
        self::assertTrue($full->linkRotation);
        self::assertFalse($full->ipLimit, 'not read');
        self::assertTrue($full->configs);
        self::assertNull($full->noLinks);
        self::assertSame(32, $full->names->max);
        self::assertFalse($full->wholeDays);

        $bare = RecipeTest::marzban();
        unset($bare['requests']['rotate'], $bare['user']['link'], $bare['user']['configs']);
        $bare['user']['ip_limit'] = ['path' => 'ip_limit'];
        $bare['requests']['create']['body']['json'] = '{"username": "{{username}}", "ip": "{{ip_limit}}", "days": "{{expire_days}}"}';
        $bare['requests']['update']['body']['json'] = '{"days": "{{expire_days}}"}';
        unset($bare['requests']['create_on_hold']);
        self::assertFalse($driver->capabilitiesOf(self::server($bare))->ipLimit, 'read and sent by create, but an update («کاربر اضافه») would leave it');
        $bare['requests']['update']['body']['json'] = '{"days": "{{expire_days}}", "ip": "{{ip_limit}}"}';
        $some = $driver->capabilitiesOf(self::server($bare));
        self::assertFalse($some->linkRotation);
        self::assertTrue($some->ipLimit, 'read, and sent by create and update');
        $unread = $bare;
        unset($unread['user']['ip_limit']);
        self::assertFalse($driver->capabilitiesOf(self::server($unread))->ipLimit, 'sent by both, but never read back: the shop could not tell what the panel keeps');
        self::assertFalse($some->configs);
        self::assertSame(CustomDriver::NO_LINKS, $some->noLinks);
        self::assertTrue($some->wholeDays, 'a deadline sent in whole days only');
        $bare['requests']['update_on_hold'] = $bare['requests']['update'];
        $bare['requests']['update_on_hold']['body']['json'] = '{"hold": "{{on_hold_days}}"}';
        self::assertFalse($driver->capabilitiesOf(self::server($bare))->ipLimit, 'an on-hold update without it');

        self::assertSame(CustomDriver::NO_LINKS, $driver->capabilitiesOf(self::server(['broken' => true]))->noLinks);
        self::assertInstanceOf(UnreadyProvider::class, $driver->connect(self::server(['broken' => true]), new PanelHttp((new FakePanel())->client(), new NullLogger())));
        self::assertInstanceOf(ProviderException::class, self::thrown(static fn() => (new UnreadyProvider())->findClient('a')));
        self::assertNull((new UnreadyProvider())->findClientByLink(ClientLink::find('https://sub.example/x/abcdefghijklmnop') ?? self::fail()), 'a link finds no client on it either');
    }

    public function testATrafficLimitIsHeldOnlyWhereEveryRequestThatSetsAUsersTermsSendsIt(): void
    {
        $driver = $this->driver();
        $holds = static fn(array $recipe): bool => $driver->capabilitiesOf(self::server($recipe))->quota;
        $terms = RecipeTest::marzban();
        $terms['requests']['update_on_hold'] = $terms['requests']['update'];
        self::assertTrue($holds($terms));

        foreach (['create', 'update', 'create_on_hold', 'update_on_hold'] as $key) {
            $silent = $terms;
            $silent['requests'][$key]['body']['json'] = '{"username": "{{username}}", "expire": "{{expire_unix}}", "status": "{{status}}"}';
            self::assertNotNull(Recipe::tryParse($silent), 'a recipe the shop takes');
            self::assertFalse($holds($silent), "{$key} sends none: the panel would keep no limit, or the one it had");
            // In any unit, and in any part of the request.
            foreach (['traffic_bytes', 'traffic_kb', 'traffic_mb', 'traffic_gb'] as $unit) {
                $silent['requests'][$key]['query'] = [['limit', "{{{$unit}}}"]];
                self::assertTrue($holds($silent), "{$key} sends {$unit}");
            }
        }

        unset($terms['requests']['create_on_hold'], $terms['requests']['update_on_hold']);
        self::assertTrue($holds($terms), 'a request it has not is asked nothing');

        $package = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/custom-panel-package.json'), true);
        self::assertIsArray($package);
        self::assertTrue($holds($package), 'the package sets it on the panel');
    }

    public function testAPackagePanelsServerSellsItsPackagesAndCredentialsAreWhereTheRecipeGivesThem(): void
    {
        $driver = $this->driver();
        $terms = $driver->capabilitiesOf(self::server(RecipeTest::marzban()));
        self::assertFalse($terms->packages || $terms->addDays || $terms->credentials || $terms->inbounds);

        $packageRecipe = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/custom-panel-package.json'), true);
        self::assertIsArray($packageRecipe);
        $packages = $driver->capabilitiesOf(self::server($packageRecipe));
        self::assertTrue($packages->packages);
        self::assertTrue($packages->inbounds, 'its packages');
        self::assertFalse($packages->oneInbound, 'many on sale at once');
        self::assertTrue($packages->addDays);
        self::assertTrue($packages->credentials, 'read from its answer');
        self::assertFalse($packages->ipLimit, 'the package keeps the devices: none sent');
        self::assertSame(['inbounds' => true, 'link_rotation' => false, 'configs' => false, 'packages' => true, 'add_days' => true, 'credentials' => true], $packages->traits());
        unset($packageRecipe['requests']['add_days']);
        self::assertFalse($driver->capabilitiesOf(self::server($packageRecipe))->addDays);

        $secret = RecipeTest::marzban();
        $secret['secret'] = ['length' => 8, 'chars' => 'a-z0-9'];
        self::assertTrue($driver->capabilitiesOf(self::server($secret))->credentials, 'a secret the shop makes: the shop\'s name and that secret');
    }

    public function testAServerSellsOnlyWithAPassOfItsRecipeAddressAndDelivery(): void
    {
        $driver = $this->driver();
        $server = self::server(RecipeTest::marzban());
        self::assertSame(CustomDriver::UNTRIED, $driver->problemOf($server));
        self::assertSame(CustomDriver::INCOMPLETE, $driver->problemOf(self::server(['version' => 1])));

        $fingerprint = CustomPass::fingerprint(Recipe::parse(RecipeTest::marzban()), 'https://panel.example', Delivery::Subscription);
        $server->meta = [...$server->meta ?? [], CustomPass::META => $fingerprint];
        self::assertNull($driver->problemOf($server));
        self::assertNull($this->service(ServerReadiness::class)->problem(self::with($server, ['serves_subscriptions' => true, 'is_active' => true])), 'nothing else in its way');

        foreach (['another address' => ['base_url' => 'https://other.example'], 'another delivery' => ['meta' => [...$server->meta, 'delivery' => 'configs']]] as $case => $change) {
            self::assertSame(CustomDriver::UNTRIED, $driver->problemOf(self::with($server, $change)), $case);
        }
        $changed = RecipeTest::marzban();
        $changed['names']['max'] = 30;
        self::assertSame(CustomDriver::UNTRIED, $driver->problemOf(self::with($server, ['meta' => ['recipe' => Recipe::parse($changed)->toArray(), CustomPass::META => $fingerprint]])), 'another recipe');
    }

    public function testASaveKeepsAPassOfWhatItSavesAndRefusesAnyOther(): void
    {
        $driver = $this->driver();
        $recipe = Recipe::parse(RecipeTest::marzban());
        $columns = ['base_url' => 'https://panel.example', 'meta' => ['recipe' => $recipe->toArray(), 'delivery' => 'both']];
        $fingerprint = CustomPass::fingerprint($recipe, 'https://panel.example', Delivery::Both);
        $pass = $this->service(CustomPass::class)->token($fingerprint);

        self::assertSame([CustomPass::META => $fingerprint], $driver->besideForm(['recipe_pass' => $pass], $columns, null));
        self::assertSame([], $driver->besideForm([], $columns, null), 'none sent, none kept');
        self::assertSame([CustomPass::META => 'kept'], $driver->besideForm([], $columns, self::server(RecipeTest::marzban(), [CustomPass::META => 'kept'])), 'the one kept stays');

        $other = $columns;
        $other['meta']['delivery'] = 'subscription';
        $refused = self::refused(static fn() => $driver->besideForm(['recipe_pass' => $pass], $other, null));
        self::assertSame([CustomDriver::PASS_REFUSED], $refused['recipe_pass']);
        self::assertSame([CustomDriver::PASS_REFUSED], self::refused(static fn() => $driver->besideForm(['recipe_pass' => 'forged'], $columns, null))['recipe_pass']);
    }

    public function testItIsRegisteredLast(): void
    {
        $all = $this->service(ProviderRegistry::class)->all();

        self::assertInstanceOf(CustomDriver::class, end($all));
        self::assertInstanceOf(PanelDriver::class, $this->service(ProviderRegistry::class)->find('custom'));
    }

    private function driver(): CustomDriver
    {
        return $this->service(CustomDriver::class);
    }

    /**
     * An unsaved custom server keeping `$recipe` (and `$meta` beside it).
     *
     * @param array<string, mixed> $recipe
     * @param array<string, mixed> $meta
     */
    private static function server(array $recipe, array $meta = []): Server
    {
        $parsed = Recipe::tryParse($recipe);

        return new Server(['name' => 'CP', 'driver' => 'custom', 'base_url' => 'https://panel.example', 'username' => 'admin', 'password' => 'p', 'meta' => ['recipe' => $parsed?->toArray() ?? $recipe] + $meta]);
    }

    /** @param array<string, mixed> $changes */
    private static function with(Server $server, array $changes): Server
    {
        $copy = $server->replicate();
        $copy->forceFill($changes);

        return $copy;
    }

    /**
     * @param \Closure(): mixed $call
     * @return array<string, list<string>>
     */
    private static function refused(\Closure $call): array
    {
        try {
            $call();
        } catch (ValidationException $e) {
            return $e->errors();
        }

        self::fail('nothing refused');
    }

    /** @param \Closure(): mixed $call */
    private static function thrown(\Closure $call): ?\Throwable
    {
        try {
            $call();
        } catch (\Throwable $e) {
            return $e;
        }

        return null;
    }
}
