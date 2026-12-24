<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database\OpenedRow;
use App\Modules\Agency\Services\AgencyActions;
use App\Modules\Agency\Tasks\AgencyStandingTask;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\AgentRestrictions;
use App\Modules\Catalog\Services\PlanService;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Providers\Services\PanelBalances;
use App\Modules\Providers\Services\ServerHealth;
use App\Modules\Tutorials\Enums\PlatformKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialPlatform;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\HttpTestCase;

/**
 * Two people editing one row (OpenedRow): a form of any kind the panels edit whole — a discount code's, a plan's, a
 * payment method's, a server's … — opened before someone else's save is refused whole, and theirs stands; what no form
 * holds — its place in the list, a use of it, what a panel's sync wrote on a server — holds no save back.
 */
final class AdminFormsOverOthersTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // One second throughout: two saves in it are told apart all the same.
        Carbon::setTestNow('2026-12-01 09:00:00');
        $this->loginAsAdmin();
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, string, list<int|string>, string|null}> The path, the list's key, a form, a field of it, two values as saved, the switch that is flipped too */
    public static function forms(): iterable
    {
        yield 'a discount code' => ['/discount-codes', 'codes', ['code' => 'NOWRUZ', 'type' => 'percent', 'value' => 20, 'first_purchase_only' => false, 'enabled' => true], 'note', ['نوروز', 'یلدا'], 'enabled'];
        yield 'a sale' => ['/sales', 'sales', ['name' => 'نوروز', 'percent' => 20, 'enabled' => true], 'percent', [30, 40], 'enabled'];
        yield 'a loyalty tier' => ['/loyalty/tiers', 'tiers', ['name' => 'طلایی', 'min_spent' => 500000, 'discount_percent' => 5, 'cashback_percent' => 0], 'discount_percent', [6, 7], null];
        yield 'a cashback rule' => ['/cashback/rules', 'rules', ['percent' => 5, 'order_types' => ['purchase']], 'percent', [6, 7], 'enabled'];
        yield 'a slice of the wheel' => ['/wheel/prizes', 'prizes', ['label' => 'پوچ', 'kind' => 'nothing', 'weight' => 5, 'enabled' => true], 'weight', [6, 7], 'enabled'];
        yield 'a plan' => ['/plans', 'plans', ['name' => 'یک‌ماهه', 'price' => '120000', 'duration_hours' => '720', 'traffic_gb' => '30', 'ip_limit' => '1', 'servers' => [], 'is_active' => true], 'description', ['سریع', 'ارزان'], 'is_active'];
        yield 'a plan category' => ['/plans/categories', 'categories', ['name' => 'ماهانه', 'emoji_id' => null, 'is_active' => true], 'name', ['سالانه', 'اقتصادی'], 'is_active'];
        yield 'a customer group' => ['/customer-groups', 'groups', ['name' => 'VIP', 'agent_pricing' => false, 'with_referrals' => false], 'name', ['ویژه', 'همکاران'], null];
        yield 'an agency level' => ['/agency/levels', 'levels', ['name' => 'طلایی', 'price_per_gb' => '3000'], 'name', ['نقره‌ای', 'برنزی'], null];
        yield 'a payment method' => ['/payment-methods', 'methods', ['label' => 'کارت ملت', 'instructions' => '', 'cards' => [['number' => '6037997700001119', 'holder' => 'AmoBot']]], 'min_account_days', [10, 20], 'enabled'];
        yield 'a device of the tutorials' => ['/tutorials/platforms', 'platforms', ['name' => 'تلویزیون', 'kind' => 'other', 'note' => null, 'is_active' => true], 'note', ['سریع', 'ساده'], 'is_active'];
        yield 'a guide' => ['/tutorials/guides', 'guides', ['title' => 'AmoTun', 'body' => null, 'links' => [], 'is_active' => true], 'body', ['نصب کنید', 'باز کنید'], 'is_active'];
        yield 'a link of a guide' => ['/tutorials/media', 'media', ['url' => 'https://www.aparat.com/v/abc12', 'label' => 'ویدیو'], 'caption', ['نصب', 'اتصال'], null];
    }

    /**
     * @param array<string, mixed> $form
     * @param list<int|string> $values
     */
    #[DataProvider('forms')]
    public function testAFormOpenedBeforeSomeoneElsesSaveChangesNothing(string $path, string $list, array $form, string $field, array $values, ?string $switch): void
    {
        [$theirs, $mine] = $values;
        $form = $this->placed($path, $form);
        $row = $this->made($path, $list, $form);
        $opened = $row['updated_at'];
        self::assertSame('2026-12-01T09:00:00+00:00', $opened);

        self::assertSame(200, $this->putJson("/api/admin{$path}/{$row['id']}", ['updated_at' => $opened, $field => $theirs] + $form)->getStatusCode());
        $this->assertRefusedUnder('updated_at', OpenedRow::CHANGED_SINCE, $late = $this->putJson("/api/admin{$path}/{$row['id']}", ['updated_at' => $opened, $field => $mine] + $form));
        self::assertSame(['updated_at'], array_keys($this->decode($late)['errors']));
        $now = $this->row($path, $list, $row['id']);
        self::assertSame($theirs, $now[$field], 'the first save stands');

        if ($switch !== null) {
            $this->patchJson("/api/admin{$path}/{$row['id']}", [$switch => false]);
            $this->assertRefusedUnder('updated_at', OpenedRow::CHANGED_SINCE, $this->putJson("/api/admin{$path}/{$row['id']}", ['updated_at' => $now['updated_at'], $field => $mine] + $form));
            $now = $this->row($path, $list, $row['id']);
            self::assertFalse($now[$switch], 'switched off meanwhile: not on again');
        }

        self::assertSame(200, $this->putJson("/api/admin{$path}/{$row['id']}", ['updated_at' => $now['updated_at'], $field => $mine] + $form)->getStatusCode(), 'opened again: saved');
        self::assertSame(200, $this->putJson("/api/admin{$path}/{$row['id']}", [$field => $theirs] + $form)->getStatusCode(), 'a client that says nothing of it is not asked');
        self::assertSame($theirs, $this->row($path, $list, $row['id'])[$field]);
    }

    /**
     * A row written outside AmoBot has no `updated_at`: it is edited all the same, and told from one saved since.
     *
     * @param array<string, mixed> $form
     * @param list<int|string> $values
     */
    #[DataProvider('forms')]
    public function testARowWithNoTimeOfItsLastSaveIsEditedToo(string $path, string $list, array $form, string $field, array $values): void
    {
        $form = $this->placed($path, $form);
        $row = $this->made($path, $list, $form);
        $this->db()->table(strtr(ltrim($path, '/'), ['plans/' => 'plan_', 'tutorials/' => 'tutorial_', '/' => '_', '-' => '_']))->update(['updated_at' => null]);
        self::assertNull($this->row($path, $list, $row['id'])['updated_at']);

        self::assertSame(200, $this->putJson("/api/admin{$path}/{$row['id']}", ['updated_at' => null, $field => $values[0]] + $form)->getStatusCode());
        self::assertSame(422, $this->putJson("/api/admin{$path}/{$row['id']}", ['updated_at' => null, $field => $values[1]] + $form)->getStatusCode(), 'saved since');
        self::assertSame($values[0], $this->row($path, $list, $row['id'])[$field]);
    }

    /** A plan's servers alone are a save of it too; its place, a copy put before it and the owner keeping it from an agent's shop are none. */
    public function testWhatAPlansFormHoldsIsASaveOfItAndWhatItDoesNotIsNone(): void
    {
        [$server, $other] = [$this->sellingServer('آلمان'), $this->sellingServer('هلند')];
        [$first, $plan] = [$this->plan(['name' => 'یک'], $server), $this->plan(['name' => 'دو'], $server)];
        $opened = $this->row('/plans', 'plans', $plan->id)['updated_at'];
        $form = ['name' => 'دو', 'price' => '120000', 'duration_hours' => '720', 'traffic_gb' => '30', 'ip_limit' => '1', 'is_active' => true];

        Carbon::setTestNow('2026-12-01 09:05:00');
        $this->postJson('/api/admin/plans/reorder', ['ids' => [$plan->id, $first->id]]);
        $this->postJson('/api/admin/plans/reorder', ['ids' => [$first->id, $plan->id]]);
        $this->postJson("/api/admin/plans/{$first->id}/duplicate");
        $this->service(AgentRestrictions::class)->save($plan->bot ?? self::fail('no shop'), ['server_ids' => [], 'plan_ids' => [$plan->id]]);
        self::assertSame($opened, $this->row('/plans', 'plans', $plan->id)['updated_at']);

        $entry = static fn(int $id): array => ['servers' => [['server_id' => $id, 'all_inbounds' => true]]];
        self::assertSame(200, $this->putJson("/api/admin/plans/{$plan->id}", ['updated_at' => $opened] + $entry($other->id) + $form)->getStatusCode());
        $saved = $this->row('/plans', 'plans', $plan->id)['updated_at'];
        $this->putJson("/api/admin/plans/{$plan->id}", $entry($server->id) + $form);
        $this->assertRefusedUnder('updated_at', OpenedRow::CHANGED_SINCE, $this->putJson("/api/admin/plans/{$plan->id}", ['updated_at' => $saved] + $entry($other->id) + $form));

        $saved = $this->row('/plans', 'plans', $plan->id)['updated_at'];
        $this->postJson('/api/admin/plans/prices', ['plan_ids' => [$plan->id], 'direction' => 'increase', 'mode' => 'percent', 'value' => 10, 'round_to' => 1000, 'prices' => ['price']]);
        $this->assertRefusedUnder('updated_at', OpenedRow::CHANGED_SINCE, $this->putJson("/api/admin/plans/{$plan->id}", ['updated_at' => $saved] + $entry($server->id) + $form));
        self::assertSame('132000.00', $plan->refresh()->price, 'the bulk change of prices stands');
    }

    /** An order made with a code is a use of it, no save: the admin's edit goes through. One taken back by a refund is switched off, a save. */
    public function testAUseOfACodeHoldsNoEditBack(): void
    {
        $form = ['code' => 'NOWRUZ', 'type' => 'percent', 'value' => 20, 'first_purchase_only' => false, 'enabled' => true];
        $code = $this->made('/discount-codes', 'codes', $form);
        $server = $this->sellingServer();
        $this->purchaseOrder($this->customer(), $this->plan([], $server), $server, ['discount_code_id' => $code['id']]);
        self::assertSame(1, $this->row('/discount-codes', 'codes', $code['id'])['uses']);

        $saved = $this->decode($this->putJson("/api/admin/discount-codes/{$code['id']}", ['updated_at' => $code['updated_at'], 'note' => 'نوروز'] + $form))['code'];
        self::assertSame('نوروز', $saved['note']);
        $this->service(DiscountCodes::class)->takeBack($code['id']);
        self::assertSame(422, $this->putJson("/api/admin/discount-codes/{$code['id']}", ['updated_at' => $saved['updated_at']] + $form)->getStatusCode());
        self::assertFalse($this->row('/discount-codes', 'codes', $code['id'])['enabled']);
    }

    /**
     * A server's form: a save of it refuses one opened before. What the shop learns of its panel — a contact failed, one
     * answered, a check, its balance, its inbounds — and its test accounts' own form are none, though all are on its row.
     */
    public function testAServersFormIsHeldBackByASaveOfItAlone(): void
    {
        $this->panelHttp()->healthyPanel();
        $server = $this->panelServer('DE-1', ['meta' => [PanelBalances::META => ['available' => '10', 'blocked' => false, 'read_at' => '2026-12-01T08:00:00+00:00']]]);
        $form = ['driver' => '3x-ui', 'name' => 'DE-1', 'base_url' => $server->base_url, 'auth_mode' => 'token', 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
        $read = fn(): array => $this->decode($this->get("/api/admin/servers/{$server->id}"))['server'];
        $opened = $read()['updated_at'];
        self::assertSame('2026-12-01T09:00:00+00:00', $opened);

        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->service(ServerHealth::class)->record($server, 'پنل جواب نداد.');
        $this->service(ServerHealth::class)->record($server, 'پنل باز هم جواب نداد.');
        $this->service(ServerHealth::class)->record($server, null);
        $this->service(ServerHealth::class)->record($server, null);
        $this->service(PanelBalances::class)->read($server);
        self::assertSame(200, $this->postJson("/api/admin/servers/{$server->id}/test")->getStatusCode());
        self::assertSame(200, $this->putJson("/api/admin/servers/{$server->id}/test-account", ['test_enabled' => true, 'test_traffic_mb' => 300, 'test_duration_hours' => 12, 'test_on_hold' => true])->getStatusCode());
        self::assertSame(['2026-12-01T10:00:00+00:00', null, $opened], [$read()['last_checked_at'], $read()['panel_balance'], $read()['updated_at']], 'all kept, none a save of the form');

        self::assertSame(200, $this->putJson("/api/admin/servers/{$server->id}", ['updated_at' => $opened, 'capacity' => 50] + $form)->getStatusCode());
        $late = $this->putJson("/api/admin/servers/{$server->id}", ['updated_at' => $opened, 'notes' => 'فرانکفورت'] + $form);
        $this->assertRefusedUnder('updated_at', OpenedRow::CHANGED_SINCE, $late);
        $now = $read();
        self::assertSame([50, null], [$now['capacity'], $now['notes']], 'the first save stands');
        self::assertTrue($server->refresh()->test_enabled, 'and the tests\' terms');

        self::assertSame(200, $this->putJson("/api/admin/servers/{$server->id}", ['updated_at' => $now['updated_at'], 'notes' => 'فرانکفورت', 'capacity' => 50] + $form)->getStatusCode());
    }

    /** A card method's cards are its form's: one of them changed alone, or its groups, is a save of the method; its lists of customers are not. */
    public function testACardAloneIsASaveOfItsMethod(): void
    {
        $method = $this->cardMethod();
        $card = $method->cards()->firstOrFail();
        $cards = static fn(array $changes = []): array => ['cards' => [$changes + ['id' => $card->id, 'number' => $card->number, 'holder' => $card->holder]]];
        $opened = $this->row('/payment-methods', 'methods', $method->id)['updated_at'];
        $this->postJson("/api/admin/payment-methods/{$method->id}/users", ['user_id' => $this->customer()->id, 'rule' => 'allow']);

        self::assertSame(200, $this->putJson("/api/admin/payment-methods/{$method->id}", ['updated_at' => $opened] + $cards(['enabled' => false]))->getStatusCode());
        $this->assertRefusedUnder('updated_at', OpenedRow::CHANGED_SINCE, $this->putJson("/api/admin/payment-methods/{$method->id}", ['updated_at' => $opened] + $cards(['enabled' => true])));
        self::assertFalse($card->refresh()->enabled);

        $saved = $this->row('/payment-methods', 'methods', $method->id)['updated_at'];
        $this->putJson("/api/admin/payment-methods/{$method->id}", $cards(['enabled' => false, 'group_ids' => [$this->customerGroup()->id]]));
        $this->assertRefusedUnder('updated_at', OpenedRow::CHANGED_SINCE, $this->putJson("/api/admin/payment-methods/{$method->id}", ['updated_at' => $saved] + $cards(['group_ids' => []])));
        self::assertSame(1, $card->groups()->count(), 'never shown to everyone unseen');
    }

    /**
     * An agent's terms are kept on the customer's row and their shop's: a save of them, a renewal and a new approval refuse
     * a form opened before; what the agent buys, a suspension and the hourly task change none of them, and hold no save back.
     */
    public function testAnAgentsTermsAreNeverSavedOverSomeoneElses(): void
    {
        $this->telegram();
        $silver = $this->agencyLevel(['name' => 'نقره‌ای']);
        $gold = $this->agencyLevel();
        $agent = $this->agent($silver);
        $bot = $this->agentBot($agent, traffic: 0);
        $url = "/api/admin/agency/agents/{$agent->id}";
        $read = fn(): array => $this->decode($this->get('/api/admin/agency/agents'))['agents'][0];
        $terms = static fn(int $level, string $credit): array => ['level_id' => $level, 'credit_limit' => $credit];
        self::assertNull($read()['updated_at'], 'an agent from before the column');

        self::assertSame(200, $this->putJson($url, ['updated_at' => null] + $terms($gold->id, '0'))->getStatusCode());
        $late = $this->putJson($url, ['updated_at' => null, 'monthly_minimum' => '900000'] + $terms($silver->id, '500000'));
        $this->assertRefusedUnder('updated_at', OpenedRow::CHANGED_SINCE, $late);
        self::assertSame(['updated_at'], array_keys($this->decode($late)['errors']));
        $now = $read();
        self::assertSame([$gold->id, '0.00', null], [$now['level']['id'], $now['credit_limit'], $now['standing']['monthly_minimum']], 'the first save stands, whole');

        // The wallet spent and filled, traffic bought, selling stopped by hand and let go, the hourly task; saved as it is.
        $this->wallet($agent, '-20000');
        $this->traffic($bot, 10);
        $this->postJson("{$url}/suspend", ['note' => '']);
        $this->postJson("{$url}/resume");
        $this->service(AgencyStandingTask::class)->run();
        $this->putJson($url, $terms($gold->id, '0'));
        self::assertSame($now['updated_at'], $read()['updated_at']);

        self::assertSame(200, $this->putJson($url, ['updated_at' => $now['updated_at'], 'expires_at' => '2027-01-01T00:00'] + $terms($gold->id, '300000'))->getStatusCode());
        $saved = $read()['updated_at'];
        self::assertNotSame($now['updated_at'], $saved, 'in the same second, told apart');

        $renewal = $this->service(AgencyActions::class)->requestRenewal($agent->refresh()) ?? self::fail('no request');
        self::assertSame(200, $this->postJson("/api/admin/agency/requests/{$renewal->id}/approve", ['expires_at' => '2027-06-01T00:00'])->getStatusCode());
        $this->assertRefusedUnder('updated_at', OpenedRow::CHANGED_SINCE, $this->putJson($url, ['updated_at' => $saved, 'expires_at' => '2027-02-01T00:00'] + $terms($gold->id, '300000')));
        self::assertSame('2027-05-31T20:30:00+00:00', $read()['standing']['expires_at'], 'the renewal stands');

        $saved = $read()['updated_at'];
        $this->postJson("{$url}/revoke", ['note' => '']);
        self::assertSame(200, $this->postJson("/api/admin/agency/requests/{$this->agencyRequest($agent->refresh())->id}/approve", $terms($silver->id, '0'))->getStatusCode());
        self::assertSame(422, $this->putJson($url, ['updated_at' => $saved] + $terms($gold->id, '300000'))->getStatusCode());
        self::assertSame($silver->id, $read()['level']['id'], 'the new agency stands');
        self::assertSame(200, $this->putJson($url, $terms($gold->id, '300000'))->getStatusCode(), 'a client that says nothing of it is not asked');
    }

    /** The servers and plans kept from an agent's shop, two whole lists: a save of them, and a kept plan the agent copies, refuse one opened before. */
    public function testWhatIsKeptFromAnAgentsShopIsNeverSavedOverSomeoneElses(): void
    {
        $server = $this->sellingServer();
        $bot = $this->agentBot(traffic: 0);
        $plan = CurrentBot::run($bot, fn(): Plan => $this->plan(['name' => 'یک'], $server));
        $url = "/api/admin/agency/agents/{$bot->user_id}/hidden";
        $kept = function () use ($url): array {
            $hidden = $this->decode($this->get($url))['hidden'];

            return [array_column($hidden['servers'], 'hidden'), array_column($hidden['plans'], 'hidden'), $hidden['updated_at']];
        };
        self::assertSame([[false], [false], null], $kept());

        $first = $this->putJson($url, ['updated_at' => null, 'server_ids' => [$server->id], 'plan_ids' => []]);
        self::assertSame(200, $first->getStatusCode(), (string) $first->getBody());
        $saved = $this->decode($first)['hidden']['updated_at'];
        self::assertSame('2026-12-01T09:00:00+00:00', $saved);
        $late = $this->putJson($url, ['updated_at' => null, 'server_ids' => [], 'plan_ids' => [$plan->id]]);
        $this->assertRefusedUnder('updated_at', OpenedRow::CHANGED_SINCE, $late);
        self::assertSame([[true], [false], $saved], $kept(), 'the first save stands, whole');

        $this->putJson($url, ['server_ids' => [$server->id], 'plan_ids' => []]);
        $bot->refresh()->update(['title' => 'نام تازه']);
        self::assertSame($saved, $kept()[2], 'saved as it is, or the bot renamed: nothing kept changed');

        self::assertSame(200, $this->putJson($url, ['updated_at' => $saved, 'server_ids' => [], 'plan_ids' => [$plan->id]])->getStatusCode());
        [, , $saved] = $kept();
        CurrentBot::run($bot, fn(): Plan => $this->service(PlanService::class)->duplicate($plan->refresh()));
        self::assertSame(422, $this->putJson($url, ['updated_at' => $saved, 'server_ids' => [], 'plan_ids' => [$plan->id]])->getStatusCode());
        self::assertSame([true, true], $kept()[1], 'the copy never shown unseen');
    }

    /** A place in the list, a customer put in a group and a media item added to a guide are no save of the row the form is on. */
    public function testWhatTheFormsDoNotHoldHoldsNoEditBack(): void
    {
        [$vip, $gold] = [$this->customerGroup(), $this->customerGroup('طلایی')];
        $guide = $this->made('/tutorials/guides', 'guides', $this->placed('/tutorials/guides', ['title' => 'AmoTun']));
        $opened = '2026-12-01T09:00:00+00:00';

        Carbon::setTestNow('2026-12-01 09:05:00');
        $this->postJson('/api/admin/customer-groups/reorder', ['ids' => [$gold->id, $vip->id]]);
        $this->putJson("/api/admin/users/{$this->customer()->id}/groups", ['group_ids' => [$vip->id]]);
        $this->postJson("/api/admin/tutorials/guides/{$guide['id']}/media", ['kind' => 'link', 'url' => 'https://www.aparat.com/v/abc12']);
        self::assertSame($opened, $this->row('/customer-groups', 'groups', $vip->id)['updated_at']);
        self::assertSame($opened, $this->row('/tutorials/guides', 'guides', $guide['id'])['updated_at']);
        self::assertSame(200, $this->putJson("/api/admin/customer-groups/{$vip->id}", ['updated_at' => $opened, 'name' => 'ویژه'])->getStatusCode());
    }

    /**
     * The form with what it is placed on: a server to sell on for a plan's, a device for a guide's.
     *
     * @param array<string, mixed> $form
     * @return array<string, mixed>
     */
    private function placed(string $path, array $form): array
    {
        return match ($path) {
            '/plans' => ['servers' => [['server_id' => $this->sellingServer()->id, 'all_inbounds' => true]]],
            '/tutorials/guides' => ['platform_id' => TutorialPlatform::query()->create(['name' => 'تلویزیون', 'kind' => PlatformKind::Other, 'is_active' => true, 'sort' => 1])->id],
            default => [],
        } + $form;
    }

    /**
     * A row made by its form, as the list has it.
     *
     * @param array<string, mixed> $form
     * @return array<string, mixed>
     */
    private function made(string $path, string $list, array $form): array
    {
        $made = match ($path) {
            '/payment-methods' => $this->postJson('/api/admin/payment-methods', ['driver' => 'manual'] + $form),
            '/tutorials/media' => $this->postJson('/api/admin/tutorials/guides/' . TutorialGuide::query()->value('id') . '/media', ['kind' => 'link'] + $form),
            default => $this->postJson("/api/admin{$path}", $form),
        };
        self::assertSame(201, $made->getStatusCode(), (string) $made->getBody());

        return $this->row($path, $list, array_values($this->decode($made))[0]['id']);
    }

    /** @return array<string, mixed> The row as its list has it: a guide's and a media item's, the tutorials' tree. */
    private function row(string $path, string $list, int $id): array
    {
        if (!str_starts_with($path, '/tutorials/')) {
            return array_column($this->decode($this->get("/api/admin{$path}"))[$list], null, 'id')[$id];
        }
        $platforms = $this->decode($this->get('/api/admin/tutorials'))['platforms'];
        $guides = array_merge(...array_column($platforms, 'guides'));
        $rows = ['platforms' => $platforms, 'guides' => $guides, 'media' => array_merge(...array_column($guides, 'media'))];

        return array_column($rows[$list], null, 'id')[$id];
    }
}
