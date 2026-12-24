<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Http\IdempotencyKey;
use App\Core\Http\Urls;
use App\Modules\Auth\StaffGrant;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Subscriptions\Models\TestAccount;
use App\Modules\Telegram\Broadcasts\Audience;
use App\Modules\Telegram\Broadcasts\BroadcastMode;
use App\Modules\Telegram\Broadcasts\BroadcastService;
use App\Modules\Telegram\Models\CustomEmoji;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Enums\PlatformKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use cebe\openapi\spec\Parameter;
use cebe\openapi\spec\Schema;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;
use Tests\Support\ApiDescription;
use Tests\Support\GiftRows;
use Tests\Support\NamedRows;
use Tests\Support\RowKinds;
use Tests\Support\WholeDatabase;

/**
 * A row named inside a request's body — a plan in a discount code's list, a customer put on a method's list, a gift's
 * plan — is looked for in the shop the request runs in alone, as the row its path names is: another shop's is answered
 * word for word as a number no row has, and nothing is written; a list that puts rows in order, or dismisses receipts,
 * passes another shop's over. A list narrowed by such a row, in its query, is the empty one a number no row has makes.
 * From an agent's panel, the owner's, and an agent's shop's website, by its admins. Every field and every query parameter
 * of the panels' API that names such a row is asked, held to the API description, so one added later is walked too.
 */
final class AnotherShopsRowsTest extends HttpTestCase
{
    use GiftRows;
    use NamedRows;
    use RowKinds;
    use WholeDatabase;

    /** A number no row of any kind has. */
    private const NOBODY = 987654;

    /** A list whose unknown ids are passed over, not refused. */
    private const PASSED_OVER = ['ids'];

    /** A new method and a new offer have no card or gift yet to name: even the shop's own is refused there. */
    private const NONE_YET = ['POST /payment-methods cards[].id', 'POST /purchase-gifts items[].id'];

    /** What is refused under another field's name than its own: a change of prices, under the plans it names. */
    private const REFUSED_UNDER = ['previewed[].id' => 'plan_ids'];

    /**
     * The query parameters in free words, or numbers called as no row is: words to look for, a page, a day, an amount, a
     * state; the installation's servers; the shop itself and a chat of its bot's — and the two asked by themselves, a tier
     * and a batch.
     */
    private const NAMES_NO_ROW = ['search', 'page', 'from', 'to', 'amount', 'status', 'server', 'server_id', 'shop', 'chat', 'loyalty', 'batch'];

    /** A table a refused request may move: the change feed's number, which only asks a panel to read again. */
    private const A_NUMBER_ONLY = ['change_versions'];

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->telegram();
        $this->withoutQr();
        $this->server = $this->sellingServer();
    }

    /** @return iterable<string, array{string, bool, bool}> Whose API is asked, whether in the agent's shop, and whether the rows named are another agent's */
    public static function seats(): iterable
    {
        yield "an admin of an agent's shop on its website, the main shop's rows" => ['website', true, false];
        yield "an admin of an agent's shop on its website, another agent's rows" => ['website', true, true];
        yield "an agent, the main shop's rows" => ['agent', true, false];
        yield "an agent, another agent's rows" => ['agent', true, true];
        yield "the owner in an agent's shop, the main shop's rows" => ['admin', true, false];
        yield "the owner in the main shop, an agent's rows" => ['admin', false, true];
    }

    #[DataProvider('seats')]
    public function testAnotherShopsRowInABodyIsAnsweredAsNoRowAndNothingIsWritten(string $api, bool $agents, bool $otherAgents): void
    {
        [$shop, $own, $theirs] = $this->twoShops($agents, $otherAgents);
        $base = $this->signedIn($api, $shop);

        $asked = 0;
        foreach ($this->asks($own) as $what => [$kind, $path, $body]) {
            [$method, $template, $field] = explode(' ', $what);
            if ($api === 'website' && !self::isTheAdmins($method, $template)) {
                continue;
            }
            $asked++;
            $ask = fn(int $id): ResponseInterface => $this->asked($method, $base . $path, $body($id));
            $before = $this->everyRow(...self::A_NUMBER_ONLY);
            $answer = $ask(self::named($theirs, $kind));

            if (in_array($field, self::PASSED_OVER, true)) {
                self::assertSame(200, $answer->getStatusCode(), "{$what}: {$answer->getBody()}");
                foreach ($theirs as $row) {
                    self::assertSame($row->getAttributes(), $row->refresh()->getAttributes(), "{$what}: theirs as it was");
                }
                self::assertSame($this->said($ask(self::NOBODY)), $this->said($answer), "{$what}: as a number no row has");
                continue;
            }
            self::assertSame(422, $answer->getStatusCode(), "{$what}: {$answer->getBody()}");
            self::assertSame([self::REFUSED_UNDER[$field] ?? strtok($field, '.[')], array_unique(array_map(static fn(string $refused): string => explode('.', $refused)[0], array_keys($this->decode($answer)['errors'] ?? []))), "{$what}: refused under its field");
            $this->assertNothingWritten($before, $what);
            self::assertSame($this->said($ask(self::NOBODY)), $this->said($answer), "{$what}: as a number no row has");
            // The same request with a row of their own is taken: what was refused is whose the row is.
            if (!in_array($what, self::NONE_YET, true)) {
                $taken = $ask(self::named($own, $kind));
                self::assertContains($taken->getStatusCode(), [200, 201], "{$what}, their own: {$taken->getBody()}");
            }
        }
        self::assertGreaterThan($api === 'website' ? 10 : 50, $asked);
    }

    /**
     * A list narrowed by another shop's row, or a look-up beside one's own that names it: answered as for a number no row
     * has — no name, no count, no row of the other shop's.
     */
    #[DataProvider('seats')]
    public function testAnotherShopsRowInAQueryFindsWhatANumberNoRowHasFinds(string $api, bool $agents, bool $otherAgents): void
    {
        [$shop, $own, $theirs] = $this->twoShops($agents, $otherAgents);
        $base = $this->signedIn($api, $shop);

        foreach ($this->queries($own) as $what => [$kind, $path]) {
            [$method, $template] = explode(' ', $what);
            if ($api === 'website' && !self::isTheAdmins($method, $template)) {
                continue;
            }
            $ask = fn(int $id): array => $this->answered($this->get($base . $path($id)));
            $nobody = $ask(self::NOBODY);

            self::assertSame($nobody, $ask(self::named($theirs, $kind)), "{$what}: as a number no row has");
            self::assertNotSame($nobody, $ask(self::named($own, $kind)), "{$what}: their own is found");
        }
    }

    /**
     * The row a path names, another agent's: a 404 from an agent's panel and from the owner in the main shop, whatever
     * the route would do; and so is another agent's row named second in it — a message, a gift, a method, a customer — after
     * the asking shop's own. (The main shop's rows from an agent's, and that each is found in its own shop: RouteGuardsTest.)
     */
    #[TestWith(['agent'])]
    #[TestWith(['admin'])]
    public function testAnAgentsRowInAPathIsNoRowOfAnotherShops(string $api): void
    {
        [$shop, $own, $theirs] = $this->twoShops($api === 'agent', true);
        $base = $this->signedIn($api, $shop);
        $before = $this->everyRow(...self::A_NUMBER_ONLY);

        $asked = ['first' => 0, 'second' => 0];
        foreach ($this->app()->http()->getRouteCollector()->getRoutes() as $route) {
            // The owner's routes that are the shop's screens are the agents' panel's: the rest are the installation's.
            $template = (string) preg_replace(Urls::PLACEHOLDER, '{$1}', (string) preg_replace('~^/api/agent~', '', $route->getPattern(), count: $agents));
            if ($agents === 0 || !str_contains($template, '{id}') || in_array($template, self::NOT_A_ROW, true)) {
                continue;
            }
            $kind = self::ROW_KINDS[strstr($template, '/{id}', true)] ?? self::fail("{$template} names a row of a kind the walks do not make: add it to RowKinds::ROW_KINDS, and a row of it to rowsOf()");
            $id = static fn(Model $row): string => (string) ($row instanceof CustomEmoji ? $row->emoji_id : $row->getKey());
            $second = array_map($id, ['{message}' => $theirs['message'], '{gift}' => $theirs['order_gift'], '{method}' => $theirs['method'], '{user}' => $theirs['customer']]);
            $paths = ['first' => strtr($template, ['{id}' => $id($theirs[$kind])] + $second)];
            self::assertStringNotContainsString('{', $paths['first'], "{$template} names a second row of a kind the walk does not make: add it to \$second");
            if (substr_count($template, '{') > 1) {
                $paths['second'] = strtr($template, ['{id}' => $id($own[$kind])] + $second);
            }
            foreach ($route->getMethods() as $method) {
                foreach ($paths as $place => $path) {
                    // A field no operation takes, and a switch some read before they look for the row (RouteGuardsTest).
                    $response = $this->unchecked()->json($method, $base . $path, ['stray' => true, 'is_active' => true, 'rule' => 'allow']);
                    self::assertSame(404, $response->getStatusCode(), "{$method} {$path}: {$response->getBody()}");
                    $asked[$place]++;
                }
            }
        }

        self::assertGreaterThan(60, $asked['first']);
        self::assertGreaterThan(3, $asked['second']);
        $this->assertNothingWritten($before, 'one of the routes');
    }

    public function testEveryFieldAndQueryOfThePanelsApiThatNamesAShopsRowIsAsked(): void
    {
        ['fields' => $fields, 'queries' => $queries] = self::namedRows(ApiDescription::PANELS);
        $own = $this->rowsOf(CurrentBot::main(), 2000);

        self::assertEqualsCanonicalizing($fields, array_keys($this->asks($own)), 'a field that names a row: ask it in asks(), or say in NamedRows::NO_SHOPS_ROW why it names none of a shop');
        self::assertEqualsCanonicalizing($queries, array_keys($this->queries($own)), 'a query parameter that names a row: ask it in queries(), or say in NamedRows::NO_SHOPS_ROW why it names none of a shop');

        // A filter in free words may name a row too, which no type tells.
        $free = [];
        foreach (self::apiDescription()->paths as $path => $item) {
            foreach (str_starts_with((string) $path, ApiDescription::PANELS . '/') ? $item->getOperations() : [] as $method => $operation) {
                foreach ($operation->parameters ?? [] as $parameter) {
                    self::assertInstanceOf(Parameter::class, $parameter);
                    self::assertInstanceOf(Schema::class, $parameter->schema);
                    if ($parameter->in === 'query' && $parameter->schema->enum === null && !in_array(strtoupper((string) $method) . ' ' . substr((string) $path, strlen(ApiDescription::PANELS)) . " {$parameter->name}", $queries, true)) {
                        $free[$parameter->name] = true;
                    }
                }
            }
        }
        self::assertSame([], array_values(array_diff(array_keys($free), self::NAMES_NO_ROW)), 'a query parameter in free words: ask it below if it names a row, then list it in NAMES_NO_ROW');
    }

    /** The two filters that name a row in words: a loyalty tier, by its id written as text beside «none», and a batch of gift codes, by its label. */
    #[TestWith(['agent'])]
    #[TestWith(['admin'])]
    public function testAnotherShopsTierOrBatchInAFilterFindsWhatOneNobodyHasFinds(string $api): void
    {
        $agent = $this->agentBot();
        [$shop, $other] = $api === 'agent' ? [$agent, CurrentBot::main()] : [CurrentBot::main(), $agent];
        $made = fn(Bot $in, int $telegramId, string $batch): int => CurrentBot::run($in, function () use ($telegramId, $batch): int {
            $this->customer(['telegram_id' => $telegramId]);
            $this->giftCode(overrides: ['batch' => $batch]);

            return $this->loyaltyTier(minSpent: '0')->id;
        });
        $own = $made($shop, 2000, 'نوروز');
        $theirs = $made($other, 3000, 'یلدا');
        $base = $this->signedIn($api, $shop);

        foreach (['/users?loyalty=' => [$own, $theirs, self::NOBODY], '/gift-codes?batch=' => ['نوروز', 'یلدا', 'هیچ'], '/gift-codes/unused?batch=' => ['نوروز', 'یلدا', 'هیچ']] as $filter => [$mine, $others, $nobodys]) {
            $ask = fn(int|string $value): array => $this->answered($this->get($base . $filter . rawurlencode((string) $value)));
            $nobody = $ask($nobodys);

            self::assertSame($nobody, $ask($others), "{$filter}: as one nobody has");
            self::assertNotSame($nobody, $ask($mine), "{$filter}: their own is found");
        }
    }

    /** What the walk above takes for a row's name, whatever shape its field has: none of them would be missed. */
    public function testAFieldThatNamesARowIsSeenInEveryShape(): void
    {
        $number = ['type' => 'integer'];
        $schema = new Schema(['type' => 'object', 'properties' => [
            'id' => $number,
            'plan_id' => $number,
            'group_ids' => ['type' => 'array', 'items' => $number],
            'user' => $number,
            'referrer' => ['type' => ['integer', 'null']],
            'offer' => ['oneOf' => [$number, ['type' => 'string']]],
            'picked' => ['type' => 'array', 'items' => $number],
            'rows' => ['type' => 'array', 'items' => ['oneOf' => [['type' => 'object', 'properties' => ['card' => $number]], ['type' => 'object', 'properties' => ['media_id' => $number]]]]],
            'by_name' => ['type' => 'object', 'additionalProperties' => ['type' => 'object', 'properties' => ['offer_id' => $number]]],
            // None of a shop's: an amount, a switch, a server, a word.
            'days' => $number,
            'plans' => ['type' => 'boolean'],
            'server_id' => $number,
            'method' => ['type' => 'string'],
        ]]);

        self::assertSame(['id', 'plan_id', 'group_ids', 'user', 'referrer', 'offer', 'picked', 'rows[].card', 'rows[].media_id', 'by_name{}.offer_id'], self::namesIn($schema));
    }

    /**
     * Every request of the panels' API that names a shop's row in its body: «method path field» as the API description
     * has it, then the row's kind (rowsOf()), the path with the asking shop's own rows in it, and the body that names a
     * row by its number — the rest of it as the shop would send it.
     *
     * @param array<string, Model> $own
     * @return array<string, array{string, string, \Closure(int): array<string, mixed>}>
     */
    private function asks(array $own): array
    {
        $id = array_map(static fn(Model $row): int => (int) $row->getKey(), $own);
        $sent = 0;
        $fresh = static function (string $name) use (&$sent): string {
            return $name . ++$sent;
        };
        $plan = fn(): array => ['name' => $fresh('پلن '), 'price' => '120000', 'duration_hours' => 720, 'traffic_gb' => 30, 'ip_limit' => 1, 'is_active' => true, 'servers' => [['server_id' => $this->server->id, 'all_inbounds' => true]]];
        $prices = ['direction' => 'increase', 'mode' => 'percent', 'value' => '10', 'round_to' => 1000, 'prices' => ['price']];
        $order = ['server_id' => $this->server->id, 'plan_id' => $id['plan']];
        $code = static fn(): array => ['code' => $fresh('CODE'), 'type' => 'percent', 'value' => 10, 'first_purchase_only' => false, 'enabled' => true];
        $sale = ['name' => 'حراج', 'percent' => 10, 'enabled' => true];
        $offer = ['name' => 'هدیه', 'mode' => 'all', 'on_purchase' => true, 'on_renewal' => false, 'first_purchase_only' => false, 'enabled' => true];
        $days = ['items' => [['kind' => 'days', 'amount' => 5]]];
        $prize = ['label' => 'سرویس', 'kind' => 'plan', 'weight' => 1];
        $rule = ['percent' => 5, 'order_types' => ['purchase']];
        $card = ['id' => $id['card'], 'number' => $own['card']->getAttribute('number'), 'holder' => 'AmoBot'];
        $guide = static fn(): array => ['title' => $fresh('راهنما '), 'body' => null, 'links' => [], 'is_active' => true];
        $lottery = ['lottery_enabled' => true, 'lottery_time' => '21:30', 'lottery_winners' => 1, 'lottery_prize' => 'plan', 'lottery_entries' => 'buyer', 'lottery_exclude_agents' => false];
        $referral = ['referral_enabled' => true, 'referral_rate' => 10, 'referral_renewal_rate' => 0, 'referral_first_only' => false, 'referral_start_referrer' => 0, 'referral_start_invitee' => 0, 'referral_start_when' => 'join', 'referral_reward_every' => 5, 'referral_alert_burst' => 0, 'referral_alert_minutes' => 30, 'referral_alert_idle' => 40];
        $list = static fn(string $kind): \Closure => static fn(int $row): array => ['ids' => [$row, $id[$kind]]];

        return [
            'POST /plans category_id' => ['category', '/plans', static fn(int $row): array => ['category_id' => $row] + $plan()],
            'PUT /plans/{id} category_id' => ['category', "/plans/{$id['plan']}", static fn(int $row): array => ['category_id' => $row] + $plan()],
            'POST /plans/reorder ids' => ['plan', '/plans/reorder', $list('plan')],
            'POST /plans/prices/preview plan_ids' => ['plan', '/plans/prices/preview', static fn(int $row): array => ['plan_ids' => [$row]] + $prices],
            // A preview sent back: a plan's prices as it showed them, the plan named beside one's own.
            'POST /plans/prices previewed[].id' => ['plan', '/plans/prices', static fn(int $row): array => ['plan_ids' => [$id['plan']], 'previewed' => [['id' => $row, 'before' => $own['plan']->refresh()->only(['price', 'first_purchase_price', 'agent_price', 'gb_price'])]]] + $prices],
            'POST /plans/prices plan_ids' => ['plan', '/plans/prices', static fn(int $row): array => ['plan_ids' => [$row]] + $prices],
            'POST /plans/categories/reorder ids' => ['category', '/plans/categories/reorder', $list('category')],
            'POST /users/{id}/orders plan_id' => ['plan', "/users/{$id['customer']}/orders", static fn(int $row): array => ['plan_id' => $row, 'payment' => 'free'] + $order],
            'POST /users/{id}/orders gift_picks' => ['gift', "/users/{$id['customer']}/orders", static fn(int $row): array => ['payment' => 'outside', 'amount' => '120000', 'gift_picks' => [$row]] + $order],
            'PUT /users/{id}/groups group_ids' => ['group', "/users/{$id['customer']}/groups", static fn(int $row): array => ['group_ids' => [$row]]],
            'POST /customer-groups/reorder ids' => ['group', '/customer-groups/reorder', $list('group')],
            'POST /payments/dismiss ids' => ['payment', '/payments/dismiss', static fn(int $row): array => ['ids' => [$row]]],
            'POST /subscriptions/{id}/transfer telegram_id' => ['recipient', "/subscriptions/{$id['subscription']}/transfer", static fn(int $row): array => ['telegram_id' => (string) $row]],
            'POST /payment-methods cards[].id' => ['card', '/payment-methods', static fn(int $row): array => ['driver' => 'manual', 'label' => $fresh('کارت '), 'cards' => [['id' => $row] + $card]]],
            'POST /payment-methods cards[].group_ids' => ['group', '/payment-methods', static fn(int $row): array => ['driver' => 'manual', 'label' => $fresh('کارت '), 'cards' => [['group_ids' => [$row]] + array_diff_key($card, ['id' => 0])]]],
            'PUT /payment-methods/{id} cards[].id' => ['card', "/payment-methods/{$id['method']}", static fn(int $row): array => ['cards' => [['id' => $row] + $card]]],
            'PUT /payment-methods/{id} cards[].group_ids' => ['group', "/payment-methods/{$id['method']}", static fn(int $row): array => ['cards' => [['group_ids' => [$row]] + $card]]],
            'POST /payment-methods/reorder ids' => ['method', '/payment-methods/reorder', $list('method')],
            'POST /payment-methods/{id}/users user_id' => ['customer', "/payment-methods/{$id['method']}/users", static fn(int $row): array => ['user_id' => $row, 'rule' => 'block']],
            'PUT /bot/settings/{group} referral_reward_plan_id' => ['plan', '/bot/settings/referral', static fn(int $row): array => ['referral_reward_plan_id' => $row] + $referral],
            'PUT /bot/settings/{group} lottery_plan_id' => ['plan', '/bot/settings/lottery', static fn(int $row): array => ['lottery_plan_id' => $row] + $lottery],
            'POST /bot/channels/reorder ids' => ['channel', '/bot/channels/reorder', $list('channel')],
            'POST /tutorials/platforms/reorder ids' => ['tutorial_platform', '/tutorials/platforms/reorder', $list('tutorial_platform')],
            'POST /tutorials/platforms/{id}/guides/reorder ids' => ['tutorial_guide', "/tutorials/platforms/{$id['tutorial_platform']}/guides/reorder", $list('tutorial_guide')],
            'POST /tutorials/guides platform_id' => ['tutorial_platform', '/tutorials/guides', static fn(int $row): array => ['platform_id' => $row] + $guide()],
            'PUT /tutorials/guides/{id} platform_id' => ['tutorial_platform', "/tutorials/guides/{$id['tutorial_guide']}", static fn(int $row): array => ['platform_id' => $row] + $guide()],
            'POST /tutorials/guides/{id}/copy platform_id' => ['tutorial_platform', "/tutorials/guides/{$id['tutorial_guide']}/copy", static fn(int $row): array => ['platform_id' => $row]],
            'POST /tutorials/guides/{id}/media/reorder ids' => ['tutorial_media', "/tutorials/guides/{$id['tutorial_guide']}/media/reorder", $list('tutorial_media')],
            'POST /mini-app/preview user_id' => ['customer', '/mini-app/preview', static fn(int $row): array => ['user_id' => $row]],
            'POST /discount-codes plan_ids' => ['plan', '/discount-codes', static fn(int $row): array => ['plan_ids' => [$row]] + $code()],
            'POST /discount-codes category_ids' => ['category', '/discount-codes', static fn(int $row): array => ['category_ids' => [$row]] + $code()],
            'PUT /discount-codes/{id} plan_ids' => ['plan', "/discount-codes/{$id['discount_code']}", static fn(int $row): array => ['plan_ids' => [$row]] + $code()],
            'PUT /discount-codes/{id} category_ids' => ['category', "/discount-codes/{$id['discount_code']}", static fn(int $row): array => ['category_ids' => [$row]] + $code()],
            'POST /sales plan_ids' => ['plan', '/sales', static fn(int $row): array => ['plan_ids' => [$row]] + $sale],
            'POST /sales category_ids' => ['category', '/sales', static fn(int $row): array => ['category_ids' => [$row]] + $sale],
            'PUT /sales/{id} plan_ids' => ['plan', "/sales/{$id['sale']}", static fn(int $row): array => ['plan_ids' => [$row]] + $sale],
            'PUT /sales/{id} category_ids' => ['category', "/sales/{$id['sale']}", static fn(int $row): array => ['category_ids' => [$row]] + $sale],
            'POST /purchase-gifts plan_ids' => ['plan', '/purchase-gifts', static fn(int $row): array => ['plan_ids' => [$row]] + $days + $offer],
            'POST /purchase-gifts category_ids' => ['category', '/purchase-gifts', static fn(int $row): array => ['category_ids' => [$row]] + $days + $offer],
            'POST /purchase-gifts items[].id' => ['gift', '/purchase-gifts', static fn(int $row): array => ['items' => [['id' => $row, 'kind' => 'days', 'amount' => 5]]] + $offer],
            'POST /purchase-gifts items[].plan_id' => ['plan', '/purchase-gifts', static fn(int $row): array => ['items' => [['kind' => 'service', 'plan_id' => $row]]] + $offer],
            'PUT /purchase-gifts/{id} items[].id' => ['gift', "/purchase-gifts/{$id['gift_offer']}", static fn(int $row): array => ['items' => [['id' => $row, 'kind' => 'days', 'amount' => 5]]] + $offer],
            'PUT /purchase-gifts/{id} plan_ids' => ['plan', "/purchase-gifts/{$id['gift_offer']}", static fn(int $row): array => ['plan_ids' => [$row]] + $days + $offer],
            'PUT /purchase-gifts/{id} category_ids' => ['category', "/purchase-gifts/{$id['gift_offer']}", static fn(int $row): array => ['category_ids' => [$row]] + $days + $offer],
            'PUT /purchase-gifts/{id} items[].plan_id' => ['plan', "/purchase-gifts/{$id['gift_offer']}", static fn(int $row): array => ['items' => [['kind' => 'service', 'plan_id' => $row]]] + $offer],
            'POST /gift-codes plan_id' => ['plan', '/gift-codes', static fn(int $row): array => ['count' => 1, 'kind' => 'plan', 'plan_id' => $row, 'batch' => 'نوروز']],
            'POST /wheel/prizes plan_id' => ['plan', '/wheel/prizes', static fn(int $row): array => ['plan_id' => $row] + $prize],
            'PUT /wheel/prizes/{id} plan_id' => ['plan', "/wheel/prizes/{$id['wheel_prize']}", static fn(int $row): array => ['plan_id' => $row] + $prize],
            'POST /wheel/prizes/reorder ids' => ['wheel_prize', '/wheel/prizes/reorder', $list('wheel_prize')],
            'POST /cashback/rules customer_group_id' => ['group', '/cashback/rules', static fn(int $row): array => ['customer_group_id' => $row] + $rule],
            'POST /cashback/rules payment_method_id' => ['method', '/cashback/rules', static fn(int $row): array => ['payment_method_id' => $row] + $rule],
            'PUT /cashback/rules/{id} customer_group_id' => ['group', "/cashback/rules/{$id['cashback_rule']}", static fn(int $row): array => ['customer_group_id' => $row] + $rule],
            'PUT /cashback/rules/{id} payment_method_id' => ['method', "/cashback/rules/{$id['cashback_rule']}", static fn(int $row): array => ['payment_method_id' => $row] + $rule],
        ];
    }

    /**
     * Every read of the panels' API that names a shop's row in its query: «method path parameter» as the API description
     * has it, then the row's kind (rowsOf()) and the address that names one by its number, the asking shop's own rows in
     * the rest of it.
     *
     * @param array<string, Model> $own
     * @return array<string, array{string, \Closure(int): string}>
     */
    private function queries(array $own): array
    {
        $id = array_map(static fn(Model $row): int => (int) $row->getKey(), $own);
        $gifts = "/users/{$id['customer']}/orders/gifts?server_id={$this->server->id}";

        return [
            'GET /users group' => ['group', static fn(int $row): string => "/users?group={$row}"],
            'GET /orders user' => ['customer', static fn(int $row): string => "/orders?user={$row}"],
            'GET /payments user' => ['customer', static fn(int $row): string => "/payments?user={$row}"],
            'GET /subscriptions user' => ['customer', static fn(int $row): string => "/subscriptions?user={$row}"],
            'GET /tickets user' => ['customer', static fn(int $row): string => "/tickets?user={$row}"],
            'GET /users/{id}/orders/gifts plan_id' => ['plan', static fn(int $row): string => "{$gifts}&plan_id={$row}"],
            // The first is the one promised while none is picked.
            'GET /users/{id}/orders/gifts gift_picks' => ['second_gift',static fn(int $row): string => "{$gifts}&plan_id={$id['plan']}&gift_picks={$row}"],
            'GET /subscriptions/{id}/transfer telegram_id' => ['recipient', static fn(int $row): string => "/subscriptions/{$id['subscription']}/transfer?telegram_id={$row}"],
            'GET /purchase-gifts/given offer' => ['gift_offer', static fn(int $row): string => "/purchase-gifts/given?offer={$row}"],
            'GET /purchase-gifts/given user' => ['customer', static fn(int $row): string => "/purchase-gifts/given?user={$row}"],
            'GET /tests user' => ['customer', static fn(int $row): string => "/tests?user={$row}"],
            'GET /wheel/spins user' => ['customer', static fn(int $row): string => "/wheel/spins?user={$row}"],
            'GET /referrals/invitees referrer' => ['referrer', static fn(int $row): string => "/referrals/invitees?referrer={$row}"],
        ];
    }

    private function secondAgentsBot(): Bot
    {
        return $this->agentBot($this->agent(overrides: ['telegram_id' => 601]), 0, ['token' => '601000:AAsecond-agent-bot-token-0123456789', 'telegram_id' => 601000, 'username' => 'sara_shop_bot']);
    }

    /**
     * A row of every kind in the shop, its customers' Telegram ids from `$telegramId` on. Those kept in an order stand
     * last in it, so a list that put one first would show. Their kinds are called as RouteGuardsTest calls them.
     *
     * @return array<string, Model>
     */
    private function rowsOf(Bot $shop, int $telegramId): array
    {
        return CurrentBot::run($shop, function () use ($telegramId): array {
            $this->miniApp();
            $plan = $this->plan(['sort' => 7], $this->server);
            $referrer = $this->customer(['telegram_id' => $telegramId + 3, 'first_name' => 'Reza']);
            $group = $this->customerGroup('VIP', overrides: ['sort' => 7]);
            $customer = $this->customer(['telegram_id' => $telegramId, 'referred_by' => $referrer->id]);
            $customer->groups()->attach($group->id);
            $method = $this->cardMethod('کارت فروشگاه', overrides: ['sort' => 7]);
            $platform = TutorialPlatform::query()->create(['name' => 'تلویزیون', 'kind' => PlatformKind::Other, 'is_active' => true, 'sort' => 7]);
            $guide = TutorialGuide::query()->create(['platform_id' => $platform->id, 'title' => 'AmoTun', 'is_active' => true, 'sort' => 7]);
            $offer = $this->giftOfferRow(items: [['kind' => GiftKind::Days, 'amount' => '5'], ['kind' => GiftKind::Wallet, 'amount' => '5000']], overrides: ['mode' => GiftMode::Choice]);
            $order = $this->purchaseOrder($customer, $plan, $this->server);
            $ticket = $this->ticket($customer);
            $service = $this->mirrored($this->subscription($customer, $plan, $this->server, "service_{$telegramId}"));
            // What the lists a query narrows hold of the customer's, and of the offer's.
            $this->orderGiftRow($order, $offer->items->firstOrFail());
            $this->wheelSpin($customer);
            TestAccount::query()->create(['user_id' => $customer->id, 'server_id' => $this->server->id, 'subscription_id' => $service->id, 'traffic_bytes' => 1024 ** 3, 'duration_hours' => 24, 'on_hold' => true, 'issued_at' => now()]);

            return array_map(static fn(Model $row): Model => $row->refresh(), [
                'plan' => $plan,
                'category' => $this->category(['sort' => 7]),
                'customer' => $customer,
                'recipient' => $this->customer(['telegram_id' => $telegramId + 1, 'first_name' => 'Sara']),
                'referrer' => $referrer,
                'group' => $group,
                'method' => $method,
                'card' => $method->cards()->firstOrFail(),
                'payment' => $this->receipt($this->cardPayment($this->topUpOrder($customer, '50000.00'), $method)),
                'subscription' => $service,
                'channel' => $this->channel(-$telegramId, 'کانال', ['sort' => 7]),
                'tutorial_platform' => $platform,
                'tutorial_guide' => $guide,
                'tutorial_media' => TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Link, 'url' => 'https://example.com/video', 'label' => 'ویدیو', 'sort' => 7]),
                'discount_code' => $this->discountCode(),
                'sale' => $this->sale(),
                'gift_offer' => $offer,
                'gift' => $offer->items->firstOrFail(),
                'second_gift' => $offer->items->last() ?? self::fail('no gift'),
                'wheel_prize' => $this->wheelPrize(overrides: ['sort' => 7]),
                'cashback_rule' => $this->cashbackRule(),
                'broadcast' => $this->service(BroadcastService::class)->start($this->admin(['telegram_id' => $telegramId + 2]), ['message_id' => 5, 'mode' => BroadcastMode::Copy, 'audience' => Audience::ALL, 'pin' => false], 77),
                'order' => $order,
                'order_gift' => $this->orderGiftRow($order, $offer->items->firstOrFail(), OrderGiftStatus::Promised),
                'ticket' => $ticket,
                'message' => $ticket->messages()->firstOrFail(),
                'review' => $this->review($customer),
                'emoji' => CustomEmoji::query()->create(['emoji_id' => (string) $telegramId, 'emoji' => '🔥']),
                'gift_code' => $this->giftCode(),
                'referral_alert' => $this->referralAlert($customer),
                'loyalty_tier' => $this->loyaltyTier(),
            ]);
        });
    }

    /**
     * The number a body names the shop's row of that kind by: its id; the customer a service is handed to, their
     * Telegram id.
     *
     * @param array<string, Model> $rows
     */
    private static function named(array $rows, string $kind): int
    {
        return (int) ($kind === 'recipient' ? $rows[$kind]->getAttribute('telegram_id') : $rows[$kind]->getKey());
    }

    /** @param array<string, mixed> $body */
    private function asked(string $method, string $path, array $body): ResponseInterface
    {
        static $keys = 0;

        // An order made by hand asks a key: one of its own each time, so none is answered by another.
        return $this->send($method, $path, $body, ['X-Requested-With' => 'XMLHttpRequest'] + (str_ends_with($path, '/orders') ? [IdempotencyKey::HEADER => 'body-' . ++$keys] : []));
    }

    /** @return array{int, mixed, mixed} The answer's status, message and errors: what tells one refusal from another. */
    private function said(ResponseInterface $response): array
    {
        $answer = $this->decode($response);

        return [$response->getStatusCode(), $answer['message'] ?? null, $answer['errors'] ?? null];
    }

    /** @return array{int, array<string, mixed>} The answer whole, but for the request's own number */
    private function answered(ResponseInterface $response): array
    {
        return [$response->getStatusCode(), array_diff_key($this->decode($response), ['request_id' => 0])];
    }

    /**
     * The shop that asks — an agent's, or the main one — and a row of each kind of it and of the other: another agent's, or
     * the main shop's.
     *
     * @return array{Bot, array<string, Model>, array<string, Model>}
     */
    private function twoShops(bool $agents, bool $otherAgents): array
    {
        $shop = $agents ? $this->agentBot() : CurrentBot::main();

        return [$shop, $this->rowsOf($shop, 2000), $this->rowsOf($otherAgents ? $this->secondAgentsBot() : CurrentBot::main(), 3000)];
    }

    /** Signs whoever asks in: the agent, the owner with `$shop` open, or an admin of the shop's on its website, granted everything. Their API's address. */
    private function signedIn(string $api, Bot $shop): string
    {
        if ($api === 'agent') {
            $this->loginAsAgent($shop);
        } elseif ($api === 'admin') {
            $this->loginAsAdmin();
            $this->openShop($shop);
        } else {
            [$website, $admin] = CurrentBot::run($shop, fn(): array => [$this->website(['staff_grants' => array_column(StaffGrant::cases(), 'value')]), $this->customer(['telegram_id' => 4000])]);
            $this->loginAsStaff($website, $admin);
            // Their first request says when they were last seen.
            self::assertSame(200, $this->get($this->storeApi($website, '/admin/orders'))->getStatusCode());

            return $this->storeApi($website, '/admin');
        }

        return "/api/{$api}";
    }

    /** Whether a shop's admins have the operation on its website too. */
    private static function isTheAdmins(string $method, string $template): bool
    {
        return isset(self::apiDescription()->paths->getPath(ApiDescription::STAFF . $template)?->getOperations()[strtolower($method)]);
    }
}
