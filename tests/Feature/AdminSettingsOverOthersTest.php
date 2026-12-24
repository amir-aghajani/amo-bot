<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database\ChangeFeed;
use App\Core\Exceptions\SettingsChangedException;
use App\Core\Forms\Form;
use App\Modules\Settings\Services\BotSettingsScreen;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\BotState;
use App\Modules\Telegram\Keyboard\KeyboardLayouts;
use App\Modules\Telegram\Models\CustomEmoji;
use cebe\openapi\spec\Parameter;
use cebe\openapi\spec\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;

/**
 * Two people on one settings page (Core\Forms\OpenedSettings): a form opened before someone else's save is refused with
 * what the settings are now, and saves over them only once it says so; what the form does not hold, a save sent again and
 * a client that does not say what it opened are never refused. And the panels' live view follows the settings.
 */
final class AdminSettingsOverOthersTest extends HttpTestCase
{
    /** The database's form again, tried before it is saved, or saved while nobody else is there: the installer's. */
    private const SAVES_NOTHING = ['POST /settings/config/database/test', 'POST /api/install/database'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->configFile([
            'APP_NAME' => 'AmoBot', 'APP_URL' => 'http://localhost', 'APP_KEY' => 'base64:x', 'APP_TIMEZONE' => 'Asia/Tehran',
            'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306', 'DB_DATABASE' => 'amobot', 'DB_USERNAME' => 'root', 'DB_PASSWORD' => 'old pass',
        ]);
        $this->probedDatabase('mysql');
        CustomEmoji::query()->create(['emoji_id' => '111', 'emoji' => '✅']);
        CustomEmoji::query()->create(['emoji_id' => '222', 'emoji' => '❤️']);
        $this->loginAsAdmin();
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, array<string, mixed>, array<string, mixed>, string}> The method, the path, a form, what one person changes of it, what the other does, the name it is refused by */
    public static function pages(): iterable
    {
        $wallet = ['topup_min' => '50,000', 'topup_presets' => '100000، 200000', 'topup_random_count' => '0', 'topup_random_min' => '50000', 'topup_random_max' => '500000', 'topup_random_round' => '1000', 'topup_unique_max' => '0'];
        yield 'a group of the bot\'s settings' => ['PUT', '/bot/settings/wallet', $wallet, ['topup_min' => '30000'], ['topup_min' => '40000'], 'topup_min'];
        yield 'a list of one, another field changed by the second' => ['PUT', '/bot/settings/wallet', $wallet, ['topup_presets' => '300000'], ['topup_min' => '40000'], 'topup_presets'];
        yield 'the agency' => ['PUT', '/agency/settings', ['enabled' => true, 'default_credit' => '0', 'traffic_presets' => '50, 100', 'traffic_min' => '10', 'term_days' => '0', 'monthly_minimum' => '0', 'warn_days' => '3'], ['warn_days' => '5'], ['warn_days' => '7'], 'warn_days'];
        yield 'the shop\'s name in config.php' => ['PUT', '/settings/config/app', ['name' => 'AmoBot', 'url' => 'http://localhost/', 'debug' => false, 'timezone' => 'Asia/Tehran'], ['name' => 'یک'], ['name' => 'دو'], 'name'];
        yield 'email in config.php' => ['PUT', '/settings/config/mail', ['transport' => 'native', 'from_address' => 'a@shop.example', 'from_name' => ''], ['from_address' => 'b@shop.example'], ['from_name' => 'فروشگاه'], 'from_address'];
        yield 'another way of sending email' => ['PUT', '/settings/config/mail', ['transport' => 'native', 'from_address' => 'a@shop.example', 'from_name' => ''], ['transport' => 'resend', 'resend_key' => 're_test_1234567890abcdef'], ['from_name' => 'فروشگاه'], 'transport'];
        yield 'SMS in config.php' => ['PUT', '/settings/config/sms', ['driver' => 'ippanel', 'api_key' => 'abcdefghijklmnop', 'from' => '3000505', 'pattern' => 'abc123', 'variable' => 'code', 'api_url' => 'https://edge.ippanel.com/v1', 'agents' => false], ['agents' => true], ['pattern' => 'xyz789'], 'agents'];
        yield 'the main bot in config.php' => ['PUT', '/settings/config/telegram', ['username' => 'amo_shop_bot', 'poll_timeout' => '30', 'api_url' => 'https://api.telegram.org'], ['poll_timeout' => '20'], ['username' => 'amo_new_bot'], 'poll_timeout'];
        yield 'the advanced ones in config.php' => ['PUT', '/settings/config/advanced', ['log_level' => 'info', 'session_lifetime' => '120', 'session_secure_cookie' => false, 'http_timeout' => '30'], ['log_level' => 'debug'], ['http_timeout' => '20'], 'log_level'];
        yield 'the database in config.php' => ['PUT', '/settings/config/database', ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '3306', 'database' => 'amobot', 'username' => 'root', 'socket' => '', 'prefix' => ''], ['database' => 'one'], ['database' => 'two'], 'database'];
        yield 'the rates\' numbers' => ['PATCH', '/rates/settings', ['rounding_step' => 1000, 'threshold' => '1', 'max_age_hours' => '6', 'spike' => '20', 'agreement' => '3'], ['spike' => '30'], ['spike' => '40'], 'spike'];
        yield 'a currency' => ['PATCH', '/rates/settings', ['currencies' => ['USDT' => ['enabled' => true, 'sources' => ['nobitex'], 'symbols' => [], 'side' => 'last', 'markup' => '0']]], ['currencies' => ['USDT' => ['markup' => '2.50']]], ['currencies' => ['USDT' => ['markup' => '3']]], 'currencies.USDT.markup'];
        yield 'a source of rates' => ['PATCH', '/rates/settings', ['sources' => ['tgju' => ['base_url' => 'https://a.example.com']]], ['sources' => ['tgju' => ['base_url' => 'https://b.example.com']]], ['sources' => ['tgju' => ['base_url' => 'https://c.example.com']]], 'sources.tgju.base_url'];
        yield 'the website' => ['PATCH', '/website', ['enabled' => false, 'url' => 'https://shop.example', 'origins' => []], ['url' => 'https://one.example'], ['url' => 'https://two.example'], 'url'];
        yield 'the website\'s captcha' => ['PATCH', '/website', ['captcha' => ['driver' => 'turnstile', 'site_key' => '0x4AAA', 'secret_key' => '0x4SSS']], ['captcha' => ['driver' => 'altcha']], ['captcha' => ['driver' => 'none']], 'captcha.driver'];
        yield 'the mini app' => ['PATCH', '/mini-app', ['title' => '', 'accent_color' => ''], ['title' => 'یک'], ['title' => 'دو'], 'title'];
        yield 'a keyboard' => ['PUT', '/keyboards/' . KeyboardLayouts::START,['type' => 'reply', 'rows' => [[['action' => 'buy', 'label' => ' خرید ', 'style' => null, 'icon' => null]]]], ['type' => 'inline'], ['rows' => [[['action' => 'support', 'label' => 'پشتیبانی', 'style' => null, 'icon' => null]]]], 'type'];
        yield 'the premium texts' => ['PUT', '/bot/premium-texts', ['enabled' => false, 'items' => [['emoji' => '✅', 'emoji_id' => '111']]], ['items' => []], ['items' => [['emoji' => '❤️', 'emoji_id' => '222']]], 'items'];
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, mixed> $theirs
     * @param array<string, mixed> $mine
     */
    #[DataProvider('pages')]
    public function testTheSecondOfTwoPeopleIsToldAndSavesOverOnlyOnPurpose(string $method, string $path, array $form, array $theirs, array $mine, string $name): void
    {
        self::assertSame(200, $this->sent($method, $path, $form)->getStatusCode());
        // What the page opened next would send untouched: a secret is not among it.
        $opened = self::withoutSecrets($form);

        $first = $this->sent($method, $path, self::with($opened, $theirs) + ['opened' => ['values' => $opened]]);
        self::assertSame(200, $first->getStatusCode(), 'nobody changed anything since: ' . $first->getBody());

        $late = $this->sent($method, $path, self::with($opened, $mine) + ['opened' => ['values' => $opened]]);
        $this->assertRefusedUnder('opened', SettingsChangedException::CHANGED_SINCE, $late);
        $answer = $this->decode($late);
        self::assertSame(['opened'], array_keys($answer['errors']));
        self::assertSame([$name], array_keys($answer['now']), 'what changed, and nothing else');

        $over = $this->sent($method, $path, self::with($opened, $mine) + ['opened' => ['values' => $opened, 'save_over' => true]]);
        self::assertSame(200, $over->getStatusCode(), 'told, they chose their own: ' . $over->getBody());
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, mixed> $theirs
     * @param array<string, mixed> $mine
     */
    #[DataProvider('pages')]
    public function testASaveSentAgainAndOneThatDoesNotSayWhatItOpenedAreNotAsked(string $method, string $path, array $form, array $theirs, array $mine): void
    {
        $this->sent($method, $path, $form);
        $opened = self::withoutSecrets($form);
        $save = self::with($opened, $theirs) + ['opened' => ['values' => $opened]];

        self::assertSame(200, $this->sent($method, $path, $save)->getStatusCode());
        self::assertSame(200, $this->sent($method, $path, $save)->getStatusCode(), 'sent again after no answer: what it asks for is there already');
        self::assertSame(200, $this->sent($method, $path, self::with($opened, $mine))->getStatusCode(), 'a client that does not say: the last save wins, as ever');
    }

    /**
     * Told of the first change, the panels save over it by naming it as what the form was made on: what a third person
     * changed since is asked about like the first, on every page.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $theirs
     * @param array<string, mixed> $mine
     */
    #[DataProvider('pages')]
    public function testASaveOverTheCopyItsReaderWasShownIsRefusedForAThirdPersonsChange(string $method, string $path, array $form, array $theirs, array $mine, string $name): void
    {
        $this->sent($method, $path, $form);
        $opened = self::withoutSecrets($form);
        $shown = self::with($opened, $theirs);
        self::assertSame(200, $this->sent($method, $path, $shown)->getStatusCode());
        // The third person: the first's change taken back, its secret typed again where it has one.
        self::assertSame(200, $this->sent($method, $path, $form)->getStatusCode());

        // A save that changes the very setting: one that sends what the third person left is no conflict.
        $over = self::with($opened, array_intersect_key($mine, $theirs) === [] ? self::otherwise($theirs) : $mine);
        $late = $this->sent($method, $path, $over + ['opened' => ['values' => $shown]]);
        $this->assertRefusedUnder('opened', SettingsChangedException::CHANGED_SINCE, $late);
        self::assertSame([$name], array_keys($this->decode($late)['now']));

        $told = $this->sent($method, $path, $over + ['opened' => ['values' => $opened]]);
        self::assertSame(200, $told->getStatusCode(), 'made on what is kept now: ' . $told->getBody());
    }

    public function testTheServersTestTermsAreASettingsPageToo(): void
    {
        $path = '/servers/' . $this->sellingServer()->id . '/test-account';
        $terms = ['test_enabled' => false, 'test_traffic_mb' => '500', 'test_duration_hours' => '24', 'test_on_hold' => true];
        $this->sent('PUT', $path, $terms);

        self::assertSame(200, $this->sent('PUT', $path, ['test_traffic_mb' => '300', 'opened' => ['values' => $terms]] + $terms)->getStatusCode());
        $late = $this->sent('PUT', $path, ['test_duration_hours' => '48', 'opened' => ['values' => $terms]] + $terms);
        $this->assertRefusedUnder('opened', SettingsChangedException::CHANGED_SINCE, $late);
        self::assertSame(['test_traffic_mb' => 300], $this->decode($late)['now']);
    }

    public function testTheTimingsOfTheTasksAreASettingsPageToo(): void
    {
        $timings = [];
        foreach ($this->decode($this->get('/api/admin/schedule'))['schedule']['tasks'] as $task) {
            $timings += array_column($task['fields'], 'value', 'name') + [$task['start']['name'] => $task['start']['value']];
        }

        self::assertSame(200, $this->sent('PUT', '/schedule', ['auto_renew_minutes' => 20, 'opened' => ['values' => $timings]] + $timings)->getStatusCode());
        $late = $this->sent('PUT', '/schedule', ['send_backups_minutes' => 120, 'opened' => ['values' => $timings]] + $timings);
        $this->assertRefusedUnder('opened', SettingsChangedException::CHANGED_SINCE, $late);
        self::assertSame(['auto_renew_minutes' => 20], $this->decode($late)['now']);
    }

    /** A settings page is one whose save takes `opened`: each the API describes is tried above. */
    public function testEverySettingsPageOfThePanelsIsTriedAbove(): void
    {
        $described = [];
        foreach (self::apiDescription()->paths as $path => $item) {
            foreach ($item->getOperations() as $method => $operation) {
                foreach ($operation->requestBody->content ?? [] as $content) {
                    if (self::takesOpened($content->schema)) {
                        $described[] = strtoupper((string) $method) . ' ' . preg_replace('~^/api/(?:admin|\{panel\})~', '', (string) $path);
                    }
                }
            }
        }
        $tried = ['PUT /schedule', 'PUT /servers/{id}/test-account'];
        foreach (self::pages() as [$method, $path]) {
            $tried[] = "{$method} " . preg_replace(['~^(/(?:bot/settings|settings/config))/\w+\z~', '~^/keyboards/\w+\z~'], ['$1/{group}', '/keyboards/{name}'], $path);
        }

        self::assertEqualsCanonicalizing(array_values(array_diff(array_unique($described), self::SAVES_NOTHING)), array_values(array_unique($tried)), 'a settings page nobody\'s save over another\'s is tried on: give it a line in pages()');
        $groups = self::apiDescription()->paths->getPath('/api/admin/settings/config/{group}')->parameters[0] ?? null;
        self::assertInstanceOf(Parameter::class, $groups);
        self::assertSame('group', $groups->name);
        foreach ($groups->schema->enum ?? self::fail('no groups') as $group) {
            self::assertContains("/settings/config/{$group}", array_column(iterator_to_array(self::pages()), 1), 'a group of config.php\'s settings: give it a line in pages()');
        }
    }

    /** Every group as its page has it is one nobody changed: the values shown, sent back as opened, refuse nothing. */
    public function testAGroupReadAndSentBackIsNeverTakenForAChangedOne(): void
    {
        $screen = $this->service(BotSettingsScreen::class);
        $groups = (new \ReflectionMethod($screen, 'groups'))->invoke($screen);
        self::assertIsArray($groups);
        self::assertGreaterThan(20, count($groups));
        $shown = $this->decode($this->get('/api/admin/bot/settings'))['settings'];
        foreach ($groups as $group) {
            self::assertInstanceOf(Form::class, $group);
            $values = array_intersect_key($shown, array_flip($screen->names($group->key)));
            $answer = $this->putJson("/api/admin/bot/settings/{$group->key}", $values + ['opened' => ['values' => $values]]);

            self::assertSame(200, $answer->getStatusCode(), "{$group->key}: {$answer->getBody()}");
        }
    }

    public function testACardIsNotRefusedForWhatAnotherCardHolds(): void
    {
        $this->patchJson('/api/admin/mini-app', ['title' => 'فروشگاه', 'announcement' => 'سلام']);
        $this->patchJson('/api/admin/mini-app', ['announcement' => 'خداحافظ']);

        // The whole page as it was opened; the card sends its own field alone.
        $saved = $this->patchJson('/api/admin/mini-app', ['title' => 'تازه', 'opened' => ['values' => ['title' => 'فروشگاه', 'announcement' => 'سلام']]]);

        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        self::assertSame(['تازه', 'خداحافظ'], [$this->decode($saved)['mini_app']['title'], $this->decode($saved)['mini_app']['announcement']]);
    }

    public function testASecretIsNeitherComparedNorToldInTheRefusal(): void
    {
        $this->configFile(['APP_NAME' => 'AmoBot', 'APP_KEY' => 'base64:x', 'CRON_TOKEN' => 'cron-token-abcdefgh1234']);
        $form = ['log_level' => 'info', 'session_lifetime' => '120', 'session_secure_cookie' => false, 'http_timeout' => '30'];
        $this->sent('PUT', '/settings/config/advanced', $form);

        $late = $this->sent('PUT', '/settings/config/advanced', ['log_level' => 'debug', 'cron_token' => 'cron-token-mine-5678', 'opened' => ['values' => ['log_level' => 'error', 'cron_token' => 'a-guess-of-the-token'] + $form]] + $form);

        self::assertSame(['log_level' => 'info'], $this->decode($late)['now']);
        self::assertStringNotContainsString('1234', (string) $late->getBody());
    }

    public function testTheLiveViewFollowsEverySettingAndNotTheBotsHeartbeat(): void
    {
        $feed = $this->service(ChangeFeed::class);
        $moved = static function (\Closure $write) use ($feed): bool {
            $before = $feed->versions()['settings'] ?? 0;
            $write();

            return ($feed->versions()['settings'] ?? 0) > $before;
        };

        self::assertTrue($moved(fn() => $this->service(Settings::class)->set('wallet.topup_min', 1)), 'the bot\'s own management writes here');
        self::assertTrue($moved(fn() => $this->patchJson('/api/admin/website', ['url' => 'https://shop.example'])));
        self::assertTrue($moved(fn() => $this->patchJson('/api/admin/mini-app', ['title' => 'فروشگاه'])));
        self::assertTrue($moved(fn() => $this->putJson('/api/admin/settings/config/app', ['name' => 'تازه', 'url' => 'http://localhost', 'debug' => false, 'timezone' => 'Asia/Tehran'])), 'config.php, which is no table');
        self::assertFalse($moved(fn() => $this->service(BotState::class)->heartbeat()), 'said with every poll, and no setting');
    }

    /** Whether a request's body, or one of its shapes, takes `opened`. */
    private static function takesOpened(mixed $schema): bool
    {
        self::assertInstanceOf(Schema::class, $schema);

        return isset($schema->properties['opened']) || array_filter([...$schema->allOf ?? [], ...$schema->oneOf ?? [], ...$schema->anyOf ?? []], self::takesOpened(...)) !== [];
    }

    /** @param array<string, mixed> $body */
    private function sent(string $method, string $path, array $body): ResponseInterface
    {
        return $method === 'PUT' ? $this->putJson("/api/admin{$path}", $body) : $this->patchJson("/api/admin{$path}", $body);
    }

    /**
     * `$form` with `$changes`: a list or a captcha of another driver put in whole, a currency's or a source's field alone.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private static function with(array $form, array $changes): array
    {
        foreach ($changes as $name => $value) {
            $form[$name] = in_array($name, ['currencies', 'sources'], true) ? array_replace_recursive($form[$name], $value) : $value;
        }

        return $form;
    }

    /**
     * Another value for the setting `$theirs` changes, for the pages whose second person changes another one.
     *
     * @param array<string, mixed> $theirs
     * @return array<string, mixed>
     */
    private static function otherwise(array $theirs): array
    {
        return match (array_key_first($theirs)) {
            'topup_presets' => ['topup_presets' => '400000'],
            'from_address' => ['from_address' => 'c@shop.example'],
            'transport' => ['transport' => 'smtp', 'host' => 'mail.shop.example', 'port' => '587', 'encryption' => 'tls', 'username' => ''],
            'agents' => ['agents' => true],
            'poll_timeout' => ['poll_timeout' => '25'],
            'log_level' => ['log_level' => 'error'],
            'type' => ['type' => 'inline'],
            default => self::fail('give this page a third value'),
        };
    }

    /**
     * @param array<string, mixed> $form
     * @return array<string, mixed>
     */
    private static function withoutSecrets(array $form): array
    {
        $secrets = ['api_key' => true, 'secret_key' => true];

        return array_map(static fn(mixed $value): mixed => is_array($value) ? array_diff_key($value, $secrets) : $value, array_diff_key($form, $secrets));
    }
}
