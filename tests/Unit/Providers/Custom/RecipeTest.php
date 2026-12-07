<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Custom;

use App\Modules\Providers\Drivers\Custom\Answer;
use App\Modules\Providers\Drivers\Custom\Recipe\Absent;
use App\Modules\Providers\Drivers\Custom\Recipe\AnswerMatch;
use App\Modules\Providers\Drivers\Custom\Recipe\Auth;
use App\Modules\Providers\Drivers\Custom\Recipe\Problems;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Drivers\Custom\Recipe\RecipeRefused;
use App\Modules\Providers\Drivers\Custom\Recipe\Request;
use App\Modules\Providers\Drivers\Custom\RecipeField;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * «پنل سفارشی»'s recipe read strictly into its typed parts: a whole one (a Marzban-like API's) kept as one canonical form,
 * every kind of mistake refused at once, in the owner's words naming the request and field as the editor does, and how
 * an answer says what an error match names.
 */
final class RecipeTest extends TestCase
{
    public function testAWholeRecipeIsReadIntoItsParts(): void
    {
        $recipe = Recipe::parse(self::marzban());

        self::assertSame(Auth::LOGIN, $recipe->auth->mode);
        self::assertSame('access_token', $recipe->auth->tokenPath);
        self::assertSame('Bearer {{token}}', $recipe->auth->send?->value);
        self::assertSame(60, $recipe->auth->minutes);
        self::assertSame('a-zA-Z0-9_', $recipe->names->characters);
        self::assertSame(32, $recipe->names->max);
        self::assertSame(Absent::Zero, $recipe->values->unlimitedTraffic);
        self::assertSame(['create', 'get', 'update', 'delete', 'reset', 'list', 'rotate', 'create_on_hold'], array_keys($recipe->requests), 'the required first, then the optional ones in their order');
        self::assertTrue($recipe->requests['create']->uses('traffic_bytes'));
        self::assertSame(['offset', '0'], $recipe->requests['list']->query[0]);
        self::assertSame('subscription_url', $recipe->user->linkPath);
        self::assertSame(['active', 'on_hold'], $recipe->user->enabledOn);
        self::assertSame('users', $recipe->list?->items);
        self::assertSame([409], $recipe->errors->taken?->status);
        self::assertSame(['status' => [404], 'path' => 'detail', 'contains' => 'user not found'], $recipe->errors->notFound->toArray(), 'a 404 that says so: a route gone is no user gone');
    }

    public function testARecipeIsKeptInOneFormThatReadsBackTheSame(): void
    {
        $raw = self::marzban();
        // Parts not of the mode chosen, and a body's other kind, are not kept.
        $raw['auth']['token'] = ['in' => 'header', 'name' => 'X-Key', 'value' => '{{token}}'];
        $raw['requests']['get']['body']['json'] = '{"a": 1}';
        $raw['user']['link']['prefix'] = '';
        $kept = Recipe::parse($raw)->toArray();

        self::assertArrayNotHasKey('token', $kept['auth']);
        self::assertSame('', $kept['requests']['get']['body']['json']);
        self::assertSame(['path' => 'subscription_url'], $kept['user']['link'], 'an empty prefix is none');
        self::assertSame($kept, Recipe::parse($kept)->toArray(), 'read again, the same');
        self::assertSame(Recipe::parse($kept)->canonical(), Recipe::parse(json_decode((string) json_encode($kept), true))->canonical());
    }

    public function testAPlaceholderThereIsNotOrOneMisplacedIsRefusedNamingItsRequestAndField(): void
    {
        $raw = self::marzban();
        $raw['requests']['create']['path'] = '/api/user/{{nickname}}';
        $raw['requests']['get']['path'] = '/api/user/{{username}}/{{traffic_bytes}}';
        $raw['requests']['delete']['headers'] = [['X-Pass', '{{password}}']];
        $raw['requests']['create']['body']['json'] = '{"id": "{{id}}"}';

        $problems = self::refused($raw);
        self::assertContains('درخواست ساخت کاربر › مسیر: جای‌نمای ' . "\u{2068}{{nickname}}\u{2069}" . ' وجود ندارد.', $problems);
        self::assertContains('درخواست خواندن کاربر › مسیر: جای‌نمای ' . "\u{2068}{{traffic_bytes}}\u{2069}" . ' اینجا به کار نمی‌رود.', $problems);
        self::assertContains('درخواست حذف کاربر › هدرها › ' . "\u{2068}X-Pass\u{2069}" . ': جای‌نمای ' . "\u{2068}{{password}}\u{2069}" . ' اینجا به کار نمی‌رود.', $problems);
        self::assertContains('درخواست ساخت کاربر › بدنه درخواست › JSON: جای‌نمای ' . "\u{2068}{{id}}\u{2069}" . ' اینجا به کار نمی‌رود.', $problems, 'a create has no id yet');
        self::assertCount(4, $problems, 'every problem at once');
    }

    public function testARequestStartingAtTheFirstConnectionNeedsWhereItsTermIsReadBack(): void
    {
        $raw = self::marzban();
        unset($raw['user']['on_hold']);

        self::assertSame(['خواندن جواب › مدت در انتظار اولین اتصال: درخواست ساخت یا ویرایش با شروع از اولین اتصال هست، اما جای «مدت در انتظار اولین اتصال» در جواب (user.on_hold) داده نشده است.'], self::refused($raw), 'a waiting user would read as one that never ends');

        unset($raw['requests']['create_on_hold']);
        self::assertNull(Recipe::parse($raw)->user->onHold, 'without such a request it is not needed');
    }

    public function testAPathMayNotLeaveThePanelsAddress(): void
    {
        foreach (['https://evil.example/api' => 'باید با / شروع شود', '/api//user' => '//', '/api/../admin' => '..', '/api/%2e%2E/admin' => '..', '/api/.%2e' => '..', '/api/user?x=1' => '?', 'api/user' => 'باید با / شروع شود', '/api/a b' => 'فاصله'] as $path => $said) {
            $raw = self::marzban();
            $raw['requests']['get']['path'] = $path;
            $problems = self::refused($raw);
            self::assertCount(1, $problems, $path);
            self::assertStringStartsWith('درخواست خواندن کاربر › مسیر: ', $problems[0]);
            self::assertStringContainsString($said, $problems[0], $path);
        }
    }

    public function testAJsonBodyHoldsItsPlaceholdersInsideStringsAndNeverInAKey(): void
    {
        $raw = self::marzban();
        $raw['requests']['update']['body']['json'] = '{"data_limit": {{traffic_bytes}}}';
        self::assertStringContainsString('متن JSON درست نیست', self::refused($raw)[0]);

        $raw['requests']['update']['body']['json'] = '{"{{username}}": "x"}';
        self::assertStringContainsString('جای‌نما فقط در مقدارها', self::refused($raw)[0]);

        $raw['requests']['update']['body']['json'] = '{"a": "{{traffic_bytes}"}';
        self::assertStringContainsString('جای‌نما ناقص است', self::refused($raw)[0]);
    }

    public function testTheRequiredPartsMustBeThere(): void
    {
        $raw = self::marzban();
        unset($raw['requests']['delete'], $raw['user']['limit'], $raw['errors']['not_found']);
        $raw['version'] = 2;
        $raw['requests']['purge'] = $raw['requests']['get'];

        $problems = self::refused($raw);
        self::assertContains('دستورها: نسخه دستورها باید 1 باشد (version: 1).', $problems);
        self::assertContains('درخواست‌ها: درخواست «حذف کاربر» داده نشده است.', $problems);
        self::assertContains('درخواست‌ها: کلید ناشناخته ' . "«\u{2068}purge\u{2069}»" . '.', $problems);
        self::assertContains('خواندن جواب › حجم: جای حجم کاربر در جواب (limit) داده نشده است.', $problems);
        self::assertContains('خطاها: نحوه گفتن «کاربر پیدا نشد» در جواب خواندن کاربر (not_found) داده نشده است.', $problems);
    }

    public function testASignInSaysWhereItsTokenGoes(): void
    {
        $raw = self::marzban();
        unset($raw['auth']['login']['send']);
        self::assertContains('ورود به پنل › نام کاربری و رمز: «توکن کجا فرستاده شود» داده نشده است (send).', self::refused($raw));

        // A session of cookies needs none.
        $raw['auth']['login']['token_path'] = '';
        self::assertTrue(Recipe::parse($raw)->auth->cookies());

        $raw = self::marzban();
        $raw['auth'] = ['mode' => 'token', 'token' => ['in' => 'header', 'name' => 'Authorization', 'value' => 'Bearer']];
        self::assertSame(['ورود به پنل › توکن API › مقدار هدر: باید جای‌نمای {{token}} را داشته باشد (مثل Bearer {{token}}).'], self::refused($raw));

        // A query parameter is the token itself.
        $raw['auth']['token'] = ['in' => 'query', 'name' => 'api_key', 'value' => ''];
        self::assertSame(Auth::TOKEN, Recipe::parse($raw)->auth->mode);
    }

    public function testATokensNameIsLettersDigitsAndDotsAndAQueryTokenIsTheTokenItself(): void
    {
        $raw = self::marzban();
        $raw['auth'] = ['mode' => 'token', 'token' => ['in' => 'header', 'name' => 'X[1]', 'value' => '{{token}}']];
        self::assertSame(['ورود به پنل › توکن API › نام هدر: فقط حروف انگلیسی، رقم و - _ . است.'], self::refused($raw), 'a name the HTTP client would refuse mid-request');

        $raw['auth'] = ['mode' => 'token', 'token' => ['in' => 'query', 'name' => 'api.key_1', 'value' => str_repeat("x\x01", 1500)]];
        $kept = Recipe::parse($raw)->toArray();
        self::assertSame(['in' => 'query', 'name' => 'api.key_1', 'value' => '{{token}}'], $kept['auth']['token'], 'a value never sent is never kept');
    }

    public function testAnIdUsedMustBeReadByGet(): void
    {
        $raw = self::marzban();
        $raw['requests']['delete']['path'] = '/api/user/{{id}}';
        self::assertSame(['درخواست حذف کاربر: جای‌نمای ' . "\u{2068}{{id}}\u{2069}" . ' به کار رفته، اما جای «شناسه کاربر» در جواب (user.id) داده نشده است.'], self::refused($raw));

        // An escaped placeholder of a JSON body is the same placeholder once the body is read.
        $raw = self::marzban();
        $brace = '\\' . 'u007b';
        $raw['requests']['delete']['body'] = ['type' => 'json', 'json' => '{"id": "' . $brace . $brace . 'id}}"}', 'form' => []];
        self::assertTrue(Recipe::parse(['user' => ['id' => 'id'] + $raw['user']] + $raw)->requests['delete']->uses('id'));
        self::assertCount(1, self::refused($raw), 'its id must be read by get, as a plain one');

        $raw['user']['id'] = 'id';
        self::assertSame('id', Recipe::parse($raw)->user->id);
    }

    public function testAListOrConfigsRequestSaysWhereItsAnswerIs(): void
    {
        $raw = self::marzban();
        unset($raw['list']);
        $raw['requests']['configs'] = $raw['requests']['get'];
        $problems = self::refused($raw);
        self::assertContains('خواندن جواب › جای کاربرها: درخواست لیست کاربرها هست، اما جای کاربرها در جواب آن (list.items) داده نشده است.', $problems);
        self::assertContains('خواندن جواب › جای کانفیگ‌ها در جواب: درخواست خواندن کانفیگ‌ها هست، اما جای کانفیگ‌ها در جواب آن (configs_answer) داده نشده است.', $problems);

        // A list part without its request is not kept.
        $raw = self::marzban();
        unset($raw['requests']['list']);
        self::assertArrayNotHasKey('list', Recipe::parse($raw)->toArray());
    }

    public function testHeadersAndValuesAreHeldToTheirShape(): void
    {
        $raw = self::marzban();
        $raw['requests']['get']['headers'] = [['Host', 'evil.example'], ['Bad Name', 'x']];
        $raw['user']['limit']['unit'] = 'tb';
        $raw['user']['enabled']['on'] = [];
        $raw['names']['max'] = 2;

        $problems = self::refused($raw);
        self::assertContains('درخواست خواندن کاربر › هدرها: هدر ' . "\u{2068}Host\u{2069}" . ' را فروشگاه خودش می‌فرستد.', $problems);
        self::assertContains('درخواست خواندن کاربر › هدرها، ردیف 2، نام: نام هدر فقط حروف انگلیسی، رقم و - است.', $problems);
        self::assertContains('خواندن جواب › حجم › واحد: باید یکی از این‌ها باشد: bytes، kb، mb، gb.', $problems);
        self::assertContains('خواندن جواب › روشن بودن › مقدارهای روشن: فهرست مقدارهایی که یعنی کاربر روشن است را بدهید (مثل ["active"])، حداکثر 20 تا.', $problems);
        self::assertContains('نام کاربرها: «بلندترین نام» نباید از «کوتاه‌ترین نام» کمتر باشد.', $problems);
    }

    public function testANamesShortestIsNoLongerThanABuyerCanType(): void
    {
        $raw = self::marzban();
        $raw['names'] = ['min' => 33, 'max' => 64, 'chars' => 'a-z0-9_', 'lowercase' => true];
        self::assertSame(['نام کاربرها › کوتاه‌ترین نام (حرف): باید عدد صحیح بین 1 و 32 باشد.'], self::refused($raw), 'no name a buyer types would fit');

        $raw['names']['min'] = Recipe::NAME_MIN_MOST;
        self::assertSame(32, Recipe::parse($raw)->names->min);
    }

    public function testARequestThatOnlyReadsIsAGetOrAPost(): void
    {
        foreach (['get' => 'DELETE', 'list' => 'PUT', 'test' => 'PATCH'] as $key => $method) {
            $raw = self::marzban();
            $raw['requests'][$key] = ['method' => $method] + ($raw['requests'][$key] ?? $raw['requests']['list']);
            self::assertSame(['درخواست ' . Request::LABELS[$key] . ' › متد: این درخواست فقط می‌خواند: متدش GET یا POST است، نه PUT، PATCH یا DELETE.'], self::refused($raw), "{$key} {$method}: a try or «تست اتصال» would change the panel");
        }
        $raw = self::marzban();
        $raw['requests']['configs'] = ['method' => 'DELETE'] + $raw['requests']['get'];
        $raw['configs_answer'] = ['path' => 'links', 'format' => 'json'];
        self::assertContains('درخواست خواندن کانفیگ‌ها › متد: این درخواست فقط می‌خواند: متدش GET یا POST است، نه PUT، PATCH یا DELETE.', self::refused($raw));

        // A read may be a POST (a search); the writes and the sign-in take any method.
        $raw = self::marzban();
        $raw['requests']['get']['method'] = 'POST';
        $raw['requests']['reset']['method'] = 'DELETE';
        $raw['auth']['login']['request']['method'] = 'PUT';
        self::assertSame('POST', Recipe::parse($raw)->requests['get']->method);
    }

    public function testRefusalsNameTheFieldsAsTheEditorDoes(): void
    {
        $raw = self::marzban();
        $raw['auth']['mode'] = 'oauth';
        $raw['names']['chars'] = 'any';
        $raw['values']['unlimited_traffic'] = 'none';
        $raw['values']['never_expires'] = 'none';
        $raw['requests']['get']['method'] = 'HEAD';
        $raw['requests']['get']['query'] = [['x{{username}}', '1']];

        self::assertSame([
            'ورود به پنل › راه ورود: باید یکی از این‌ها باشد: none، token، login.',
            'نام کاربرها › حرف‌های مجاز: باید یکی از این‌ها باشد: a-z0-9_، a-zA-Z0-9_، a-zA-Z0-9_-، a-zA-Z0-9_.-.',
            'مقدارها › حجم نامحدود فرستاده شود به شکل: باید یکی از این‌ها باشد: zero، null، omit.',
            'مقدارها › بدون تاریخ پایان فرستاده شود به شکل: باید یکی از این‌ها باشد: zero، null، omit.',
            'درخواست خواندن کاربر › متد: باید یکی از این‌ها باشد: GET، POST، PUT، PATCH، DELETE.',
            'درخواست خواندن کاربر › پارامترهای query › ' . "\u{2068}x{{username}}\u{2069}" . ': نام جای‌نما ندارد؛ جای‌نما فقط در مقدار به کار می‌رود.',
        ], self::refused($raw));

        $raw = self::marzban();
        $raw['requests']['update']['ok'] = ['path' => 'success'];
        $raw['user']['many'] = 'yes';
        $raw['user']['name'] = '';
        $raw['user']['ip_limit'] = ['path' => 'a..b'];
        $raw['user']['link']['prefix'] = 'sub.example';
        self::assertSame([
            'درخواست ویرایش کاربر › آزمون موفقیت: «برابر با» داده نشده است (equals).',
            'خواندن جواب › در این جا لیستی از کاربرهاست: باید true یا false باشد.',
            'خواندن جواب › نام کاربر: مسیر در جواب داده نشده است.',
            'خواندن جواب › لینک اشتراک › پیشوند لینک نسبی: باید آدرس کامل باشد (مثل https://sub.example.com).',
            'خواندن جواب › تعداد کاربر هم‌زمان › مسیر: مسیر ' . "«\u{2068}a..b\u{2069}»" . ' درست نیست: بخش‌ها با یک نقطه از هم جدا می‌شوند (مثل data.user.name).',
        ], self::refused($raw));

        $raw = self::marzban();
        $raw['errors']['taken'] = ['status' => [99]];
        $raw['errors']['message'] = 'a..b';
        self::assertSame([
            'خطاها › نام تکراری است › کدهای وضعیت: هر کد وضعیت عددی بین 100 و 599 است.',
            'خطاها › نام تکراری است: کدهای وضعیت یا متنی را که جواب باید داشته باشد بدهید.',
            'خطاها › جای متن خطای پنل: مسیر ' . "«\u{2068}a..b\u{2069}»" . ' درست نیست: بخش‌ها با یک نقطه از هم جدا می‌شوند (مثل data.user.name).',
        ], self::refused($raw));

        $raw = self::marzban();
        $raw['auth']['login']['token_path'] = 'a..b';
        self::assertSame(['ورود به پنل › نام کاربری و رمز › جای توکن در جواب: مسیر ' . "«\u{2068}a..b\u{2069}»" . ' درست نیست: بخش‌ها با یک نقطه از هم جدا می‌شوند (مثل data.user.name).'], self::refused($raw));
    }

    public function testAMatchNeedsAStatusOrWordsAtAPath(): void
    {
        $raw = self::marzban();
        $raw['errors']['not_found'] = ['path' => 'detail'];
        self::assertContains('خطاها › کاربر پیدا نشد › که این متن را دارد: متنی که جواب در این مسیر باید داشته باشد را بدهید.', self::refused($raw));

        $raw['errors']['not_found'] = [];
        self::assertContains('خطاها › کاربر پیدا نشد: کدهای وضعیت یا متنی را که جواب باید داشته باشد بدهید.', self::refused($raw));

        // A path without words beside a status is left out.
        $raw['errors']['not_found'] = ['status' => [404], 'path' => '', 'contains' => ''];
        self::assertSame(['status' => [404]], Recipe::parse($raw)->toArray()['errors']['not_found']);

        // Words without a path are looked for in the whole answer — with a status beside them too.
        $raw['errors']['not_found'] = ['contains' => 'no such user'];
        self::assertSame(['path' => '', 'contains' => 'no such user'], Recipe::parse($raw)->toArray()['errors']['not_found']);
        $raw['errors']['not_found'] = ['status' => [404], 'contains' => 'no such user'];
        self::assertSame(['status' => [404], 'path' => '', 'contains' => 'no such user'], Recipe::parse($raw)->toArray()['errors']['not_found']);
    }

    public function testAMatchGivenBothNeedsBoth(): void
    {
        $match = self::match(['status' => [404], 'path' => 'detail', 'contains' => 'not found']);

        self::assertTrue($match->matches(self::answer(404, '{"detail": "User not found"}')), 'both hold, any case');
        self::assertFalse($match->matches(self::answer(404, '{"detail": "Could not validate credentials"}')), 'a 404 that says something else');
        self::assertFalse($match->matches(self::answer(200, '{"success": false, "detail": "user not found"}')), 'the words without the status');

        $whole = self::match(['status' => [400], 'contains' => 'no such user']);
        self::assertTrue($whole->matches(self::answer(400, 'Error: No such user')), 'the whole text of an answer that is no JSON');
        self::assertFalse($whole->matches(self::answer(500, 'Error: No such user')));
    }

    public function testAWebPageIsNeverThePanelsWord(): void
    {
        $nginx = "<html>\r\n<head><title>404 Not Found</title></head>\r\n<body>\r\n<center><h1>404 Not Found</h1></center>\r\n<hr><center>nginx</center>\r\n</body>\r\n</html>\r\n";
        $status = self::match(['status' => [404]]);

        self::assertFalse($status->matches(self::answer(404, $nginx, ['Content-Type' => 'text/html'])), 'a web server\'s page: the API is not there, no user is gone');
        self::assertFalse($status->matches(self::answer(404, "\xEF\xBB\xBF \n<!DOCTYPE html><html><body>Not Found</body></html>")), 'a page after a byte-order mark and blanks');
        self::assertFalse(self::match(['status' => [404], 'path' => '', 'contains' => 'not found'])->matches(self::answer(404, $nginx)), 'nor its words read whole');
        self::assertFalse(self::match(['contains' => 'not found'])->matches(self::answer(200, $nginx)));

        self::assertTrue($status->matches(self::answer(404, '{"detail": "Not Found"}', ['Content-Type' => 'text/html'])), 'JSON is the panel\'s word, whatever type it is sent as');
        self::assertTrue($status->matches(self::answer(404, '')), 'an empty answer');
        self::assertTrue($status->matches(self::answer(404, 'Not Found', ['Content-Type' => 'text/plain'])), 'a plain text');
    }

    public function testWholeNumbersKeepTheirFingerprintOnceKept(): void
    {
        $raw = self::marzban();
        $raw['user']['enabled']['on'] = [1.0, 'active'];
        $raw['requests']['update']['ok'] = ['path' => 'code', 'equals' => 2.0];
        $recipe = Recipe::parse($raw);

        // The server's meta is kept as JSON by the model's array cast: plain json_encode, json_decode.
        $kept = json_decode((string) json_encode($recipe->toArray()), true);
        self::assertSame($recipe->canonical(), Recipe::parse($kept)->canonical(), 'a pass of what was saved still holds');
    }

    public function testTheCredentialsASignInNeedsAreOneRule(): void
    {
        $token = Recipe::parse(['auth' => ['mode' => 'token', 'token' => ['in' => 'header', 'name' => 'X-Key', 'value' => '{{token}}']]] + self::marzban())->auth;
        $login = Recipe::parse(self::marzban())->auth;

        self::assertSame(RecipeField::NO_TOKEN, RecipeField::unsigned($token, '', 'admin', 'pass'));
        self::assertNull(RecipeField::unsigned($token, 'tok', null, null));
        self::assertSame(RecipeField::NO_LOGIN, RecipeField::unsigned($login, 'tok', 'admin', null));
        self::assertNull(RecipeField::unsigned($login, null, 'admin', 'pass'));
        self::assertNull(RecipeField::unsigned(null, null, null, null), 'no recipe, nothing to sign in with');

        $field = new RecipeField('recipe', 'meta.recipe');
        self::assertSame(RecipeField::NO_LOGIN, $field->conflict(['recipe' => self::marzban(), 'username' => 'admin', 'password' => '']));
        self::assertNull($field->conflict(['recipe' => self::marzban(), 'username' => 'admin', 'password' => 'pass']));
    }

    public function testTheMessageSaysTheFirstProblemsAndCountsTheRest(): void
    {
        $refused = new RecipeRefused(array_map(static fn(int $i): string => "مشکل {$i}", range(1, 9)));

        self::assertSame("مشکل 1\nمشکل 2\nمشکل 3\nمشکل 4\nمشکل 5\nمشکل 6\nو 3 مورد دیگر.", $refused->getMessage());
        self::assertNull(Recipe::tryParse('not a recipe'));
    }

    /** @return array<string, mixed> The Marzban-like recipe of the fixtures */
    public static function marzban(): array
    {
        $recipe = json_decode((string) file_get_contents(__DIR__ . '/../../../Fixtures/custom-panel-marzban.json'), true);
        self::assertIsArray($recipe);

        /** @var array<string, mixed> $recipe */
        return $recipe;
    }

    /** @param array<string, mixed> $raw */
    private static function match(array $raw): AnswerMatch
    {
        $problems = new Problems();
        $match = AnswerMatch::read($raw, 'm', $problems);
        self::assertSame([], $problems->all());
        self::assertNotNull($match);

        return $match;
    }

    /** @param array<string, string> $headers */
    private static function answer(int $status, string $body, array $headers = []): Answer
    {
        return Answer::of(new Response($status, $headers, $body));
    }

    /**
     * The problems the check finds in `$raw`.
     *
     * @return list<string>
     */
    private static function refused(mixed $raw): array
    {
        try {
            Recipe::parse($raw);
        } catch (RecipeRefused $refused) {
            return explode("\n", $refused->getMessage());
        }

        self::fail('the recipe was taken');
    }
}
