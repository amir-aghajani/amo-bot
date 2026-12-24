<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Custom\Detect;

use App\Modules\Providers\Drivers\Custom\Detect\ApiDescription;
use App\Modules\Providers\Drivers\Custom\Detect\Body;
use App\Modules\Providers\Drivers\Custom\Detect\Draft;
use App\Modules\Providers\Drivers\Custom\Detect\Field;
use App\Modules\Providers\Drivers\Custom\Detect\Finding;
use App\Modules\Providers\Drivers\Custom\Detect\Lexicon;
use App\Modules\Providers\Drivers\Custom\Detect\LiveChecks;
use App\Modules\Providers\Drivers\Custom\Detect\Operation;
use App\Modules\Providers\Drivers\Custom\Detect\Parameter;
use App\Modules\Providers\Drivers\Custom\Detect\RecipeBuilder;
use App\Modules\Providers\Drivers\Custom\Detect\Reply;
use App\Modules\Providers\Drivers\Custom\Detect\Roles;
use App\Modules\Providers\Drivers\Custom\Detect\SchemaFields;
use App\Modules\Providers\Drivers\Custom\Recipe\Problems;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Drivers\Custom\Recipe\RecipeRefused;
use App\Modules\Providers\Drivers\Custom\Recipe\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * RecipeBuilder's rules one by one, on descriptions written here in the model's own shape — a panel of "members" and
 * "bundles", named as no real panel is: the user resource and each request found by words, method and shape behind
 * gates (one user named, nothing else named beside it); the sign-in from the security schemes; bodies of each kind,
 * nothing invented for a required field; units and "no limit" stated or left for the owner to confirm; the answers,
 * paging, a package panel's catalogue and credit, the errors and names; and a recipe refused still given, each problem a
 * `missing` finding.
 */
final class RecipeBuilderTest extends TestCase
{
    public function testAPlainRestPanelGivesAWholeRecipeEachRequestFound(): void
    {
        $draft = self::build(self::members());
        $recipe = self::recipe($draft);

        self::assertArrayNotHasKey('packages', $recipe);
        self::assertSame(['create', 'get', 'update', 'delete', 'list'], array_keys($recipe['requests']));
        self::assertSame(['POST', '/members'], [$recipe['requests']['create']['method'], $recipe['requests']['create']['path']]);
        self::assertSame('/members/{{username}}', $recipe['requests']['get']['path']);
        self::assertSame(['PUT', '/members/{{username}}'], [$recipe['requests']['update']['method'], $recipe['requests']['update']['path']]);
        self::assertSame(['username' => '{{username}}', 'quota_bytes' => '{{traffic_bytes}}', 'ends_at' => '{{expire_iso}}', 'state' => '{{status}}', 'memo' => '{{comment}}', 'max_devices' => '{{ip_limit}}'], self::json($recipe['requests']['create']));
        self::assertSame(['on' => 'enabled', 'off' => 'disabled'], array_slice($recipe['values'], 2), 'the switch words of the status enum');
        self::assertSame(Finding::FOUND, self::finding($draft, 'requests.create')?->state);
        self::assertSame([], self::parts($draft, Finding::MISSING));
        Recipe::parse($recipe);
    }

    public function testTheSignInFollowsTheSchemesTheUsersOperationsRequire(): void
    {
        $bearer = ['bearer' => ['type' => 'http', 'scheme' => 'bearer'], 'cookie' => ['type' => 'apiKey', 'in' => 'cookie', 'name' => 'sid']];
        self::assertSame(['mode' => 'token', 'token' => ['in' => 'header', 'name' => 'Authorization', 'value' => 'Bearer {{token}}']], self::recipe(self::build(self::members(), $bearer, [['cookie' => []], ['bearer' => []]]))['auth'], 'of alternatives, the one a recipe says best');
        self::assertSame(['mode' => 'token', 'token' => ['in' => 'header', 'name' => 'X-Panel-Key', 'value' => '{{token}}']], self::recipe(self::build(self::members(), ['key' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Panel-Key']], [['key' => []]]))['auth']);
        self::assertSame(['mode' => 'token', 'token' => ['in' => 'query', 'name' => 'api_key', 'value' => '{{token}}']], self::recipe(self::build(self::members(), ['key' => ['type' => 'apiKey', 'in' => 'query', 'name' => 'api_key']], [['key' => []]]))['auth']);
        self::assertSame(['mode' => 'basic'], self::recipe(self::build(self::members(), ['b' => ['type' => 'http', 'scheme' => 'basic']], [['b' => []]]))['auth']);
        self::assertSame(['mode' => 'none'], self::recipe(self::build(self::members()))['auth']);

        // Several: the one most of the user's operations require.
        $operations = self::members();
        $operations[0] = self::with($operations[0], ['security' => [['key' => []]]]);
        $schemes = ['key' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Key'], 'b' => ['type' => 'http', 'scheme' => 'basic']];
        self::assertSame('basic', self::recipe(self::build($operations, $schemes, [['b' => []]]))['auth']['mode']);

        // OAuth2's password flow: the sign-in its token URL names, as that operation takes it, under the server's path.
        $signIn = self::op('POST', '/auth/token', ['body' => new Body('application/json', self::object(['login' => ['type' => 'string'], 'passphrase' => ['type' => 'string', 'format' => 'password']], ['login', 'passphrase']), true), 'responses' => ['200' => self::reply(self::object(['jwt' => ['type' => 'string']]))]]);
        $schemes = ['oauth' => ['type' => 'oauth2', 'flows' => ['password' => ['tokenUrl' => 'https://panel.example/v2/auth/token', 'scopes' => []]]]];
        $draft = self::build([...self::members(), $signIn], $schemes, [['oauth' => []]], ['https://panel.example/v2']);
        $auth = self::recipe($draft)['auth'];
        self::assertSame('login', $auth['mode']);
        self::assertSame('/auth/token', $auth['login']['request']['path']);
        self::assertSame(['grant_type' => 'password', 'login' => '{{username}}', 'passphrase' => '{{password}}'], json_decode($auth['login']['request']['body']['json'], true), 'the password grant says itself');
        self::assertSame('jwt', $auth['login']['token_path']);
        self::assertSame(['in' => 'header', 'name' => 'Authorization', 'value' => 'Bearer {{token}}'], $auth['login']['send']);
    }

    public function testTheUserResourceIsTheNounWithMostOfAUsersLife(): void
    {
        $tickets = [
            self::op('POST', '/tickets', ['body' => self::body(['title' => ['type' => 'string']]), 'responses' => ['201' => self::reply(self::object(['id' => ['type' => 'integer']]))]]),
            self::op('GET', '/tickets', ['responses' => ['200' => self::reply(['type' => 'array', 'items' => self::object(['id' => ['type' => 'integer'], 'title' => ['type' => 'string']])])]]),
        ];

        $recipe = self::recipe(self::build([...$tickets, ...self::members()]));

        self::assertSame('/members', $recipe['requests']['create']['path']);
        self::assertNull(self::build($tickets)->recipe, 'no user resource: no recipe');
        $findings = self::build($tickets)->findings;
        self::assertSame([['part' => 'requests', 'label' => 'درخواست‌ها', 'state' => Finding::MISSING]], array_map(static fn(Finding $finding): array => array_slice($finding->toArray(), 0, 3), $findings));
    }

    public function testOperationsAboutManyUsersOrSomethingElseAreNeverAUsersOwnRequest(): void
    {
        $id = ['type' => 'string'];
        $traps = [
            self::op('POST', '/members/reset', ['summary' => 'Reset every member']),
            self::op('DELETE', '/members/expired', ['summary' => 'Delete ended members']),
            self::op('GET', '/members/expired', ['responses' => ['200' => self::reply(['type' => 'array', 'items' => self::member()])]]),
            self::op('GET', '/members/{username}/usage', ['parameters' => [self::param('username', 'path', true)], 'responses' => ['200' => self::reply(self::member())]]),
            self::op('POST', '/members/buy-package', ['body' => self::body(['username' => $id, 'bundle' => $id], ['username', 'bundle'])]),
            self::op('PUT', '/members', ['summary' => 'Change members in bulk', 'body' => self::body(['usernames' => ['type' => 'array', 'items' => $id], 'memo' => $id], ['usernames'])]),
            self::op('POST', '/members/{username}/set-owner', ['parameters' => [self::param('username', 'path', true)], 'body' => self::body(['owner' => $id], ['owner'])]),
        ];
        $members = self::members();
        unset($members[2], $members[3]);

        $draft = self::build([...$traps, ...array_values($members)]);
        $recipe = self::recipe($draft);

        self::assertSame(['create', 'get', 'list'], array_keys($recipe['requests']), 'no reset, delete or update of one user among them');
        self::assertSame('/members', $recipe['requests']['create']['path']);
        self::assertSame('/members/{{username}}', $recipe['requests']['get']['path']);
        self::assertSame('/members', $recipe['requests']['list']['path']);
        self::assertSame(Finding::MISSING, self::finding($draft, 'requests.update')?->state);
        self::assertSame(Finding::MISSING, self::finding($draft, 'requests.delete')?->state);
    }

    public function testASwitchByItsBodyIsTheEnableAndDisableNeverTheUpdateAndWordsMatchWhole(): void
    {
        $switch = self::op('POST', '/members/set-is-enabled', ['body' => self::body([
            'id' => ['type' => 'integer'],
            'is_activated' => ['type' => 'boolean'],
            'is_trial_enabled' => ['type' => 'boolean'],
            'is_enabled' => ['type' => 'boolean'],
        ], ['id', 'is_enabled'])]);
        $operations = [...self::members(), $switch];
        $operations[1] = self::with($operations[1], ['responses' => ['200' => self::reply(self::member(['id' => ['type' => 'integer']]))]]);

        $recipe = self::recipe(self::build($operations));

        self::assertSame(['id' => '{{id}}', 'is_enabled' => true], self::json($recipe['requests']['enable']));
        self::assertSame(['id' => '{{id}}', 'is_enabled' => false], self::json($recipe['requests']['disable']));
        self::assertSame('/members/{{username}}', $recipe['requests']['update']['path'], 'the switch is no update');
        self::assertSame('id', $recipe['user']['id'], 'the id the switch sends, read by get');
    }

    public function testAReadByIdAloneMakesGetTheListSearchedByNameTheCountBesideIt(): void
    {
        $operations = self::members();
        $operations[1] = self::op('GET', '/members/{member_id}', ['parameters' => [self::param('member_id', 'path', true, ['type' => 'integer'])], 'responses' => ['200' => self::reply(self::member()), '404' => self::reply(self::object(['message' => ['type' => 'string']]), 'No such member')]]);
        $operations[2] = self::with($operations[2], ['path' => '/members/{member_id}', 'parameters' => [self::param('member_id', 'path', true, ['type' => 'integer'])]]);
        $operations[3] = self::with($operations[3], ['path' => '/members/{member_id}', 'parameters' => [self::param('member_id', 'path', true, ['type' => 'integer'])]]);
        $operations[4] = self::list([self::param('page', 'query'), self::param('itemsPerPage', 'query', false, ['type' => 'integer', 'maximum' => 50]), self::param('username', 'query')]);

        $draft = self::build($operations);
        $recipe = self::recipe($draft);

        self::assertSame(['/members', [['itemsPerPage', '50'], ['username', '{{username}}']]], [$recipe['requests']['get']['path'], $recipe['requests']['get']['query']]);
        self::assertSame(['root' => 'page.items', 'many' => true, 'total' => 'page.total'], array_slice($recipe['user'], 0, 3), 'the count beside the items, never one counting more');
        self::assertSame('/members/{{id}}', $recipe['requests']['update']['path']);
        self::assertSame('id', $recipe['user']['id']);
        self::assertSame([['page', '{{page}}'], ['itemsPerPage', '{{page_size}}']], $recipe['requests']['list']['query'], 'itemsPerPage a size, never the page');
        self::assertSame(['items' => 'page.items', 'total' => 'page.total', 'page_size' => 50], $recipe['list']);
        self::assertSame(['status' => [404]], $recipe['errors']['not_found'], 'a read by id says no such user');
        self::assertSame(Finding::GUESSED, self::finding($draft, 'requests.get')?->state);
        Recipe::parse($recipe);

        // A list it cannot search by name reads no user: get is the owner's to write.
        $operations[4] = self::list([self::param('page', 'query'), self::param('itemsPerPage', 'query')]);
        $draft = self::build($operations);
        self::assertArrayNotHasKey('get', self::recipe($draft)['requests']);
        self::assertSame(Finding::MISSING, self::finding($draft, 'requests.get')?->state);
    }

    public function testAPanelThatMakesItsOwnUsernameTakesTheShopsNameAsItsLabelAndGivesTheCredentials(): void
    {
        $operations = self::members();
        $operations[0] = self::with($operations[0], ['body' => self::body(['remark' => ['type' => 'string'], 'quota_bytes' => ['type' => 'integer'], 'ends_at' => ['type' => 'string', 'format' => 'date-time']])]);
        $made = self::member(['username' => ['type' => 'string'], 'remark' => ['type' => 'string'], 'password' => ['type' => 'string']]);
        foreach ([1, 4] as $index) {
            $operations[$index] = self::with($operations[$index], ['responses' => ['200' => self::reply($index === 1 ? $made : self::object(['items' => ['type' => 'array', 'items' => $made]]))]]);
        }

        $draft = self::build($operations);
        $recipe = self::recipe($draft);

        self::assertSame('{{username}}', self::json($recipe['requests']['create'])['remark']);
        self::assertSame('remark', $recipe['user']['name']);
        self::assertSame(['username' => 'username', 'password' => 'password'], $recipe['user']['credentials']);
        self::assertSame(Finding::GUESSED, self::finding($draft, 'user.name')?->state);
    }

    public function testRequestsThatNameTheUserByIdSendItsIdAndThePlanInUseItsSecondId(): void
    {
        $draft = self::build(self::bundles());
        $recipe = self::recipe($draft);

        self::assertArrayHasKey('packages', $recipe);
        self::assertSame(['id' => '{{id}}'], self::json($recipe['requests']['delete']));
        self::assertSame(['id' => '{{id}}', 'member_bundle_id' => '{{second_id}}', 'days' => '{{add_days}}'], self::json($recipe['requests']['add_days']));
        self::assertSame(['id' => '{{id}}', 'bundle_id' => '{{package}}'], self::json($recipe['requests']['renew']));
        self::assertSame(['id', 'current_bundle.id'], [$recipe['user']['id'], $recipe['user']['second_id']]);
    }

    public function testBodiesOfEachKindAndNothingInventedForARequiredField(): void
    {
        $operations = self::members();
        $operations[0] = self::with($operations[0], ['body' => new Body('multipart/form-data', self::object([
            'username' => ['type' => 'string'],
            'quota_bytes' => ['type' => 'integer'],
            'ends_at' => ['type' => 'string', 'format' => 'date-time'],
            'region' => ['type' => 'string'],
            'routing' => ['type' => 'object', 'properties' => ['mode' => ['type' => 'string']], 'default' => []],
            'tier' => ['type' => 'string', 'enum' => ['basic']],
            'protocol' => ['type' => 'string', 'default' => 'vless'],
        ], ['username', 'region', 'routing', 'tier', 'protocol']), true)]);
        $operations[2] = self::with($operations[2], ['body' => new Body('application/x-www-form-urlencoded', self::object(['quota_bytes' => ['type' => 'integer'], 'ends_at' => ['type' => 'string', 'format' => 'date-time'], 'state' => ['type' => 'string', 'enum' => ['enabled', 'disabled']]]), true)]);

        $draft = self::build($operations);
        $recipe = self::recipe($draft);

        self::assertSame('multipart', $recipe['requests']['create']['body']['type']);
        self::assertSame([['username', '{{username}}'], ['quota_bytes', '{{traffic_bytes}}'], ['ends_at', '{{expire_iso}}'], ['region', '{{fill_in}}'], ['routing', '{}'], ['tier', 'basic'], ['protocol', 'vless']], $recipe['requests']['create']['body']['form'], 'a value to fill, never a blank one');
        self::assertSame(['form', [['quota_bytes', '{{traffic_bytes}}'], ['ends_at', '{{expire_iso}}'], ['state', '{{status}}']]], [$recipe['requests']['update']['body']['type'], $recipe['requests']['update']['body']['form']]);
        $missing = self::finding($draft, 'requests.create.body');
        self::assertSame(Finding::MISSING, $missing?->state);
        self::assertSame('ساخت کاربر › بدنه درخواست', $missing->label, 'the editor\'s words');
        self::assertStringContainsString('region', $missing->note);

        // A JSON body keeps an object's default an object.
        $operations[0] = self::with($operations[0], ['body' => self::body(['username' => ['type' => 'string'], 'quota_bytes' => ['type' => 'integer'], 'ends_at' => ['type' => 'string', 'format' => 'date-time'], 'routing' => ['type' => 'object', 'properties' => ['mode' => ['type' => 'string']], 'default' => []]], ['username', 'routing'])]);
        self::assertStringContainsString('"routing":{}', self::recipe(self::build($operations))['requests']['create']['body']['json']);
    }

    public function testARequiredValueTheBuilderCannotFillIsARefusalUntilTheOwnerFillsIt(): void
    {
        $operations = self::members();
        $operations[0] = self::with($operations[0], ['path' => '/inbounds/{inboundId}/members', 'parameters' => [self::param('inboundId', 'path', true, ['type' => 'integer'])]]);

        $draft = self::build($operations);
        $recipe = self::recipe($draft);

        self::assertSame('/inbounds/{{fill_in}}/members', $recipe['requests']['create']['path'], 'never the panel\'s own braces');
        self::assertSame(Finding::MISSING, self::finding($draft, 'requests.create.path')?->state);
        $this->expectException(RecipeRefused::class);
        Recipe::parse($recipe);
    }

    public function testATermsPanelsCreateAndUpdateMustSendTrafficAndEndAndAnUpdateTheSwitch(): void
    {
        $operations = self::members();
        $operations[0] = self::with($operations[0], ['body' => self::body(['username' => ['type' => 'string'], 'memo' => ['type' => 'string']], ['username'])]);
        $operations[2] = self::with($operations[2], ['body' => self::body(['quota_bytes' => ['type' => 'integer'], 'ends_at' => ['type' => 'string', 'format' => 'date-time']])]);

        $draft = self::build($operations);

        $terms = self::finding($draft, 'requests.create.terms');
        self::assertSame(Finding::MISSING, $terms?->state);
        self::assertStringContainsString('حجم و تاریخ پایان', (string) $terms->note);
        self::assertNull(self::finding($draft, 'requests.update.terms'));
        self::assertSame(Finding::MISSING, self::finding($draft, 'requests.update.switch')?->state, 'no switch request and an update without the switch');
    }

    public function testAnUpdateWhoseSwitchTheRecipeCannotFillIsSaidNotToSwitch(): void
    {
        // The create's status takes words, the update's switch 1 and 0: `{{status}}` is the words, so the update sends none.
        $operations = self::members();
        $operations[2] = self::with($operations[2], ['body' => self::body(['quota_bytes' => ['type' => 'integer'], 'ends_at' => ['type' => 'string', 'format' => 'date-time'], 'active' => ['type' => 'integer', 'enum' => [0, 1]]])]);

        $draft = self::build($operations);

        self::assertArrayNotHasKey('active', self::json(self::recipe($draft)['requests']['update']));
        self::assertSame(Finding::MISSING, self::finding($draft, 'requests.update.switch')?->state, 'a service would never be switched off');
        self::assertNull(self::finding(self::build(self::members()), 'requests.update.switch'), 'one that sends its status is said nothing of');
    }

    public function testAnEnumKeepsEachValueOfItsOwnType(): void
    {
        self::assertSame([true, 'active', 1, '1', null], SchemaFields::enum(['enum' => [true, 'active', 1, '1', null, 'active'], 'anyOf' => [['enum' => [1, true]]]]), 'true is not the word "active"');
    }

    public function testAUnitOrTimeFormatIsFoundWhereStatedAndElseConfirmedNeverTakenSilently(): void
    {
        $member = self::member([
            'spent' => ['type' => 'integer', 'description' => 'Traffic used so far, in megabytes'],
            'quota' => ['type' => 'integer'],
            'ends' => ['type' => 'integer'],
            'seen_at' => ['type' => 'integer', 'description' => 'Last connection, unix timestamp in milliseconds'],
        ], ['quota_bytes', 'spent_bytes', 'ends_at', 'seen_at']);
        $operations = self::members($member);
        $operations[0] = self::with($operations[0], ['body' => self::body(['username' => ['type' => 'string'], 'quota' => ['type' => 'integer'], 'ends' => ['type' => 'integer']], ['username'])]);
        $operations[2] = self::with($operations[2], ['body' => self::body(['quota' => ['type' => 'integer'], 'ends' => ['type' => 'integer'], 'state' => ['type' => 'string', 'enum' => ['enabled', 'disabled']]])]);

        $draft = self::build($operations);
        $user = self::recipe($draft)['user'];

        self::assertSame(['mb', Finding::FOUND], [$user['used']['unit'], self::finding($draft, 'user.used.unit')?->state], 'stated in words');
        self::assertSame(['mb', Finding::CONFIRM], [$user['limit']['unit'], self::finding($draft, 'user.limit.unit')?->state], 'guessed as the panel\'s other traffic, for the owner to confirm');
        self::assertSame(['unix', Finding::CONFIRM], [$user['expire']['unit'], self::finding($draft, 'user.expire.unit')?->state]);
        self::assertSame(['unix_ms', Finding::FOUND], [$user['online']['unit'], self::finding($draft, 'user.online.unit')?->state]);
        self::assertSame(['quota' => '{{traffic_mb}}', 'ends' => '{{expire_unix}}'], array_slice(self::json(self::recipe($draft)['requests']['create']), 1), 'a request sends the unit the answer is read in');

        // A name's ending and a format state theirs.
        $draft = self::build(self::members());
        self::assertSame([Finding::FOUND, Finding::FOUND, 'iso'], [self::finding($draft, 'user.limit.unit')?->state, self::finding($draft, 'user.expire.unit')?->state, self::recipe($draft)['user']['expire']['unit']]);
    }

    public function testNoLimitIsAsTheDescriptionSaysItElseGuessedForTheOwner(): void
    {
        $quota = static fn(array $schema): Operation => self::with(self::members()[0], ['body' => self::body(['username' => ['type' => 'string'], 'quota_bytes' => $schema, 'ends_at' => ['type' => 'string', 'format' => 'date-time', 'nullable' => true, 'description' => 'null means it never ends']], ['username'])]);

        $draft = self::build([$quota(['type' => 'integer', 'description' => '0 means unlimited']), ...array_slice(self::members(), 1)]);
        self::assertSame(['zero', 'null'], [self::recipe($draft)['values']['unlimited_traffic'], self::recipe($draft)['values']['never_expires']]);
        self::assertSame([Finding::FOUND, Finding::FOUND], [self::finding($draft, 'values.unlimited_traffic')?->state, self::finding($draft, 'values.never_expires')?->state]);

        $draft = self::build([$quota(['type' => 'integer', 'minimum' => 1, 'nullable' => true]), ...array_slice(self::members(), 1)]);
        self::assertSame(['null', Finding::CONFIRM], [self::recipe($draft)['values']['unlimited_traffic'], self::finding($draft, 'values.unlimited_traffic')?->state], 'no 0 allowed: null guessed');

        $draft = self::build([$quota(['type' => 'integer']), ...array_slice(self::members(), 1)]);
        self::assertSame(['zero', Finding::CONFIRM], [self::recipe($draft)['values']['unlimited_traffic'], self::finding($draft, 'values.unlimited_traffic')?->state]);
    }

    public function testAPackagePanelsCatalogueIsTheOneItsCreateNamesWithItsUnitsWordsAndCredit(): void
    {
        $draft = self::build(self::bundles());
        $recipe = self::recipe($draft);

        self::assertSame('/members/sellable-bundles', $recipe['requests']['packages']['path'], 'named by the create\'s bundle field, never the bundles\' own resource');
        self::assertSame(Finding::FOUND, self::finding($draft, 'requests.packages')?->state);
        self::assertSame(['items' => 'bundles', 'key' => 'id', 'title' => 'title', 'traffic' => ['path' => 'traffic_gb', 'unit' => 'gb'], 'unlimited' => ['Boundless'], 'days' => 'days', 'devices' => 'max_devices', 'price' => 'price'], $recipe['packages']);
        self::assertSame(['available' => 'available_credit', 'blocked' => ['path' => 'is_frozen', 'values' => [true]]], $recipe['balance']);
        self::assertSame(['status' => [402]], $recipe['errors']['no_credit'], 'a purchase refused for credit, as its words say');
        self::assertArrayNotHasKey('reset', $recipe['requests'], 'a package panel resets no traffic');
        self::assertSame(['zero', 'zero'], [$recipe['values']['unlimited_traffic'], $recipe['values']['never_expires']]);
        self::assertNull(self::finding($draft, 'values.unlimited_traffic'), 'no terms sent: nothing to confirm');
        Recipe::parse($recipe);
    }

    public function testErrorsByStatusAndTheWordsAnExampleGivesElseA404ToConfirm(): void
    {
        $draft = self::build(self::members());
        $errors = self::recipe($draft)['errors'];

        self::assertSame(['status' => [404], 'path' => 'message', 'contains' => 'member missing'], $errors['not_found']);
        self::assertSame(['status' => [409]], $errors['taken']);
        self::assertSame('message', $errors['message']);

        $operations = self::members();
        $operations[1] = self::with($operations[1], ['responses' => ['200' => self::reply(self::member())]]);
        $draft = self::build($operations);
        self::assertSame(['status' => [404]], self::recipe($draft)['errors']['not_found']);
        self::assertSame(Finding::CONFIRM, self::finding($draft, 'errors.not_found')?->state);
    }

    public function testNoSuchUserIsReadByItsWordsOnlyWhereTheyAreAboutTheUser(): void
    {
        $text = static function (mixed $example, array $detail = ['type' => 'string']): array {
            $operations = self::members();
            $operations[1] = self::with($operations[1], ['responses' => ['200' => self::reply(self::member()), '404' => self::reply(self::object(['detail' => $detail]) + ($example === null ? [] : ['example' => $example]), 'Not found')]]);
            $draft = self::build($operations);

            return [self::recipe($draft)['errors']['not_found'], self::finding($draft, 'errors.not_found')?->state];
        };

        self::assertSame([['status' => [404], 'path' => 'detail', 'contains' => 'user not found'], Finding::FOUND], $text(['detail' => 'User not found']), 'lowercase, as a match is any case');
        self::assertSame([['status' => [404], 'path' => 'detail', 'contains' => 'member does not exist'], Finding::FOUND], $text(null, ['type' => 'string', 'example' => 'Member does not exist']), 'the error field\'s own example');
        self::assertSame([['status' => [404]], Finding::CONFIRM], $text(['detail' => 'Not Found']), 'a route\'s own words: any path the panel does not have says them');
        self::assertSame([['status' => [404]], Finding::CONFIRM], $text(['detail' => 'User "ali" not found']), 'one user\'s words');
        self::assertSame([['status' => [404]], Finding::CONFIRM], $text(null), 'no words shown');

        // The terms panel the tests keep: FastAPI's 404 example says it.
        $draft = RecipeBuilder::build(ApiDescription::read((string) file_get_contents(dirname(__DIR__, 4) . '/Fixtures/custom-detect/terms-panel.json')));
        self::assertSame(['status' => [404], 'path' => 'detail', 'contains' => 'user not found'], self::recipe($draft)['errors']['not_found']);
        self::assertSame(Finding::FOUND, self::finding($draft, 'errors.not_found')?->state);
    }

    public function testNamesFollowTheNameFieldElseTheSafeRuleToConfirm(): void
    {
        $draft = self::build(self::members());
        self::assertSame(['min' => 4, 'max' => 20, 'chars' => 'a-zA-Z0-9_-', 'lowercase' => true], self::recipe($draft)['names']);
        self::assertSame(Finding::FOUND, self::finding($draft, 'names')?->state);

        $operations = self::members();
        $operations[0] = self::with($operations[0], ['body' => self::body(['username' => ['type' => 'string'], 'quota_bytes' => ['type' => 'integer'], 'ends_at' => ['type' => 'string', 'format' => 'date-time']], ['username'])]);
        $draft = self::build($operations);
        self::assertSame(['min' => 3, 'max' => 32, 'chars' => 'a-z0-9_', 'lowercase' => true], self::recipe($draft)['names']);
        self::assertSame(Finding::CONFIRM, self::finding($draft, 'names')?->state);
    }

    public function testARefusedRecipeIsGivenAllTheSameEachProblemAMissingFinding(): void
    {
        $operations = self::members();
        unset($operations[2]);
        $operations[1] = self::with($operations[1], ['responses' => ['200' => self::reply(self::object(['username' => ['type' => 'string'], 'state' => ['type' => 'string', 'enum' => ['enabled', 'disabled']]])), '404' => self::reply(null, 'Not found')]]);

        $draft = self::build(array_values($operations));

        self::assertNotNull($draft->recipe);
        self::assertArrayNotHasKey('update', $draft->recipe['requests']);
        $missing = self::parts($draft, Finding::MISSING);
        self::assertContains('requests.update', $missing);
        self::assertContains('user.limit', $missing);
        self::assertContains('user.used', $missing);
        $refused = array_values(array_filter($draft->findings, static fn(Finding $finding): bool => $finding->part === 'user.limit' && str_starts_with($finding->label, 'خواندن جواب')));
        self::assertNotSame([], $refused, 'labelled as the editor names the place');
    }

    public function testAUnitARequestSendsUnderAnotherNameThanTheAnswersIsConfirmedToo(): void
    {
        $operations = self::members();
        $operations[0] = self::with($operations[0], ['body' => self::body(['username' => ['type' => 'string'], 'data_cap' => ['type' => 'number'], 'ends_at' => ['type' => 'string', 'format' => 'date-time']], ['username'])]);

        $draft = self::build($operations);

        self::assertSame('{{traffic_bytes}}', self::json(self::recipe($draft)['requests']['create'])['data_cap'], 'guessed as the unit the panel states for its other traffic');
        self::assertSame(Finding::CONFIRM, self::finding($draft, 'requests.create.data_cap.unit')?->state);
        self::assertNull(self::finding($draft, 'requests.create.quota_bytes.unit'), 'the answer\'s own finding says it');
    }

    public function testAWaitingTermIsTheCreateAndUpdateWithTheWaitingWordAndItsLengthNoEnd(): void
    {
        $hold = ['on_hold_term_days' => ['type' => 'integer']];
        $state = ['state' => ['type' => 'string', 'enum' => ['enabled', 'disabled', 'waiting_hold']]];
        $operations = self::members(self::member($hold));
        $operations[0] = self::with($operations[0], ['body' => self::body(['username' => ['type' => 'string'], 'quota_bytes' => ['type' => 'integer'], 'ends_at' => ['type' => 'string', 'format' => 'date-time'], ...$state, ...$hold], ['username'])]);
        $operations[2] = self::with($operations[2], ['body' => self::body(['quota_bytes' => ['type' => 'integer'], 'ends_at' => ['type' => 'string', 'format' => 'date-time'], ...$state, ...$hold])]);

        $draft = self::build($operations);
        $recipe = self::recipe($draft);

        self::assertSame(['username' => '{{username}}', 'quota_bytes' => '{{traffic_bytes}}', 'state' => 'waiting_hold', 'on_hold_term_days' => '{{on_hold_days}}'], self::json($recipe['requests']['create_on_hold']));
        self::assertSame(['quota_bytes' => '{{traffic_bytes}}', 'state' => 'waiting_hold', 'on_hold_term_days' => '{{on_hold_days}}'], self::json($recipe['requests']['update_on_hold']));
        self::assertSame(['path' => 'on_hold_term_days', 'unit' => 'days'], $recipe['user']['on_hold']);
        self::assertSame(Finding::FOUND, self::finding($draft, 'user.on_hold.unit')?->state, 'its name says days');
        self::assertSame(Finding::GUESSED, self::finding($draft, 'requests.create_on_hold')?->state);
        Recipe::parse($recipe);
    }

    public function testAPasswordIsTheUsersOwnAloneAndAFormSendsNoBlankContact(): void
    {
        $operations = self::members(self::member(['protocol_password' => ['type' => 'string']]));
        $operations[0] = self::with($operations[0], ['body' => new Body('application/x-www-form-urlencoded', self::object(['username' => ['type' => 'string'], 'quota_bytes' => ['type' => 'integer'], 'ends_at' => ['type' => 'string', 'format' => 'date-time'], 'telegram_id' => ['type' => 'string']], ['username']), true)]);

        $recipe = self::recipe(self::build($operations));

        self::assertArrayNotHasKey('credentials', $recipe['user'], 'a protocol\'s password is no customer\'s');
        self::assertArrayNotHasKey('telegram_id', self::json($recipe['requests']['create']), 'a form would send it blank');
        $operations[0] = self::with($operations[0], ['body' => self::body(['username' => ['type' => 'string'], 'quota_bytes' => ['type' => 'integer'], 'ends_at' => ['type' => 'string', 'format' => 'date-time'], 'telegram_id' => ['type' => 'string']], ['username'])]);
        self::assertSame('{{telegram_id}}', self::json(self::recipe(self::build($operations))['requests']['create'])['telegram_id'], 'a JSON body sends null for none');
    }

    public function testACreatesStatusWithoutAnOffWordIsItsOnWordGuessed(): void
    {
        $operations = self::members();
        $operations[0] = self::with($operations[0], ['body' => self::body(['username' => ['type' => 'string'], 'quota_bytes' => ['type' => 'integer'], 'ends_at' => ['type' => 'string', 'format' => 'date-time'], 'state' => ['type' => 'string', 'enum' => ['enabled', 'waiting_hold']]], ['username'])]);

        $draft = self::build($operations);

        self::assertSame('enabled', self::json(self::recipe($draft)['requests']['create'])['state']);
        self::assertSame(Finding::GUESSED, self::finding($draft, 'requests.create.status')?->state);
    }

    public function testATieOfNounsGoesToTheOneCarryingAUsersTerms(): void
    {
        $admins = array_map(static fn(Operation $operation): Operation => self::with($operation, [
            'path' => str_replace('/members', '/users', $operation->path),
            'body' => $operation->body === null ? null : self::body(['username' => ['type' => 'string'], 'role' => ['type' => 'string']], $operation->method === 'POST' ? ['username'] : []),
            'responses' => ['200' => self::reply(self::object(['username' => ['type' => 'string'], 'role' => ['type' => 'string'], 'items' => ['type' => 'array', 'items' => self::object(['username' => ['type' => 'string']])]]))],
        ]), self::members());

        self::assertSame('/members', self::recipe(self::build([...$admins, ...self::members()]))['requests']['create']['path'], 'never the admins, though "user" comes first');
    }

    public function testAGetNamedAWriteIsNeverARead(): void
    {
        $member = self::reply(self::member());
        $username = [self::param('username', 'path', true)];
        $operations = self::members();
        // A GET that deletes, one that switches off, one that empties: the write keeps each, never a read.
        $operations[1] = self::op('GET', '/members/{username}', ['id' => 'suspend_member', 'parameters' => $username, 'responses' => ['200' => $member]]);
        $operations[4] = self::op('GET', '/members', ['summary' => 'Delete all members', 'responses' => ['200' => self::reply(self::object(['items' => ['type' => 'array', 'items' => self::member()]]))]]);
        $operations[] = self::op('GET', '/members/{username}/info', ['parameters' => $username, 'responses' => ['200' => $member]]);
        $operations[] = self::op('GET', '/wallet/topup', ['summary' => 'Top up the wallet', 'responses' => ['200' => self::reply(self::object(['balance' => ['type' => 'number']]))]]);
        $operations[] = self::op('GET', '/bundles/apply-discount', ['responses' => ['200' => self::reply(self::object(['bundles' => ['type' => 'array', 'items' => self::object(['id' => ['type' => 'string'], 'title' => ['type' => 'string']])]]))]]);

        $draft = self::build($operations);
        $recipe = self::recipe($draft);

        self::assertSame('/members/{{username}}/info', $recipe['requests']['get']['path'], 'a read named so, its address then read words alone');
        self::assertSame(['GET', '/members/{{username}}'], [$recipe['requests']['disable']['method'], $recipe['requests']['disable']['path']], 'the write keeps it');
        self::assertArrayNotHasKey('list', $recipe['requests']);
        self::assertArrayNotHasKey('balance', $recipe['requests']);
        self::assertNull(Roles::of($operations)->best('catalogue'), 'a GET applying a discount lists no packages');
    }

    public function testASignInIsOnlyOneThatSaysSoOnThePanelsOwnAddress(): void
    {
        $oauth = static fn(string $url): array => ['oauth' => ['type' => 'oauth2', 'flows' => ['password' => ['tokenUrl' => $url, 'scopes' => []]]]];
        $order = self::op('POST', '/orders', ['summary' => 'Places an order and charges the card', 'body' => new Body('application/x-www-form-urlencoded', self::object(['username' => ['type' => 'string'], 'password' => ['type' => 'string']]), true), 'responses' => ['200' => self::reply(self::object(['id' => ['type' => 'string']]))]]);

        $draft = self::build([...self::members(), $order], $oauth('/orders'), [['oauth' => []]]);
        self::assertSame(Finding::MISSING, self::finding($draft, 'auth')?->state, 'an order placed is never the sign-in');

        $plain = self::op('POST', '/v2/session', ['body' => new Body('application/x-www-form-urlencoded', self::object(['username' => ['type' => 'string'], 'password' => ['type' => 'string'], 'tenant' => ['type' => 'string']], ['username', 'password', 'tenant']), true), 'responses' => ['200' => self::reply(self::object(['token' => ['type' => 'string']]))]]);
        $draft = self::build([...self::members(), $plain], $oauth('/v2/session'), [['oauth' => []]]);
        $auth = self::finding($draft, 'auth');
        self::assertSame(Finding::MISSING, $auth?->state, 'a required field of no value given');
        self::assertStringContainsString('tenant', (string) $auth->note);

        $draft = self::build(self::members(), $oauth('https://login.elsewhere.example/token'), [['oauth' => []]], ['https://panel.example/api']);
        self::assertSame(Finding::MISSING, self::finding($draft, 'auth')?->state, 'another host');

        $draft = self::build(self::members());
        self::assertSame([Finding::GUESSED, 'none'], [self::finding($draft, 'auth')?->state, self::recipe($draft)['auth']['mode']], 'no security described is no proof of none');

        // A scheme named by digits is a name all the same (read, its key a number); one of a shape not read is passed over.
        $draft = RecipeBuilder::build(ApiDescription::read((string) json_encode([
            'openapi' => '3.0.3',
            'info' => ['title' => 'Digits', 'version' => '1'],
            'security' => [['7' => []]],
            'components' => ['securitySchemes' => ['7' => ['type' => 'openIdConnect', 'openIdConnectUrl' => ['x']], 'k' => ['type' => ['apiKey'], 'in' => 'header']]],
            'paths' => ['/members' => ['post' => [
                'requestBody' => ['content' => ['application/json' => ['schema' => self::object(['username' => ['type' => 'string']], ['username'])]]],
                'responses' => ['200' => ['description' => 'OK', 'content' => ['application/json' => ['schema' => self::member()]]]],
            ]]],
        ])));
        self::assertSame(Finding::MISSING, self::finding($draft, 'auth')?->state);
    }

    public function testOfRivalFieldsTheOneMappingPicksStandsAndTheOtherIsNamed(): void
    {
        $terms = [
            'username' => ['type' => 'string'],
            'bandwidth' => ['type' => 'integer'],
            'quota_bytes' => ['type' => 'integer'],
            'speed_limit' => ['type' => 'integer', 'description' => 'Speed cap in Mbps'],
            'price_amount' => ['type' => 'number'],
            'valid_from' => ['type' => 'string', 'format' => 'date-time'],
            'valid_until' => ['type' => 'string', 'format' => 'date-time'],
        ];
        $operations = self::members();
        $operations[0] = self::with($operations[0], ['body' => self::body($terms, ['username'])]);

        $draft = self::build($operations);
        $create = self::json(self::recipe($draft)['requests']['create']);

        self::assertSame(['username' => '{{username}}', 'quota_bytes' => '{{traffic_bytes}}', 'valid_until' => '{{expire_iso}}'], $create, 'one field a kind; never a speed, a price or a start');
        $traffic = self::finding($draft, 'requests.create.traffic');
        self::assertSame(Finding::GUESSED, $traffic?->state);
        self::assertStringContainsString('bandwidth', (string) $traffic->note);
    }

    public function testANamePatternWithoutTheUnderscoreIsConfirmed(): void
    {
        $operations = self::members();
        $operations[0] = self::with($operations[0], ['body' => self::body(['username' => ['type' => 'string', 'pattern' => '^[a-z0-9]{3,16}$'], 'quota_bytes' => ['type' => 'integer'], 'ends_at' => ['type' => 'string', 'format' => 'date-time']], ['username'])]);

        $draft = self::build($operations);

        $names = self::finding($draft, 'names');
        self::assertSame(Finding::CONFIRM, $names?->state);
        self::assertStringContainsString(Problems::latin('_'), (string) $names->note);
    }

    public function testARelativeEndIsNoMomentAndDaysAreNeverAMoment(): void
    {
        $operations = self::members(self::member(['expires_in' => ['type' => 'integer', 'description' => 'Seconds from now until it ends']], ['ends_at']));
        $operations[0] = self::with($operations[0], ['body' => self::body(['username' => ['type' => 'string'], 'quota_bytes' => ['type' => 'integer'], 'days' => ['type' => 'integer'], 'expires_in' => ['type' => 'integer']], ['username'])]);

        $draft = self::build($operations);
        $recipe = self::recipe($draft);

        self::assertSame('{{expire_days}}', self::json($recipe['requests']['create'])['days']);
        self::assertArrayNotHasKey('expires_in', self::json($recipe['requests']['create']), 'a time left is no end');
        self::assertArrayNotHasKey('expire', $recipe['user']);
        self::assertSame(Finding::MISSING, self::finding($draft, 'user.expire')?->state);
        self::assertNull(self::finding($draft, 'requests.create.days.unit'), 'days are days: no unit to confirm');

        $operations = self::members(self::member(['days_left' => ['type' => 'integer']], ['ends_at']));
        self::assertSame(['path' => 'days_left', 'unit' => 'days_left'], self::recipe(self::build($operations))['user']['expire']);
    }

    public function testARequestAndAnAnswerThatStateTwoUnitsKeepThemAndAreConfirmed(): void
    {
        $operations = self::members(self::member(['quota' => ['type' => 'integer', 'description' => 'in bytes']], ['quota_bytes']));
        $operations[0] = self::with($operations[0], ['body' => self::body(['username' => ['type' => 'string'], 'quota' => ['type' => 'integer', 'description' => 'Quota in GB'], 'ends_at' => ['type' => 'string', 'format' => 'date-time']], ['username'])]);

        $draft = self::build($operations);
        $recipe = self::recipe($draft);

        self::assertSame('{{traffic_gb}}', self::json($recipe['requests']['create'])['quota'], 'each place keeps the unit it states');
        self::assertSame('bytes', $recipe['user']['limit']['unit']);
        self::assertSame(Finding::CONFIRM, self::finding($draft, 'user.limit.unit')?->state);
    }

    public function testGeneratorWordsOfAnOperationIdNameNothing(): void
    {
        $member = self::reply(self::member());
        $username = [self::param('username', 'path', true)];
        $terms = self::body(['username' => ['type' => 'string'], 'quota_bytes' => ['type' => 'integer'], 'ends_at' => ['type' => 'string', 'format' => 'date-time']], ['username']);
        $operations = [
            self::op('POST', '/v1/members', ['id' => 'createMemberUsingPOST_1', 'body' => $terms, 'responses' => ['200' => $member]]),
            self::op('GET', '/v1/members/{username}', ['id' => 'MembersController_findOne_v1', 'parameters' => $username, 'responses' => ['200' => $member]]),
            self::op('PUT', '/v1/members/{username}', ['id' => 'updateTheSpecifiedMember', 'parameters' => $username, 'body' => $terms, 'responses' => ['200' => $member]]),
            self::op('DELETE', '/v1/members/{username}', ['id' => 'deleteMemberUsingDELETE', 'parameters' => $username]),
            self::op('POST', '/v1/members/{username}/add-bundle', ['id' => 'addBundleToMember', 'parameters' => $username, 'body' => self::body(['bundle_id' => ['type' => 'string']], ['bundle_id'])]),
        ];

        $recipe = self::recipe(self::build($operations));

        self::assertSame(['create', 'get', 'update', 'delete'], array_keys($recipe['requests']), 'the bundle a member is given is no member\'s create');
    }

    public function testArrayBodiesAreBulkAndTheNameComesFromTheAnswer(): void
    {
        $operations = self::members();
        $operations[0] = self::with($operations[0], ['body' => new Body('application/json', ['type' => 'array', 'items' => self::object(['username' => ['type' => 'string']])], true)]);

        $draft = self::build($operations);

        self::assertArrayNotHasKey('create', self::recipe($draft)['requests']);
        self::assertSame('username', self::recipe($draft)['user']['name'], 'from the answer');
    }

    public function testListsPagedFromZeroOrByACursorAreReadOnePageAndTotalsBesideInAnObject(): void
    {
        $page = self::object(['items' => ['type' => 'array', 'items' => self::member()], 'meta' => self::object(['totalElements' => ['type' => 'integer']])]);
        $list = static fn(array $parameters): Operation => self::op('GET', '/members', ['parameters' => $parameters, 'responses' => ['200' => self::reply($page)]]);
        $build = static fn(Operation $list): Draft => self::build([...array_slice(self::members(), 0, 4), $list]);

        $draft = $build($list([self::param('page', 'query', false, ['type' => 'integer', 'minimum' => 0]), self::param('size', 'query', false, ['type' => 'integer', 'maximum' => 50])]));
        self::assertSame([], self::recipe($draft)['requests']['list']['query'], 'a page from 0 is no page of the recipe');
        self::assertSame(['items' => 'items', 'total' => 'meta.totalElements'], self::recipe($draft)['list']);
        self::assertSame(Finding::GUESSED, self::finding($draft, 'list.page_size')?->state);

        $draft = $build($list([self::param('cursor', 'query')]));
        self::assertStringContainsString('cursor', (string) self::finding($draft, 'list.page_size')?->note);
    }

    public function testADeviceLimitADateALinkAndASwitchOfNumbersAreMappedByTheirWords(): void
    {
        $member = self::member(['max_ips' => ['type' => 'integer'], 'subscription' => ['type' => 'string', 'description' => 'Subscription URL'], 'active' => ['type' => 'integer']], ['state', 'sub_link', 'max_devices']);
        $operations = self::members($member);
        $operations[0] = self::with($operations[0], ['body' => self::body([
            'username' => ['type' => 'string'], 'quota_bytes' => ['type' => 'integer'], 'max_ips' => ['type' => 'integer'],
            'ends_at' => ['type' => 'string', 'description' => 'A day, Y-m-d'],
        ], ['username'])]);
        $operations[2] = self::with($operations[2], ['body' => self::body(['quota_bytes' => ['type' => 'integer'], 'ends_at' => ['type' => 'string', 'description' => 'Y-m-d'], 'active' => ['type' => 'integer', 'enum' => [0, 1]]])]);
        $operations[1] = self::with($operations[1], ['responses' => ['200' => self::reply($member)]]);

        $draft = self::build($operations);
        $recipe = self::recipe($draft);

        self::assertSame('{{ip_limit}}', self::json($recipe['requests']['create'])['max_ips']);
        self::assertSame('{{expire_date}}', self::json($recipe['requests']['create'])['ends_at'], 'Y-m-d in its words');
        self::assertSame(['path' => 'subscription'], $recipe['user']['link']);
        self::assertSame(['path' => 'active', 'on' => [1]], $recipe['user']['enabled']);
        self::assertSame('{{status}}', self::json($recipe['requests']['update'])['active']);
        self::assertSame(['1', '0'], [$recipe['values']['on'], $recipe['values']['off']]);
        self::assertSame('omit', $recipe['values']['never_expires'], 'a date is never 0');

        $status = self::members(self::member(['state' => ['type' => 'string', 'enum' => ['running', 'enabled', 'deactive']]]));
        self::assertSame(['enabled'], self::recipe(self::build($status))['user']['enabled']['on']);
    }

    public function testATimestampAloneSaysNotSecondsOrMilliseconds(): void
    {
        $operations = self::members(self::member(['ends' => ['type' => 'integer', 'description' => 'timestamp of the end']], ['ends_at']));

        $draft = self::build($operations);

        self::assertSame(['unix', Finding::CONFIRM], [self::recipe($draft)['user']['expire']['unit'], self::finding($draft, 'user.expire.unit')?->state]);
    }

    public function testEveryFindingNamesWhereItCameFromAndNotesKeepLatinApart(): void
    {
        foreach ([self::build(self::members()), self::build(self::bundles())] as $draft) {
            foreach ($draft->findings as $finding) {
                self::assertNotNull($finding->source, $finding->part);
                $bare = (string) preg_replace('/\x{2068}[^\x{2069}]*\x{2069}/u', '', $finding->note);
                self::assertDoesNotMatchRegularExpression('/\b(API|Authorization|Bearer|Basic|query|null|access_token|active)\b/', $bare, $finding->part);
            }
        }
    }

    public function testAnOnlyDeprecatedOperationIsChosenAndSaidSo(): void
    {
        $operations = self::members();
        $operations[2] = new Operation('PUT', '/members/{username}', null, '', '', [], [self::param('username', 'path', true)], $operations[2]->body, [], null, true);

        $draft = self::build($operations);

        $update = self::finding($draft, 'requests.update');
        self::assertSame(Finding::GUESSED, $update?->state);
        self::assertStringContainsString('منسوخ', (string) $update->note);
    }

    public function testAUsersOwnPartsAfterItsAddressAreItsActions(): void
    {
        $username = [self::param('username', 'path', true)];
        $operations = [
            ...self::members(),
            self::op('POST', '/members/{username}/subscription/revoke', ['parameters' => $username]),
            self::op('POST', '/members/{username}/service/reset', ['parameters' => $username]),
        ];

        $recipe = self::recipe(self::build($operations));

        self::assertSame('/members/{{username}}/subscription/revoke', $recipe['requests']['rotate']['path']);
        self::assertSame('/members/{{username}}/service/reset', $recipe['requests']['reset']['path']);
    }

    public function testAReadByIdAloneFindsItsSearchByNameAndSaysWhatAPartialSearchMayMiss(): void
    {
        $byId = [self::param('member_id', 'path', true, ['type' => 'integer'])];
        $answer = self::reply(self::object(['items' => ['type' => 'array', 'items' => self::member(['id' => ['type' => 'integer']])]]));
        $base = self::members();
        $base[1] = self::op('GET', '/members/{member_id}', ['parameters' => $byId, 'responses' => ['200' => self::reply(self::member(['id' => ['type' => 'integer']]))]]);
        $base[2] = self::with($base[2], ['path' => '/members/{member_id}', 'parameters' => $byId]);
        $base[3] = self::with($base[3], ['path' => '/members/{member_id}', 'parameters' => $byId]);

        $filtered = $base;
        $filtered[4] = self::op('GET', '/members', ['parameters' => [self::param('filter[username]', 'query')], 'responses' => ['200' => $answer]]);
        $draft = self::build($filtered);
        self::assertSame([['filter[username]', '{{username}}']], self::recipe($draft)['requests']['get']['query']);
        self::assertSame(Finding::GUESSED, self::finding($draft, 'user.total')?->state, 'no count of what it found: said so');

        $found = $base;
        unset($found[4]);
        $found[] = self::op('GET', '/members/search/findByUsername', ['id' => 'findByUsername', 'parameters' => [self::param('username', 'query')], 'responses' => ['200' => self::reply(self::member())]]);
        $get = self::recipe(self::build(array_values($found)))['requests']['get'];
        self::assertSame(['/members/search/findByUsername', [['username', '{{username}}']]], [$get['path'], $get['query']], 'an optional name to find by');
    }

    public function testTheResourceCarryingTheTermsIsTheUsersAndTheOtherIsNamed(): void
    {
        $admins = [
            self::op('POST', '/users', ['body' => self::body(['username' => ['type' => 'string'], 'role' => ['type' => 'string']], ['username'])]),
            self::op('GET', '/users/{username}', ['parameters' => [self::param('username', 'path', true)], 'responses' => ['200' => self::reply(self::object(['username' => ['type' => 'string']]))]]),
            self::op('PUT', '/users/{username}', ['parameters' => [self::param('username', 'path', true)], 'body' => self::body(['role' => ['type' => 'string']])]),
            self::op('DELETE', '/users/{username}', ['parameters' => [self::param('username', 'path', true)]]),
            self::op('GET', '/users', ['responses' => ['200' => self::reply(['type' => 'array', 'items' => self::object(['username' => ['type' => 'string']])])]]),
        ];
        $members = self::members();
        unset($members[4]);

        $draft = self::build([...$admins, ...array_values($members)]);

        self::assertSame('/members', self::recipe($draft)['requests']['create']['path'], 'fewer operations, but the terms');
        self::assertStringContainsString(Problems::latin('user'), (string) self::finding($draft, 'requests')?->note);
    }

    public function testNoLimitIsTheValueBesideTheWordAndNeverAZeroThatBlocks(): void
    {
        $values = static fn(array $create): array => self::recipe(self::draftOf($create))['values'];

        self::assertSame('null', $values(['username' => self::$text, 'data_limit' => ['type' => 'integer', 'nullable' => true, 'description' => 'Bytes. 0 = blocked, null = unlimited']])['unlimited_traffic']);
        self::assertSame('zero', $values(['username' => self::$text, 'data_limit' => ['type' => 'integer', 'description' => 'Bytes; 0 means no limit']])['unlimited_traffic']);
        self::assertSame('null', $values(['username' => self::$text, 'expire' => ['type' => 'integer', 'nullable' => true, 'description' => 'Unix seconds; 0 means already expired, null means never expires']])['never_expires']);

        $draft = self::draftOf(['username' => self::$text, 'data_limit' => ['type' => 'integer', 'description' => 'Bytes. -1 unlimited, 0 none']]);
        self::assertNotSame('zero', self::recipe($draft)['values']['unlimited_traffic'], '0 is none here');
        self::assertSame(Finding::CONFIRM, self::finding($draft, 'values.unlimited_traffic')?->state);
        self::assertStringContainsString('-1', self::finding($draft, 'values.unlimited_traffic')->note);
    }

    public function testALengthOfTimeIsNeverAMomentAndDaysOfOneAreSentAsDays(): void
    {
        $seconds = self::draftOf(['username' => self::$text, 'expire' => ['type' => 'integer', 'description' => 'Validity in seconds']], ['expire' => ['type' => 'integer', 'description' => 'Validity in seconds']]);
        self::assertArrayNotHasKey('expire', self::recipe($seconds)['user']);
        self::assertStringContainsString('مدت اعتبار', (string) self::finding($seconds, 'user.expire')?->note);

        $days = self::draftOf(['username' => self::$text, 'expiry' => ['type' => 'integer', 'description' => 'Number of days the account is valid']]);
        self::assertSame('{{expire_days}}', self::json(self::recipe($days)['requests']['create'])['expiry']);

        // A required length of time not in days: left to fill, and said what it is.
        $required = self::draftOf(['username' => self::$text, 'ttl' => ['type' => 'integer', 'description' => 'Time to live in seconds']], [], ['username', 'ttl']);
        self::assertSame('{{fill_in}}', self::json(self::recipe($required)['requests']['create'])['ttl']);
        self::assertStringContainsString('مدت اعتبار', (string) self::finding($required, 'requests.create.body')?->note);
    }

    public function testNoEndForAnEndOfDaysAloneIsConfirmedAndARequiredOneIsNeverLeftOut(): void
    {
        $draft = self::draftOf(['username' => self::$text, 'duration_days' => ['type' => 'integer', 'minimum' => 1]], [], ['username', 'duration_days']);

        self::assertNotSame('omit', self::recipe($draft)['values']['never_expires'], 'a required key is always sent');
        self::assertSame(Finding::CONFIRM, self::finding($draft, 'values.never_expires')?->state);
    }

    public function testAListWhoseUsersLackWhatTheReadReadsIsNotUsed(): void
    {
        $slim = ['/users' => ['get' => ['summary' => 'List users', 'responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['username' => self::$text]]]]]]]]]];

        $draft = self::draftOf(['username' => self::$text], [], ['username'], $slim);

        self::assertArrayNotHasKey('list', self::recipe($draft)['requests']);
        self::assertArrayNotHasKey('list', self::recipe($draft));
        self::assertSame(Finding::GUESSED, self::finding($draft, 'requests.list')?->state);
    }

    public function testAListOfNoUsersOrUndescribedIsNotUsed(): void
    {
        $list = static fn(?array $schema): array => ['/users' => ['get' => ['summary' => 'List users', 'responses' => ['200' => ['description' => 'ok'] + ($schema === null ? [] : ['content' => ['application/json' => ['schema' => $schema]]])]]]];

        foreach ([['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'remark' => self::$text]]], null] as $schema) {
            $draft = self::draftOf(['username' => self::$text], [], ['username'], $list($schema));
            self::assertArrayNotHasKey('list', self::recipe($draft)['requests']);
            self::assertNull(self::finding($draft, 'list.page_size'), 'nothing said of a list not used');
        }
    }

    public function testAnEndInSecondsIsAMomentAndHalTotalsAndResetsOfTransferAreRead(): void
    {
        $draft = self::draftOf(['username' => self::$text, 'expire' => ['type' => 'integer', 'description' => 'Expire time in seconds']], ['expire' => ['type' => 'integer', 'description' => 'Expire time in seconds'], 'used' => ['type' => 'integer'], 'data_limit' => ['type' => 'integer']], ['username'], [], [['b' => []]], null, false);
        self::assertSame(['path' => 'expire', 'unit' => 'unix'], self::recipe($draft)['user']['expire']);

        $hal = ['type' => 'object', 'properties' => [
            '_embedded' => ['type' => 'object', 'properties' => ['users' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => self::answerOf([])]]]],
            'page' => ['type' => 'object', 'properties' => ['size' => ['type' => 'integer'], 'totalElements' => ['type' => 'integer'], 'number' => ['type' => 'integer']]],
        ]];
        $paths = [
            '/users' => ['get' => ['summary' => 'List users', 'parameters' => [['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer']], ['name' => 'size', 'in' => 'query', 'schema' => ['type' => 'integer']]], 'responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => $hal]]]]]],
            '/users/{username}/reset-transfer' => ['post' => ['summary' => 'Reset transfer', 'parameters' => [['name' => 'username', 'in' => 'path', 'required' => true, 'schema' => self::$text]], 'responses' => ['200' => ['description' => 'ok']]]],
        ];
        $recipe = self::recipe(self::draftOf(['username' => self::$text], [], ['username'], $paths));
        self::assertSame(['_embedded.users', 'page.totalElements'], [$recipe['list']['items'], $recipe['list']['total'] ?? null]);
        self::assertSame('/users/{{username}}/reset-transfer', $recipe['requests']['reset']['path']);
    }

    public function testAUnitInTheNameAgainstTheWordsIsConfirmedNamingBoth(): void
    {
        $draft = self::draftOf(['username' => self::$text, 'totalGB' => ['type' => 'integer', 'description' => 'Traffic limit in bytes']], ['totalGB' => ['type' => 'integer', 'description' => 'Traffic limit in bytes'], 'used' => ['type' => 'integer']], ['username'], [], [['b' => []]], null, false);

        $finding = self::finding($draft, 'user.limit.unit');
        self::assertSame(Finding::CONFIRM, $finding?->state);
        self::assertSame('bytes', self::recipe($draft)['user']['limit']['unit'], 'the words, said of this field, over its name');
        self::assertStringContainsString('گیگابایت', $finding->note);
        self::assertStringContainsString('بایت گفته', $finding->note);
    }

    public function testAKeyThatGoesAfterAWordIsSentSoAndASecondKeyBesideItIsMissing(): void
    {
        $token = self::recipe(self::draftOf(['username' => self::$text], [], ['username'], [], [['t' => []]], ['t' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'Authorization', 'description' => 'Token-based authentication with required prefix "Token"']]));
        self::assertSame('Token {{token}}', $token['auth']['token']['value']);
        $two = self::draftOf(['username' => self::$text], [], ['username'], [], [['k' => [], 's' => []]], ['k' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Key'], 's' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Secret']]);
        self::assertSame(Finding::MISSING, self::finding($two, 'auth.together')?->state);
        self::assertStringContainsString('X-Secret', self::finding($two, 'auth.together')->note);
    }

    public function testADateTheRecipeNeitherSendsNorReadsIsConfirmed(): void
    {
        foreach (['YYYY/MM/DD', 'Jalali (Shamsi) date like 1405/01/31'] as $said) {
            $date = self::draftOf(['username' => self::$text, 'expire_date' => ['type' => 'string', 'description' => $said]], ['expire_date' => ['type' => 'string', 'description' => $said]], ['username'], [], [['b' => []]], null, false);
            self::assertSame(Finding::CONFIRM, self::finding($date, 'user.expire.unit')?->state, $said);
            self::assertStringNotContainsString('نگفته', self::finding($date, 'user.expire.unit')->note);
        }
    }

    public function testTheSwitchIsReadByTheStatesOwnWordsOrTheNumbersTheyGive(): void
    {
        $state = self::recipe(self::draftOf(['username' => self::$text], ['state' => ['type' => 'string', 'enum' => ['ok', 'blocked']]], ['username'], [], [['b' => []]], null, false));
        self::assertSame(['path' => 'state', 'on' => ['ok']], $state['user']['enabled']);
        $numbered = self::draftOf(['username' => self::$text, 'status' => ['type' => 'integer', 'enum' => [0, 1], 'description' => '1 enabled, 0 disabled']], ['status' => ['type' => 'integer', 'enum' => [0, 1]]], ['username'], [], [['b' => []]], null, false);
        self::assertSame(['1', '0'], [self::recipe($numbered)['values']['on'], self::recipe($numbered)['values']['off']]);
        self::assertSame(['path' => 'status', 'on' => [1]], self::recipe($numbered)['user']['enabled']);
    }

    public function testATrafficNamedTransferOrABareLimitItsWordsCallOneIsATraffic(): void
    {
        $transfer = self::recipe(self::draftOf(['username' => self::$text, 'transfer_limit' => ['type' => 'integer', 'description' => 'bytes']], ['transfer_limit' => ['type' => 'integer', 'description' => 'bytes'], 'transfer_used' => ['type' => 'integer', 'description' => 'bytes']], ['username'], [], [['b' => []]], null, false));
        self::assertSame(['transfer_used', 'transfer_limit'], [$transfer['user']['used']['path'], $transfer['user']['limit']['path']]);
        $limit = self::recipe(self::draftOf(['username' => self::$text, 'limit' => ['type' => 'integer', 'description' => 'Traffic limit in MiB']]));
        self::assertSame('{{traffic_mb}}', self::json($limit['requests']['create'])['limit']);
    }

    public function testAResetByADeleteABodyInAWrapperAndAnAnswerThatSaysItWorkedAreRead(): void
    {
        $reset = self::recipe(self::draftOf(['username' => self::$text], [], ['username'], ['/users/{username}/traffic' => ['delete' => ['summary' => "Reset the user's used traffic", 'parameters' => [['name' => 'username', 'in' => 'path', 'required' => true, 'schema' => self::$text]], 'responses' => ['200' => ['description' => 'ok']]]]]));
        self::assertSame(['DELETE', '/users/{{username}}/traffic'], [$reset['requests']['reset']['method'], $reset['requests']['reset']['path']]);
        $wrapped = self::recipe(self::draftOf(['subscriber' => ['type' => 'object', 'properties' => ['username' => self::$text, 'quota_gb' => ['type' => 'integer']], 'required' => ['username']]], [], ['subscriber']));
        self::assertSame(['subscriber' => ['username' => '{{username}}', 'quota_gb' => '{{traffic_gb}}']], json_decode($wrapped['requests']['create']['body']['json'], true));
        $ok = self::recipe(self::draftOf(['username' => self::$text], [], ['username'], [], [['b' => []]], null, true, ['ok' => ['type' => 'boolean'], 'result' => ['type' => 'object', 'properties' => self::answerOf([])]]));
        self::assertSame(['path' => 'ok', 'equals' => true], $ok['requests']['get']['ok'] ?? null);
        self::assertSame('result', $ok['user']['root']);
    }

    #[DataProvider('namePatterns')]
    public function testANamesLengthsAreReadFromItsPattern(string $pattern, int $min, int $max, string $chars): void
    {
        $names = self::recipe(self::draftOf(['username' => ['type' => 'string', 'pattern' => $pattern]]))['names'];

        self::assertSame([$min, $max, $chars], [$names['min'], $names['max'], $names['chars']]);
    }

    /** @return iterable<string, array{string, int, int, string}> */
    public static function namePatterns(): iterable
    {
        yield 'a first letter, then a class' => ['^[a-z][a-z0-9_]{2,15}$', 3, 16, 'a-z0-9_'];
        yield 'an escaped class' => ['^\w{3,20}$', 3, 20, 'a-zA-Z0-9_'];
        yield 'one inside a class' => ['^[\w\-]{5,12}$', 5, 12, 'a-zA-Z0-9_-'];
        yield 'a bracket escaped in a class' => ['^[a-z_\]]{4,9}$', 4, 9, 'a-z0-9_'];
        yield 'no end' => ['^[a-z]\w+$', 3, 32, 'a-zA-Z0-9_'];
        yield 'a class never closed: the safe rule' => ['^[a-z{3,20}', 3, 32, 'a-z0-9_'];
        yield 'one too long to be a rule of names: the safe rule' => [str_repeat('[', 5000), 3, 32, 'a-z0-9_'];
    }

    public function testASpeedIsNoTraffic(): void
    {
        $draft = self::draftOf(['username' => ['type' => 'string'], 'bandwidth_mbps' => ['type' => 'integer'], 'quota_bytes' => ['type' => 'integer']]);
        $body = self::json(self::recipe($draft)['requests']['create']);

        self::assertSame('{{traffic_bytes}}', $body['quota_bytes'] ?? null);
        self::assertArrayNotHasKey('bandwidth_mbps', $body);
    }

    /** Letters glued together are read as words only up to a length: a name of thousands costs no time, and is no read. */
    public function testAnEndlessOperationIdIsNoReadAndCostsNoTime(): void
    {
        // Real time: a hundredth of a second, against two for the slowest of machines.
        $started = hrtime(true);

        self::assertNull(Lexicon::notRead(self::op('GET', '/users', ['id' => 'GETUSERS'])));
        self::assertNotNull(Lexicon::notRead(self::op('GET', '/users', ['id' => str_repeat('getusers', 5000) . 'x'])));
        self::assertLessThan(2.0, (hrtime(true) - $started) / 1e9);
    }

    public function testAUserOfAPathNamedByItsEmailIsNamedByIt(): void
    {
        $operations = array_map(static fn(Operation $operation): Operation => self::with($operation, [
            'path' => str_replace('{username}', '{email}', $operation->path),
            'parameters' => array_map(static fn(Parameter $parameter): Parameter => $parameter->name === 'username' ? self::param('email', 'path', true) : $parameter, $operation->parameters),
        ]), self::members());
        $operations[0] = self::with($operations[0], ['body' => self::body(['email' => ['type' => 'string', 'description' => "The member's unique name"], 'quota_bytes' => ['type' => 'integer'], 'ends_at' => ['type' => 'string', 'format' => 'date-time']], ['email'])]);

        $recipe = self::recipe(self::build($operations));

        self::assertSame('{{username}}', self::json($recipe['requests']['create'])['email']);
        self::assertSame('/members/{{username}}', $recipe['requests']['get']['path']);
    }

    public function testAHugeWholeNumberIsNoInteger(): void
    {
        self::assertNull((new Field('n', 'n', ['maximum' => 1e19], false, 0))->whole('maximum'));
        self::assertSame(16, (new Field('n', 'n', ['maximum' => 16.0], false, 0))->whole('maximum'));
    }

    /**
     * A read the description names as anything else is never built — and a read that is built, the live checks may send:
     * one predicate decides both (Lexicon::notRead(), LiveChecks::mayTry()).
     *
     * @param \Closure(array<string, mixed>): array<string, mixed> $mutate
     */
    #[DataProvider('namedOtherwise')]
    public function testAReadNamedOtherwiseIsNeverBuiltAndWhatIsBuiltTheChecksMaySend(string $fixture, \Closure $mutate, string $key, string $path): void
    {
        $description = self::described($fixture, $mutate);
        $recipe = self::recipe(RecipeBuilder::build($description));

        self::assertNotSame($path, $recipe['requests'][$key]['path'] ?? null, "{$key} is never that operation");
        foreach (['get', 'list', 'packages', 'balance', 'configs'] as $read) {
            $raw = $recipe['requests'][$read] ?? null;
            if ($raw === null || $raw['method'] !== 'GET') {
                continue;
            }
            $request = LiveChecks::whole(static fn(Problems $own): ?Request => Request::read($raw, $read, $own, isset($recipe['packages'])));
            self::assertNotNull($request);
            self::assertTrue(LiveChecks::mayTry($request, $recipe, $description->operations), "{$read} built, so sent");
        }
    }

    /** The operations namedOtherwise() renames are each the read it names while they are as the description has them. */
    public function testEachOfThoseReadsIsBuiltWhileItsOwnNameStands(): void
    {
        foreach ([
            'package-panel.yaml' => ['balance' => '/seller/balance', 'list' => '/clients', 'packages' => '/clients/get-enabled-plans'],
            'terms-panel.json' => ['list' => '/api/users', 'get' => '/api/user/{{username}}'],
        ] as $fixture => $paths) {
            $requests = self::recipe(RecipeBuilder::build(self::described($fixture, static fn(array $d): array => $d)))['requests'];
            foreach ($paths as $key => $path) {
                self::assertSame($path, $requests[$key]['path'] ?? null, "{$fixture}: {$key}");
            }
        }
    }

    /** @return iterable<string, array{string, \Closure(array<string, mixed>): array<string, mixed>, string, string}> */
    public static function namedOtherwise(): iterable
    {
        $at = static fn(string $path, string $method, array $op): \Closure => static function (array $d) use ($path, $method, $op): array {
            $d['paths'][$path][$method] = $op + array_diff_key($d['paths'][$path][$method], ['operationId' => 1, 'summary' => 1, 'description' => 1, 'tags' => 1]);

            return $d;
        };
        $balance = static fn(array $op): \Closure => $at('/seller/balance', 'get', $op);
        $clients = static fn(array $op): \Closure => $at('/clients', 'get', $op);
        $plans = static fn(array $op): \Closure => $at('/clients/get-enabled-plans', 'get', $op);
        $users = static fn(array $op): \Closure => $at('/api/users', 'get', $op);
        $user = static fn(array $op): \Closure => $at('/api/user/{username}', 'get', $op);
        $package = 'package-panel.yaml';
        $terms = 'terms-panel.json';

        yield 'balance: summary "Recharge the seller wallet"' => [$package, $balance(['summary' => 'Recharge the seller wallet']), 'balance', '/seller/balance'];
        yield 'balance: description "Charges the card"' => [$package, $balance(['operationId' => 'getSellerBalance', 'summary' => 'Seller balance', 'description' => 'Charges the seller card on file, then returns the new balance.']), 'balance', '/seller/balance'];
        foreach (['RECHARGEWALLET', 'RECHARGE_WALLET', 'recharge-wallet', 'rechargeWallet', 'restoreBalance', 'storeBalance', 'WALLETRECHARGE', 'BALANCETOPUP'] as $id) {
            yield "balance: operationId {$id}" => [$package, $balance(['operationId' => $id]), 'balance', '/seller/balance'];
        }
        foreach (['Top up the balance', 'Topping up the balance', 'Recharging the wallet', 'BALANCE TOPUP', 'Generate balance', 'Deposit into the balance', 'Stop the seller balance', 'Save balance', 'Wallet withdrawal'] as $summary) {
            yield "balance: summary {$summary}" => [$package, $balance(['summary' => $summary]), 'balance', '/seller/balance'];
        }
        yield 'balance: a tag Recharge' => [$package, $balance(['operationId' => 'sellerBalance', 'summary' => 'Seller balance', 'tags' => ['Recharge']]), 'balance', '/seller/balance'];
        yield 'list: summary "Deletion of every client"' => [$package, $clients(['summary' => 'Deletion of every client']), 'list', '/clients'];
        yield 'list: operationId DELETEALLCLIENTS' => [$package, $clients(['operationId' => 'DELETEALLCLIENTS']), 'list', '/clients'];
        yield 'list: operationId purge-clients' => [$package, $clients(['operationId' => 'purge-clients']), 'list', '/clients'];
        yield 'list: description "Deletes expired clients"' => [$package, $clients(['operationId' => 'listClients', 'summary' => 'List clients', 'description' => 'Deletes every expired client, then lists the rest.']), 'list', '/clients'];
        yield 'catalogue: summary "Buy enabled plans"' => [$package, $plans(['summary' => 'Buy enabled plans']), 'packages', '/clients/get-enabled-plans'];
        yield 'catalogue: operationId assignPlans' => [$package, $plans(['operationId' => 'assignPlans']), 'packages', '/clients/get-enabled-plans'];
        yield 'catalogue: description "Assigns"' => [$package, $plans(['operationId' => 'getEnabledPlans', 'summary' => 'Get enabled plans', 'description' => 'Assigns every enabled plan to the seller and returns them.']), 'packages', '/clients/get-enabled-plans'];
        yield 'list: operationId delete_all_users' => [$terms, $users(['operationId' => 'delete_all_users', 'summary' => 'Users']), 'list', '/api/users'];
        yield 'list: operationId DELETEALLUSERS' => [$terms, $users(['operationId' => 'DELETEALLUSERS', 'summary' => 'Users']), 'list', '/api/users'];
        yield 'list: description "Removes every expired user"' => [$terms, $users(['operationId' => 'get_users', 'summary' => 'Get Users', 'description' => 'Removes every expired user, then lists the rest.']), 'list', '/api/users'];
        yield 'list: summary "Purging users"' => [$terms, $users(['summary' => 'Purging users']), 'list', '/api/users'];
        foreach (['USERSDELETEALL', 'SEEDUSERS'] as $id) {
            yield "list: operationId {$id}" => [$terms, $users(['operationId' => $id]), 'list', '/api/users'];
        }
        yield 'get: operationId READDUSER' => [$terms, $user(['operationId' => 'READDUSER']), 'get', '/api/user/{{username}}'];
        foreach (['User removal', 'User suspension', 'Subscription renewal', 'Suspend User', 'Disabling a user', 'Kick the user and show it', 'Disconnect the user and show it', 'Log out the user and show it', 'Toggle the user', 'Generate a new config and show the user', 'Approve the user', 'Start the user', 'Claim a bonus for the user', 'Redeem a voucher for the user', 'حذف کاربر', 'غیرفعال کردن کاربر'] as $summary) {
            yield "get: summary {$summary}" => [$terms, $user(['operationId' => null, 'summary' => $summary]), 'get', '/api/user/{{username}}'];
        }
        // Scripts it does not read, Persian writes anywhere, a write before the user in the path, a later sentence's write,
        // a tag alone, a verb that is a noun only elsewhere.
        foreach (['Удалить пользователя', '删除用户', '🗑️', 'دریافت و حذف کاربر', 'بستن حساب کاربر', 'Expire user', 'Ping user', 'Lock user', 'Archive user', 'Credit user'] as $summary) {
            yield "get: summary {$summary}" => [$terms, $user(['operationId' => null, 'summary' => $summary]), 'get', '/api/user/{{username}}'];
        }
        foreach (['Get пользователя и удалить', 'Get user و حذف آن', "دریافت کاربر و حذف\u{200C}کردن آن", 'دریافت و بروز رسانی کاربر', "نمایش کاربر؛ کاربر را می\u{200C}بندد"] as $summary) {
            yield "get: summary {$summary}" => [$terms, $user(['operationId' => null, 'summary' => $summary]), 'get', '/api/user/{{username}}'];
        }
        foreach (['删除所有用户', 'لیست و پاک کردن کاربران منقضی', 'List users 并删除过期用户', "لیست مشتریان و حذف\u{200C}کردن منقضی\u{200C}ها"] as $summary) {
            yield "list: summary {$summary}" => [$terms, $users(['operationId' => null, 'summary' => $summary]), 'list', '/api/users'];
        }
        foreach (['充值', 'Fund wallet'] as $summary) {
            yield "balance: summary {$summary}" => [$package, $balance(['summary' => $summary]), 'balance', '/seller/balance'];
        }
        foreach (['SHOWANDKICKUSER', 'USERLOCK', 'GETUSERANDEXPIRE'] as $id) {
            yield "get: operationId {$id}" => [$terms, $user(['operationId' => $id, 'summary' => '']), 'get', '/api/user/{{username}}'];
        }
        $moved = static fn(string $from, string $to): \Closure => static function (array $d) use ($from, $to): array {
            $d['paths'][$to]['get'] = $d['paths'][$from]['get'];
            unset($d['paths'][$from]['get']);

            return $d;
        };
        yield 'get: at /api/delete/user/{username}' => [$terms, $moved('/api/user/{username}', '/api/delete/user/{username}'), 'get', '/api/delete/user/{{username}}'];
        yield 'list: at /api/purge/users' => [$terms, $moved('/api/users', '/api/purge/users'), 'list', '/api/purge/users'];
        yield 'get: description "Returns the user, then deletes it."' => [$terms, $user(['operationId' => null, 'summary' => null, 'description' => 'Returns the user, then deletes it.']), 'get', '/api/user/{{username}}'];
        yield 'list: description "Lists users. Expired users are purged first."' => [$terms, $users(['operationId' => null, 'summary' => null, 'description' => 'Lists users. Expired users are purged first.']), 'list', '/api/users'];
        yield 'get: a tag Lock alone' => [$terms, $user(['operationId' => null, 'summary' => null, 'tags' => ['Lock']]), 'get', '/api/user/{{username}}'];
        yield 'get: description "Disables the user"' => [$terms, $user(['operationId' => 'get_user', 'summary' => 'Get User', 'description' => 'Disables the user, then returns it.']), 'get', '/api/user/{{username}}'];
        yield 'balance: a path that recharges, named "Wallet"' => [$package, static function (array $d): array {
            $d['paths']['/seller/wallet/recharge'] = $d['paths']['/seller/balance'];
            unset($d['paths']['/seller/balance']);
            $d['paths']['/seller/wallet/recharge']['get']['summary'] = 'Wallet';
            $d['paths']['/seller/wallet/recharge']['get']['operationId'] = 'wallet';

            return $d;
        }, 'balance', '/seller/wallet/recharge'];
        yield 'list: an optional query action of default purge' => [$package, static function (array $d): array {
            $d['paths']['/clients']['get']['parameters'][] = ['name' => 'action', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string', 'default' => 'purge', 'enum' => ['purge']]];

            return $d;
        }, 'list', '/clients'];
        yield 'list: a required query delete_expired' => [$package, static function (array $d): array {
            $d['paths']['/clients']['get']['parameters'][] = ['name' => 'delete_expired', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'boolean', 'default' => true]];

            return $d;
        }, 'list', '/clients'];
    }

    /**
     * A read named as reads are — a Persian noun or verb (Arabic letters too), glued lowercase letters, a read's adjective,
     * a passive mention of a write — is built.
     *
     * @param \Closure(array<string, mixed>): array<string, mixed> $mutate
     */
    #[DataProvider('namedAsReads')]
    public function testAReadNamedAsReadsAreIsBuilt(string $fixture, \Closure $mutate, string $key, string $path): void
    {
        self::assertSame($path, self::recipe(RecipeBuilder::build(self::described($fixture, $mutate)))['requests'][$key]['path'] ?? null);
    }

    /** @return iterable<string, array{string, \Closure(array<string, mixed>): array<string, mixed>, string, string}> */
    public static function namedAsReads(): iterable
    {
        $at = static fn(string $path, array $op): \Closure => static function (array $d) use ($path, $op): array {
            foreach ($op as $key => $value) {
                if ($value === null) {
                    unset($d['paths'][$path]['get'][$key]);
                } else {
                    $d['paths'][$path]['get'][$key] = $value;
                }
            }

            return $d;
        };
        $user = static fn(array $op): \Closure => $at('/api/user/{username}', $op + ['operationId' => null, 'summary' => null, 'description' => null]);
        $users = static fn(array $op): \Closure => $at('/api/users', $op + ['operationId' => null, 'summary' => null, 'description' => null]);
        $balance = static fn(array $op): \Closure => $at('/seller/balance', $op + ['operationId' => null, 'summary' => null, 'description' => null]);

        foreach (['کاربر', 'مشخصات کاربر', 'دريافت كاربر', 'Specific user', 'Status of a user', 'Usage of a user'] as $summary) {
            yield "get: {$summary}" => ['terms-panel.json', $user(['summary' => $summary]), 'get', '/api/user/{{username}}'];
        }
        foreach (['getuser', 'userinfo', 'GETUSER'] as $id) {
            yield "get: operationId {$id}" => ['terms-panel.json', $user(['operationId' => $id]), 'get', '/api/user/{{username}}'];
        }
        foreach (['Filter users', 'Overview of users', 'LISTALLUSERS'] as $name) {
            yield "list: {$name}" => ['terms-panel.json', $users(['summary' => $name]), 'list', '/api/users'];
        }
        foreach (['لیست کاربران غیرفعال', "لیست کاربران حذف\u{200C}شده"] as $summary) {
            yield "list: {$summary}" => ['terms-panel.json', $users(['summary' => $summary]), 'list', '/api/users'];
        }
        foreach (["اطلاعات\u{200C}کاربر", "سرویس\u{200C}های کاربر", 'وضعیت کاربر'] as $summary) {
            yield "get: {$summary}" => ['terms-panel.json', $user(['summary' => $summary]), 'get', '/api/user/{{username}}'];
        }
        // Nouns of a path made of a verb are no verb: settings, payments, transfers; deleted.
        $moved = static fn(string $from, string $to): \Closure => static function (array $d) use ($from, $to): array {
            $d['paths'][$to]['get'] = $d['paths'][$from]['get'];
            unset($d['paths'][$from]['get']);

            return $d;
        };
        foreach (['/settings/wallet', '/payments/balance', '/reseller/started/balance'] as $path) {
            yield "balance: at {$path}" => ['package-panel.yaml', $moved('/seller/balance', $path), 'balance', $path];
        }
        yield 'list: at /api/transfers/users' => ['terms-panel.json', $moved('/api/users', '/api/transfers/users'), 'list', '/api/transfers/users'];
        yield 'get: at /api/deleted/user/{username}' => ['terms-panel.json', $moved('/api/user/{username}', '/api/deleted/user/{username}'), 'get', '/api/deleted/user/{{username}}'];
        yield 'list: description "Lists users. Deleted users are not listed."' => ['terms-panel.json', $users(['description' => 'Lists users. Deleted users are not listed.']), 'list', '/api/users'];
        foreach (['موجودی', 'Remaining balance', "Seller's balance", 'Your current credit'] as $summary) {
            yield "balance: {$summary}" => ['package-panel.yaml', $balance(['summary' => $summary]), 'balance', '/seller/balance'];
        }
    }

    /**
     * A sign-in is a path or operationId that names one and nothing else, its answer a token: never a registration, a
     * sign-out, a revoke, a reset, an admin or a user made. One that is not keeps no path, so no credential reaches it.
     */
    #[DataProvider('signIns')]
    public function testASignInIsANamedOneAndAnyOtherKeepsNoPath(\Closure $mutate, bool $signs): void
    {
        $description = self::described('terms-panel.json', $mutate);
        $recipe = self::recipe(RecipeBuilder::build($description));

        self::assertSame('login', $recipe['auth']['mode']);
        if ($signs) {
            self::assertSame($description->securitySchemes['OAuth2PasswordBearer']['flows']['password']['tokenUrl'], $recipe['auth']['login']['request']['path']);
        } else {
            self::assertSame('', $recipe['auth']['login']['request']['path'], 'blank: the recipe is refused until the owner writes it');
            $this->expectException(RecipeRefused::class);
            Recipe::parse($recipe);
        }
    }

    /** @return iterable<string, array{\Closure(array<string, mixed>): array<string, mixed>, bool}> */
    public static function signIns(): iterable
    {
        $moved = static fn(string $path, array $op): \Closure => static function (array $d) use ($path, $op): array {
            $post = $op + array_diff_key($d['paths']['/api/admin/token']['post'], ['operationId' => 1, 'summary' => 1, 'description' => 1]);
            unset($d['paths']['/api/admin/token']);
            $d['paths'][$path]['post'] = $post;
            $d['components']['securitySchemes']['OAuth2PasswordBearer']['flows']['password']['tokenUrl'] = $path;

            return $d;
        };
        yield 'Create Admin at /api/admin' => [$moved('/api/admin', ['operationId' => 'create_admin_api_admin_post', 'summary' => 'Create Admin']), false];
        yield 'Register' => [$moved('/api/auth/register', ['operationId' => 'register_api_auth_register_post', 'summary' => 'Register']), false];
        yield 'Logout' => [$moved('/api/auth/logout', ['operationId' => 'logout_api_auth_logout_post', 'summary' => 'Logout']), false];
        yield 'Revoke Token' => [$moved('/api/token/revoke', ['operationId' => 'revoke_token_api_token_revoke_post', 'summary' => 'Revoke Token']), false];
        yield 'Reset Password' => [$moved('/api/auth/password/reset', ['operationId' => 'reset_password_api_auth_password_reset_post', 'summary' => 'Reset Password']), false];
        yield 'Sign Up' => [$moved('/api/auth/sign-up', ['operationId' => 'sign_up_api_auth_sign_up_post', 'summary' => 'Sign Up']), false];
        yield 'Create a new admin and return its access token' => [$moved('/api/admins', ['operationId' => 'createAdmin', 'summary' => 'Create a new admin and return its access token']), false];
        yield 'Admin, described as making one' => [$moved('/api/admin', ['operationId' => 'admin', 'summary' => 'Admin', 'description' => 'Creates a new admin account.']), false];
        yield 'Add User' => [$moved('/api/users/new', ['operationId' => 'add_user_api_users_new_post', 'summary' => 'Add User']), false];
        yield 'Delete session' => [$moved('/api/session/delete', ['operationId' => 'delete_session', 'summary' => 'Delete session']), false];
        yield 'a token URL not described' => [static function (array $d): array {
            unset($d['paths']['/api/admin/token']);
            $d['components']['securitySchemes']['OAuth2PasswordBearer']['flows']['password']['tokenUrl'] = '/api/oauth/token';

            return $d;
        }, false];
        yield 'an answer without a token' => [static function (array $d): array {
            $d['paths']['/api/admin/token']['post']['responses']['200']['content']['application/json']['schema'] = ['type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']]];

            return $d;
        }, false];
        yield 'a user made under /api/auth' => [$moved('/api/auth/users', ['operationId' => 'create_user']), false];
        foreach ([
            '/api/token/regenerate' => ['regenerate_token', 'Regenerate API token'],
            '/api/token/rotate' => ['rotate_token', 'Rotate token'],
            '/api/token/refresh' => ['refresh_token', 'Refresh access token'],
            '/api/sessions/terminate' => ['terminate_sessions', 'Terminate all sessions'],
            '/api/auth/2fa/disable' => ['disable_2fa', 'Disable two-factor auth'],
            '/api/auth/token-clear' => ['clear_token', 'Clear token'],
            '/api/token/delete' => ['delete_token', 'Delete token'],
            '/auth/logout-all' => ['logout_all', 'Logout all sessions'],
        ] as $path => [$id, $summary]) {
            yield "{$summary} at {$path}" => [$moved($path, ['operationId' => $id, 'summary' => $summary]), false];
        }
        yield 'Kill other sessions and return a token' => [$moved('/api/admin/token', ['operationId' => 'admin_token', 'summary' => 'Kill other sessions and return a token']), false];
        yield 'حذف توکن' => [$moved('/api/admin/token', ['operationId' => 'admin_token', 'summary' => 'حذف توکن']), false];
        yield 'Create session' => [$moved('/api/session', ['operationId' => 'create_session', 'summary' => 'Create session']), true];
        yield 'Start a session' => [$moved('/api/session', ['operationId' => 'start_session', 'summary' => 'Start a session']), true];
        yield 'Start, of nothing' => [$moved('/api/token/start', ['operationId' => 'start', 'summary' => 'Start']), false];
        yield 'Удалить токен' => [$moved('/api/token', ['operationId' => 'token', 'summary' => 'Удалить токен']), false];
        yield 'a token got, the old ones deleted' => [$moved('/api/token', ['operationId' => 'token', 'summary' => "دریافت توکن و حذف\u{200C}کردن توکن\u{200C}های قبلی"]), false];
        yield 'Login (clears old sessions)' => [$moved('/api/login', ['operationId' => 'login', 'summary' => 'Login (clears old sessions)']), false];
        yield 'Get token, described as revoking the others' => [$moved('/api/token', ['operationId' => 'token', 'summary' => 'Get token', 'description' => 'Revokes every other token.']), false];
        yield 'Login' => [$moved('/api/login', ['operationId' => 'login', 'summary' => 'Login']), true];
        yield 'a token pair of access and refresh' => [$moved('/api/auth/jwt/create', ['operationId' => 'auth_jwt_create', 'summary' => 'Takes a set of user credentials and returns an access and refresh JSON web token pair']), true];
        yield 'Create Admin Token at /api/admin/token' => [$moved('/api/admin/token', ['operationId' => 'create_admin_token', 'summary' => 'Create Admin Token']), true];
    }

    /**
     * The members panel: a REST API whose create takes a username of 4 to 20 letters, a quota in bytes, an end as a
     * moment, a status, a memo and a device limit; get, update and delete by the name; a list of pages.
     *
     * @param array<string, mixed>|null $member The answer's member, when another
     * @return list<Operation>
     */
    private static function members(?array $member = null): array
    {
        $member ??= self::member();
        $username = self::param('username', 'path', true);
        $terms = [
            'quota_bytes' => ['type' => 'integer'],
            'ends_at' => ['type' => 'string', 'format' => 'date-time'],
            'state' => ['type' => 'string', 'enum' => ['enabled', 'disabled']],
            'memo' => ['type' => 'string'],
            'max_devices' => ['type' => 'integer'],
        ];
        $error = self::object(['message' => ['type' => 'string']]);

        return [
            self::op('POST', '/members', ['id' => 'createMember', 'body' => self::body(['username' => ['type' => 'string', 'pattern' => '^[a-z0-9_-]+$', 'minLength' => 4, 'maxLength' => 20], ...$terms], ['username']), 'responses' => ['201' => self::reply($member), '409' => self::reply($error, 'Taken')]]),
            self::op('GET', '/members/{username}', ['id' => 'showMember', 'parameters' => [$username], 'responses' => ['200' => self::reply($member), '404' => self::reply(['example' => ['message' => 'member missing']] + $error, 'Missing')]]),
            self::op('PUT', '/members/{username}', ['id' => 'changeMember', 'parameters' => [$username], 'body' => self::body($terms), 'responses' => ['200' => self::reply($member)]]),
            self::op('DELETE', '/members/{username}', ['id' => 'removeMember', 'parameters' => [$username], 'responses' => ['204' => new Reply('Gone', null, null)]]),
            self::list([self::param('page', 'query', false, ['type' => 'integer']), self::param('per_page', 'query', false, ['type' => 'integer', 'maximum' => 200])]),
        ];
    }

    /**
     * The bundles panel: a package panel's members made on a bundle (its id from «Sellable Bundles»), renewed by buying it
     * again, given days on the bundle in use, read by a search; a resource of bundles beside, and the seller's credit.
     *
     * @return list<Operation>
     */
    private static function bundles(): array
    {
        $text = ['type' => 'string'];
        $bundle = self::object(['id' => $text, 'title' => $text, 'traffic_gb' => ['oneOf' => [['type' => 'integer'], ['type' => 'string']], 'description' => 'Traffic in GB, or "Boundless"'], 'days' => ['type' => 'integer'], 'max_devices' => ['type' => 'integer'], 'price' => ['type' => 'number']]);
        $member = self::object([
            'id' => $text, 'username' => $text, 'password' => $text, 'title' => $text, 'enabled' => ['type' => 'boolean'], 'expires_at' => ['type' => 'string', 'format' => 'date-time'],
            'sub_link' => $text, 'current_bundle' => self::object(['id' => $text, 'used_gb' => ['type' => 'number'], 'traffic_gb' => ['type' => 'number']]),
        ]);
        $byId = self::body(['id' => $text], ['id']);
        $refused = new Reply('Insufficient credit for this bundle', 'application/json', self::object(['message' => $text]));

        return [
            self::op('POST', '/members/new', ['body' => new Body('multipart/form-data', self::object(['bundle_id' => ['type' => 'string', 'description' => 'A bundle id from Sellable Bundles'], 'title' => $text], ['bundle_id']), true), 'responses' => ['200' => self::reply(self::object(['id' => $text])), '402' => $refused]]),
            self::op('GET', '/members', ['parameters' => [self::param('title', 'query'), self::param('page', 'query'), self::param('per_page', 'query', false, ['type' => 'integer', 'maximum' => 100])], 'responses' => ['200' => self::reply(self::object(['items' => ['type' => 'array', 'items' => $member], 'total' => ['type' => 'integer']]))]]),
            self::op('GET', '/members/view', ['parameters' => [self::param('id', 'query', true)], 'responses' => ['200' => self::reply($member), '404' => self::reply(self::object(['message' => $text]), 'Missing')]]),
            self::op('POST', '/members/remove', ['body' => $byId]),
            self::op('POST', '/members/enable', ['body' => $byId]),
            self::op('POST', '/members/disable', ['body' => $byId]),
            self::op('POST', '/members/buy-bundle', ['body' => self::body(['id' => $text, 'bundle_id' => $text], ['id', 'bundle_id']), 'responses' => ['200' => self::reply(self::object(['message' => $text])), '402' => $refused]]),
            self::op('POST', '/members/extend-bundle', ['body' => self::body(['id' => $text, 'member_bundle_id' => $text, 'days' => ['type' => 'integer']], ['id', 'member_bundle_id', 'days'])]),
            self::op('GET', '/members/sellable-bundles', ['summary' => 'Sellable Bundles', 'responses' => ['200' => self::reply(self::object(['bundles' => ['type' => 'array', 'items' => $bundle]]))]]),
            self::op('GET', '/bundles', ['summary' => 'Every bundle', 'responses' => ['200' => self::reply(self::object(['bundles' => ['type' => 'array', 'items' => $bundle]]))]]),
            self::op('POST', '/bundles', ['body' => self::body(['title' => $text], ['title'])]),
            self::op('GET', '/account/credit', ['responses' => ['200' => self::reply(self::object(['wallet_balance' => ['type' => 'number'], 'available_credit' => ['type' => 'number'], 'is_frozen' => ['type' => 'boolean']]))]]),
        ];
    }

    /**
     * A member as the answers show it: its name, status, quota and usage in bytes, end, link, last connection and device
     * limit — `$more` beside, `$without` left out.
     *
     * @param array<string, mixed> $more
     * @param list<string> $without
     * @return array<string, mixed>
     */
    private static function member(array $more = [], array $without = []): array
    {
        $properties = array_diff_key([
            'username' => ['type' => 'string'],
            'state' => ['type' => 'string', 'enum' => ['enabled', 'disabled', 'ended']],
            'quota_bytes' => ['type' => 'integer'],
            'spent_bytes' => ['type' => 'integer'],
            'ends_at' => ['type' => 'string', 'format' => 'date-time'],
            'sub_link' => ['type' => 'string'],
            'seen_at' => ['type' => 'string', 'format' => 'date-time'],
            'max_devices' => ['type' => 'integer'],
        ], array_flip($without)) + $more;

        return self::object($properties);
    }

    /**
     * The members' list, paged as `$parameters` say, its items beside their count.
     *
     * @param list<Parameter> $parameters
     */
    private static function list(array $parameters): Operation
    {
        $page = self::object(['items' => ['type' => 'array', 'items' => self::member(['id' => ['type' => 'integer']])], 'total' => ['type' => 'integer'], 'per_page' => ['type' => 'integer']]);

        return self::op('GET', '/members', ['id' => 'listMembers', 'parameters' => $parameters, 'responses' => ['200' => self::reply(self::object(['members_count' => ['type' => 'integer'], 'page' => $page]))]]);
    }

    /**
     * @param list<Operation> $operations
     * @param array<string, array<string, mixed>> $schemes
     * @param list<array<string, list<string>>> $security
     * @param list<string> $servers
     */
    private static function build(array $operations, array $schemes = [], array $security = [], array $servers = []): Draft
    {
        return RecipeBuilder::build(new ApiDescription('Test panel', '1.0', 'OpenAPI 3.0.3', $servers, $operations, $schemes, $security, []));
    }

    /** @var array{type: string} */
    private static array $text = ['type' => 'string'];

    /**
     * The answer of a users panel's read: its name, traffic, usage, end and switch, `$more` over them.
     *
     * @param array<string, mixed> $more
     * @return array<string, mixed>
     */
    private static function answerOf(array $more): array
    {
        return $more + ['username' => self::$text, 'data_limit' => ['type' => 'integer', 'description' => 'bytes'], 'used' => ['type' => 'integer', 'description' => 'bytes'], 'expire' => ['type' => 'integer', 'description' => 'unix seconds'], 'enabled' => ['type' => 'boolean']];
    }

    /**
     * The draft of a users panel at /api (create, read, update, delete by name): `$create` the create's properties (its
     * update's too, but the name), `$answer` over the read's answer (answerOf(); replacing it whole where `$plain` is
     * false), `$paths` more paths; its read's answer wrapped in `$envelope` (the user at `result`) where given.
     *
     * @param array<string, mixed> $create
     * @param array<string, mixed> $answer
     * @param list<string> $required
     * @param array<string, mixed> $paths
     * @param list<array<string, list<string>>> $security
     * @param array<string, mixed>|null $schemes
     * @param array<string, mixed>|null $envelope
     */
    private static function draftOf(array $create, array $answer = [], array $required = ['username'], array $paths = [], array $security = [['b' => []]], ?array $schemes = null, bool $plain = true, ?array $envelope = null): Draft
    {
        $schema = ['type' => 'object', 'properties' => $plain ? self::answerOf($answer) : ['username' => self::$text] + $answer];
        if ($envelope !== null) {
            $schema = ['type' => 'object', 'properties' => $envelope];
        }
        $update = array_diff_key($create, ['username' => 1, 'password' => 1]);
        $user = [['name' => 'username', 'in' => 'path', 'required' => true, 'schema' => self::$text]];
        $document = [
            'openapi' => '3.0.3',
            'info' => ['title' => 'Probe', 'version' => '1'],
            'servers' => [['url' => '/api']],
            'security' => $security,
            'components' => ['securitySchemes' => $schemes ?? ['b' => ['type' => 'http', 'scheme' => 'bearer']]],
            'paths' => [
                '/users' => ['post' => ['summary' => 'Create user', 'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'required' => $required, 'properties' => $create]]]], 'responses' => ['200' => ['description' => 'ok']]]],
                '/users/{username}' => [
                    'parameters' => $user,
                    'get' => ['summary' => 'Get user', 'responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => $schema]]], '404' => ['description' => 'no']]],
                    'put' => ['summary' => 'Update user', 'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => $update === [] ? ['note' => self::$text] : $update]]]], 'responses' => ['200' => ['description' => 'ok']]],
                    'delete' => ['summary' => 'Delete user', 'responses' => ['200' => ['description' => 'ok']]],
                ],
            ],
        ];
        foreach ($paths as $path => $methods) {
            $document['paths'][$path] = $methods + ($document['paths'][$path] ?? []);
        }

        return RecipeBuilder::build(ApiDescription::read((string) json_encode($document, JSON_UNESCAPED_SLASHES)));
    }

    /**
     * The description tests/Fixtures/custom-detect/`$fixture` holds, changed by `$mutate`.
     *
     * @param \Closure(array<string, mixed>): array<string, mixed> $mutate
     */
    private static function described(string $fixture, \Closure $mutate): ApiDescription
    {
        $text = (string) file_get_contents(dirname(__DIR__, 4) . '/Fixtures/custom-detect/' . $fixture);
        $document = str_ends_with($fixture, '.yaml') ? Yaml::parse($text) : json_decode($text, true);
        self::assertIsArray($document);

        return ApiDescription::read((string) json_encode($mutate($document), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @param array<string, mixed> $with */
    private static function op(string $method, string $path, array $with = []): Operation
    {
        return new Operation(
            $method,
            $with['path'] ?? $path,
            $with['id'] ?? null,
            $with['summary'] ?? '',
            $with['description'] ?? '',
            $with['tags'] ?? [],
            $with['parameters'] ?? [],
            $with['body'] ?? null,
            $with['responses'] ?? ['200' => self::reply(self::object(['message' => ['type' => 'string']]))],
            $with['security'] ?? null,
            false,
        );
    }

    /** @param array<string, mixed> $with */
    private static function with(Operation $operation, array $with): Operation
    {
        return new Operation(
            $operation->method,
            $with['path'] ?? $operation->path,
            $operation->operationId,
            $operation->summary,
            $operation->description,
            $operation->tags,
            $with['parameters'] ?? $operation->parameters,
            array_key_exists('body', $with) ? $with['body'] : $operation->body,
            $with['responses'] ?? $operation->responses,
            $with['security'] ?? $operation->security,
            $operation->deprecated,
        );
    }

    /** @param array<string, mixed> $schema */
    private static function param(string $name, string $in, bool $required = false, array $schema = ['type' => 'string']): Parameter
    {
        return new Parameter($name, $in, $required, $schema, '');
    }

    /**
     * @param array<string, array<string, mixed>> $properties
     * @param list<string> $required
     */
    private static function body(array $properties, array $required = []): Body
    {
        return new Body('application/json', self::object($properties, $required), true);
    }

    /**
     * @param array<string, array<string, mixed>> $properties
     * @param list<string> $required
     * @return array<string, mixed>
     */
    private static function object(array $properties, array $required = []): array
    {
        return ['type' => 'object', 'properties' => $properties] + ($required !== [] ? ['required' => $required] : []);
    }

    /** @param array<string, mixed>|null $schema */
    private static function reply(?array $schema, string $description = 'OK'): Reply
    {
        return new Reply($description, $schema === null ? null : 'application/json', $schema);
    }

    /** @return array<string, mixed> */
    private static function recipe(Draft $draft): array
    {
        self::assertNotNull($draft->recipe);

        return $draft->recipe;
    }

    /**
     * A JSON request's body, decoded; a form's rows by name.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private static function json(array $request): array
    {
        return $request['body']['type'] === 'json' ? (array) json_decode($request['body']['json'], true) : array_column($request['body']['form'], 1, 0);
    }

    private static function finding(Draft $draft, string $part): ?Finding
    {
        foreach ($draft->findings as $finding) {
            if ($finding->part === $part) {
                return $finding;
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function parts(Draft $draft, string $state): array
    {
        return array_values(array_map(static fn(Finding $finding): string => $finding->part, array_filter($draft->findings, static fn(Finding $finding): bool => $finding->state === $state)));
    }
}
