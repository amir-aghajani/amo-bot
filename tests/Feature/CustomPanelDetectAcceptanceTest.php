<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Drivers\Custom\Detect\ApiDescription;
use App\Modules\Providers\Drivers\Custom\Detect\Draft;
use App\Modules\Providers\Drivers\Custom\Detect\Finding;
use App\Modules\Providers\Drivers\Custom\Detect\LiveChecks;
use App\Modules\Providers\Drivers\Custom\Detect\RecipeBuilder;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Drivers\Custom\Trial\CustomTrial;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Services\ServerService;
use App\Modules\Providers\Support\PanelHttp;
use Illuminate\Support\Carbon;
use Tests\Support\FakeCustomPanel;
use Tests\Support\FakePackagePanel;
use Tests\TestCase;

/**
 * «پنل سفارشی» builds its recipe from a panel's API description, and the recipe works: each description under
 * tests/Fixtures/custom-detect/ is read and built; the test plays the owner — it confirms each `confirm` finding as the
 * description truly means it (the guess checked against what the panel does) and fills nothing —; the recipe then passes
 * Recipe::parse(), the connection test and a full test run on the fake panel the description describes. A description
 * without users gives no recipe and says why.
 */
final class CustomPanelDetectAcceptanceTest extends TestCase
{
    private const NOW = '2026-12-07 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(new Carbon(self::NOW, 'UTC'));
    }

    public function testThePackagePanelsDescriptionGivesARecipeThatPassesAFullRun(): void
    {
        $panel = $this->outgoingFake(FakePackagePanel::class);
        [$description, $draft] = self::built('package-panel.yaml');

        self::assertArrayHasKey('packages', (array) $draft->recipe, 'a package panel\'s');
        self::assertSame([], self::parts($draft, Finding::MISSING), 'nothing for the owner to fill');
        self::assertSame(['names'], self::parts($draft, Finding::CONFIRM), 'the description bounds no name the shop sends');
        $recipe = (array) $draft->recipe;
        // The owner confirms the rule of names: the panel takes any name for a user, and the safe rule fits it.
        self::assertSame(['min' => 3, 'max' => 32, 'chars' => 'a-z0-9_', 'lowercase' => true], $recipe['names']);
        self::assertSame(['create', 'get', 'update', 'delete', 'enable', 'disable', 'list', 'packages', 'renew', 'add_days', 'balance'], array_keys($recipe['requests']));
        self::assertTrue($recipe['user']['many'], 'the user searched for in the list by its name');

        $form = self::form($description, $recipe) + ['api_token' => FakePackagePanel::TOKEN, 'delivery' => 'subscription_credentials', 'package' => FakePackagePanel::PLAN_15, 'confirm_cost' => true];
        self::assertSame('https://panel.example' . FakePackagePanel::BASE, $form['base_url'], 'the address the description\'s server gives, the fake\'s own');
        $this->connectionPasses($form, $recipe);
        $run = $this->service(CustomTrial::class)->run($form, 'owner-detect-a');

        self::assertTrue($run['ok'], self::failures($run));
        self::assertSame([1, 1], [$panel->purchases('store'), $panel->purchases('add-plan')], 'one create and one renewal bought');
        self::assertSame([], $panel->clients, 'the test user deleted');
    }

    public function testTheCreditCheckPassesOnlyWhereItReadsTheCredit(): void
    {
        $this->outgoingFake(FakePackagePanel::class);
        [$description, $draft] = self::built('package-panel.yaml');
        $recipe = (array) $draft->recipe;
        $form = self::form($description, $recipe) + ['api_token' => FakePackagePanel::TOKEN, 'delivery' => 'subscription_credentials', 'package' => FakePackagePanel::PLAN_15, 'confirm_cost' => true];
        $server = $this->service(ServerService::class)->draft($form);
        $balance = static fn(array $run): ?array => array_values(array_filter((array) $run['checks'], static fn(array $check): bool => $check['step'] === 'balance'))[0] ?? null;

        self::assertTrue($balance($this->service(LiveChecks::class)->run($server, $recipe, $description->operations))['ok'] ?? null);

        // The credit at a place the answer does not have: the panel answered, but nothing was read — no pass.
        $recipe['balance'] = ['available' => 'nowhere.to.be.found'];
        $check = $balance($this->service(LiveChecks::class)->run($server, $recipe, $description->operations));
        self::assertFalse($check['ok'] ?? null);
        self::assertStringContainsString('نه اعتبار مانده', (string) ($check['note'] ?? ''));
    }

    public function testTheTermsPanelsOpenApi31DescriptionGivesARecipeThatPassesAFullRun(): void
    {
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        [$description, $draft] = self::built('terms-panel.json');

        self::assertArrayNotHasKey('packages', (array) $draft->recipe);
        self::assertSame([], self::parts($draft, Finding::MISSING));
        // A FastAPI description states no unit, no time format, no "no limit" and no rule of names: each the owner's to confirm.
        self::assertSame(['names', 'values.unlimited_traffic', 'values.never_expires', 'user.used.unit', 'user.limit.unit', 'user.expire.unit', 'user.on_hold.unit'], self::parts($draft, Finding::CONFIRM));
        $recipe = (array) $draft->recipe;
        // The owner confirms what the panel truly keeps: bytes, unix seconds, a waiting term in seconds, 0 for no limit.
        self::assertSame(['bytes', 'bytes', 'unix', 'seconds'], [$recipe['user']['used']['unit'], $recipe['user']['limit']['unit'], $recipe['user']['expire']['unit'], $recipe['user']['on_hold']['unit']]);
        self::assertSame(['zero', 'zero'], [$recipe['values']['unlimited_traffic'], $recipe['values']['never_expires']]);
        self::assertStringContainsString('"data_limit":"{{traffic_bytes}}"', $recipe['requests']['create']['body']['json']);
        self::assertStringContainsString('"expire":"{{expire_unix}}"', $recipe['requests']['create']['body']['json']);
        self::assertSame('login', $recipe['auth']['mode']);
        self::assertSame(['status' => [404], 'path' => 'detail', 'contains' => 'user not found'], $recipe['errors']['not_found'], 'the words of its 404 example');

        $form = self::form($description, $recipe) + ['username' => FakeCustomPanel::USERNAME, 'password' => FakeCustomPanel::PASSWORD, 'delivery' => 'subscription'];
        $this->connectionPasses($form, $recipe);
        $run = $this->service(CustomTrial::class)->run($form, 'owner-detect-b');

        self::assertTrue($run['ok'], self::failures($run));
        self::assertSame(['configs'], array_column(array_filter($run['steps'], static fn(array $step): bool => $step['skipped']), 'step'), 'every step but the configs request it has not');
        self::assertSame([], $panel->users, 'the test user deleted');
        $this->waitingTermWorks($form, $recipe, $panel);
    }

    public function testTheTermsPanelsSwagger2DescriptionGivesARecipeThatPassesAFullRun(): void
    {
        $panel = $this->outgoingFake(FakeCustomPanel::class);
        [$description, $draft] = self::built('terms-panel-swagger2.json');

        self::assertSame([], self::parts($draft, Finding::MISSING));
        self::assertSame(['names', 'user.on_hold.unit'], self::parts($draft, Finding::CONFIRM), 'its units, formats and "no limit" stated in words, the waiting term\'s not');
        $recipe = (array) $draft->recipe;
        self::assertSame('seconds', $recipe['user']['on_hold']['unit'], 'the owner confirms seconds, as the panel keeps it');
        self::assertSame('/admin/token', $recipe['auth']['login']['request']['path'], 'the token URL under the base path');
        self::assertSame(['status' => [404], 'path' => 'detail', 'contains' => 'user not found'], $recipe['errors']['not_found'], 'the words of its error field\'s example');

        $form = self::form($description, $recipe) + ['username' => FakeCustomPanel::USERNAME, 'password' => FakeCustomPanel::PASSWORD, 'delivery' => 'subscription'];
        self::assertSame('https://panel.example/api', $form['base_url']);
        $this->connectionPasses($form, $recipe);
        $run = $this->service(CustomTrial::class)->run($form, 'owner-detect-c');

        self::assertTrue($run['ok'], self::failures($run));
        self::assertSame([], $panel->users);
        $this->waitingTermWorks($form, $recipe, $panel);
    }

    public function testADescriptionWithoutUsersGivesNoRecipeAndSaysWhy(): void
    {
        [, $draft] = self::built('no-users.json');

        self::assertNull($draft->recipe);
        self::assertCount(1, $draft->findings);
        self::assertSame(['part' => 'requests', 'label' => 'درخواست‌ها', 'state' => Finding::MISSING], array_slice($draft->findings[0]->toArray(), 0, 3));
        self::assertStringContainsString('کاربرها', $draft->findings[0]->note);
    }

    /**
     * The description in `$file` and what the builder made of it.
     *
     * @return array{ApiDescription, Draft}
     */
    private static function built(string $file): array
    {
        $description = ApiDescription::read((string) file_get_contents(dirname(__DIR__) . '/Fixtures/custom-detect/' . $file));
        $draft = RecipeBuilder::build($description);
        if ($draft->recipe !== null) {
            Recipe::parse($draft->recipe);
        }

        return [$description, $draft];
    }

    /**
     * The parts of `$draft`'s findings in `$state`, in order.
     *
     * @return list<string>
     */
    private static function parts(Draft $draft, string $state): array
    {
        return array_values(array_map(static fn(Finding $finding): string => $finding->part, array_filter($draft->findings, static fn(Finding $finding): bool => $finding->state === $state)));
    }

    /**
     * A server form of `$recipe` on the fake panel: «آدرس پنل» the fake's address with the description's server path,
     * as the owner is told to set it.
     *
     * @param array<string, mixed> $recipe
     * @return array<string, mixed>
     */
    private static function form(ApiDescription $description, array $recipe): array
    {
        $path = rtrim((string) parse_url($description->servers[0] ?? '', PHP_URL_PATH), '/');

        return ['driver' => 'custom', 'name' => 'Detected', 'base_url' => 'https://panel.example' . $path, 'recipe' => $recipe, 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
    }

    /**
     * «تست اتصال» of `$recipe` with `$form`'s connection: it throws when it fails.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $recipe
     */
    private function connectionPasses(array $form, array $recipe): void
    {
        $this->service(CustomDriver::class)
            ->connectWith($this->service(ServerService::class)->draft($form), $this->service(PanelHttp::class), Recipe::parse($recipe))
            ->testConnection();
        $this->addToAssertionCount(1);
    }

    /**
     * A service whose term starts at its first connection, made by the recipe's on-hold create — which the full run
     * does not send —, reads back as waiting that long.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $recipe
     */
    private function waitingTermWorks(array $form, array $recipe, FakeCustomPanel $panel): void
    {
        $provider = $this->service(CustomDriver::class)->connectWith($this->service(ServerService::class)->draft($form), $this->service(PanelHttp::class), Recipe::parse($recipe));

        $made = $provider->createClient([], new ClientSpec('waiting_1', 1024 ** 3, Expiry::afterFirstUse(3 * 86400)));

        self::assertSame(['on_hold', 3 * 86400], [$panel->users['waiting_1']['status'] ?? null, $panel->users['waiting_1']['on_hold_expire_duration'] ?? null]);
        self::assertSame(3 * 86400, $made->expiry->pendingSeconds());
        self::assertTrue($made->enabled);
    }

    /** @param array<string, mixed> $run A test run: what failed, to read when it did */
    private static function failures(array $run): string
    {
        $failed = array_filter($run['steps'], static fn(array $step): bool => !$step['ok'] && !$step['skipped']);

        return (string) json_encode(array_map(static fn(array $step): array => [$step['step'], $step['problem'], $step['request']['url'] ?? null, $step['answer'] ?? null], $failed), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
