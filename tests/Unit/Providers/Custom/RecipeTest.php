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
use App\Modules\Providers\Drivers\Custom\Recipe\SecretRule;
use App\Modules\Providers\Drivers\Custom\RecipeField;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * «پنل سفارشی»'s recipe read strictly into its typed parts: a whole one (a Marzban-like API's) kept as one canonical form,
 * and a package panel's (a reseller's that sells fixed packages), every kind of mistake refused at once, in the owner's
 * words naming the request and field as the editor does, and how an answer says what an error match names.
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
        foreach (['https://evil.example/api' => 'باید با / شروع شود', '/api//user' => '//', '/api/../admin' => '..', '/api/%2e%2E/admin' => '..', '/api/.%2e' => '..', '/api/a%2F..%2Fadmin' => '..', '/api/..\\admin' => '..', '/api/user?x=1' => '?', 'api/user' => 'باید با / شروع شود', '/api/a b' => 'فاصله'] as $path => $said) {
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
        self::assertContains('خواندن جواب › حجم › واحد: ' . self::oneOf('bytes', 'kb', 'mb', 'gb'), $problems);
        self::assertContains('خواندن جواب › روشن بودن › مقدارهای روشن: مقدارهایی را که یعنی کاربر روشن است فهرست کنید (مثل ["active"])، حداکثر 20 تا.', $problems);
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
            'ورود به پنل › راه ورود: ' . self::oneOf('none', 'token', 'login', 'basic'),
            'نام کاربرها › حرف‌های مجاز: ' . self::oneOf('a-z0-9_', 'a-zA-Z0-9_', 'a-zA-Z0-9_-', 'a-zA-Z0-9_.-'),
            'مقدارها › حجم نامحدود فرستاده شود به شکل: ' . self::oneOf('zero', 'null', 'omit'),
            'مقدارها › بدون تاریخ پایان فرستاده شود به شکل: ' . self::oneOf('zero', 'null', 'omit'),
            'درخواست خواندن کاربر › متد: ' . self::oneOf('GET', 'POST', 'PUT', 'PATCH', 'DELETE'),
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

    public function testAPackagePanelsRecipeIsReadIntoItsParts(): void
    {
        $recipe = Recipe::parse(self::packagePanel());

        self::assertTrue($recipe->sellsPackages());
        self::assertSame(Auth::TOKEN, $recipe->auth->mode);
        self::assertSame(['create', 'get', 'update', 'delete', 'enable', 'disable', 'list', 'packages', 'renew', 'add_days', 'balance'], array_keys($recipe->requests), 'one order whatever the kind');
        self::assertSame('multipart', $recipe->requests['create']->body);
        self::assertSame([['password', '{{secret}}'], ['plan_id', '{{package}}'], ['name', '{{username}}']], $recipe->requests['create']->form);
        self::assertTrue($recipe->requests['create']->uses('package') && $recipe->requests['create']->uses('secret'), 'a multipart form\'s placeholders are its rows\'');
        self::assertSame('ویرایش مشخصات', $recipe->requests['update']->label(), 'a package panel\'s update is its details alone');
        self::assertTrue($recipe->requests['list']->paged());
        self::assertFalse($recipe->requests['packages']->paged());
        self::assertSame(100, $recipe->list?->pageSize);
        self::assertSame('total_clients', $recipe->list->total);
        self::assertSame(['GET', '/clients', [['name', '{{username}}'], ['recordPerPage', '100']]], [$recipe->requests['get']->method, $recipe->requests['get']->path, $recipe->requests['get']->query]);
        self::assertSame(['clients.data', true, 'name', 'id'], [$recipe->user->root, $recipe->user->many, $recipe->user->name, $recipe->user->id], 'the shop\'s name found in a list by its name');
        self::assertSame(['active_plan.used_traffic', 'gb', 'active_plan.traffic_amount', 'gb', 'expire_date', 'iso'], [$recipe->user->used?->path, $recipe->user->used?->unit, $recipe->user->limit->path, $recipe->user->limit->unit, $recipe->user->expire->path, $recipe->user->expire->unit]);
        self::assertSame(['is_active', [true], 'subscription_link'], [$recipe->user->enabledPath, $recipe->user->enabledOn, $recipe->user->linkPath]);
        self::assertSame(['id', 'package'], $recipe->requests['renew']->placeholders());
        self::assertSame(['id', 'second_id', 'add_days'], $recipe->requests['add_days']->placeholders());

        $packages = $recipe->packages;
        self::assertNotNull($packages);
        self::assertSame(['plans', 'id', 'title', 'traffic_amount', 'gb', ['Unlimited'], 'full_period_days', 'count_of_devices', 'sell_price', null], [$packages->items, $packages->key, $packages->title, $packages->traffic->path, $packages->traffic->unit, $packages->unlimited, $packages->days, $packages->devices, $packages->price, $packages->pageSize]);
        self::assertSame([8, 'a-z0-9'], [$recipe->secret?->length, $recipe->secret?->chars]);
        self::assertSame('available_credit', $recipe->balance?->available);
        self::assertTrue($recipe->balance->blocked?->holds(['is_blocked_by_unpaid_invoice' => true]));
        self::assertFalse($recipe->balance->blocked->holds(['is_blocked_by_unpaid_invoice' => false]));
        self::assertSame('active_plan.id', $recipe->user->secondId);
        self::assertTrue($recipe->user->ended?->holds(['is_expired' => 'true']), 'true and "true" the same');
        self::assertFalse($recipe->user->ended->holds([]), 'a value not there is no yes');
        self::assertSame(['username', 'password'], [$recipe->user->credentials?->username, $recipe->user->credentials?->password]);
        self::assertSame([403], $recipe->errors->noCredit?->status);

        self::assertEquals($recipe, Recipe::parse($recipe->toArray()), 'read again, the same');
        self::assertSame($recipe->canonical(), Recipe::parse(json_decode($recipe->canonical(), true))->canonical());
    }

    public function testAPackagePanelsRecipeHasItsCatalogueRenewalAndSwitchButNeedNotUpdate(): void
    {
        $raw = self::packagePanel();
        unset($raw['requests']['packages'], $raw['requests']['renew'], $raw['requests']['enable'], $raw['requests']['disable'], $raw['requests']['update']);

        self::assertSame([
            'درخواست‌ها: درخواست «روشن کردن کاربر» داده نشده است؛ دستورهای پنل پکیجی آن را لازم دارند.',
            'درخواست‌ها: درخواست «خاموش کردن کاربر» داده نشده است؛ دستورهای پنل پکیجی آن را لازم دارند.',
            'درخواست‌ها: درخواست «خواندن پکیج‌ها» داده نشده است؛ دستورهای پنل پکیجی آن را لازم دارند.',
            'درخواست‌ها: درخواست «تمدید با پکیج» داده نشده است؛ دستورهای پنل پکیجی آن را لازم دارند.',
        ], self::refused($raw), 'its update is not among them');

        $raw = self::packagePanel();
        unset($raw['requests']['update'], $raw['requests']['add_days'], $raw['requests']['balance']);
        self::assertNull(Recipe::parse($raw)->request('update'));
    }

    public function testAPackagePanelsCreateAndUpdateSayNothingOfTerms(): void
    {
        $raw = self::packagePanel();
        $raw['requests']['create']['body']['form'][] = ['traffic', '{{traffic_gb}}'];
        $raw['requests']['update']['body']['json'] = '{"id": "{{id}}", "expire": "{{expire_unix}}", "on": "{{enabled}}", "status": "{{status}}", "plan": "{{second_id}}"}';

        self::assertSame([
            'درخواست ساخت کاربر › بدنه درخواست › فیلدهای فرم › ' . self::latin('traffic') . ': جای‌نمای ' . self::latin('{{traffic_gb}}') . ' در دستورهای پنل پکیجی به کار نمی‌رود: حجم، زمان و تعداد کاربر را پکیج تعیین می‌کند.',
            'درخواست ویرایش مشخصات › بدنه درخواست › JSON: جای‌نمای ' . self::latin('{{expire_unix}}') . ' در دستورهای پنل پکیجی به کار نمی‌رود: حجم، زمان و تعداد کاربر را پکیج تعیین می‌کند.',
        ], self::refused($raw), 'the switch and the details stay');
    }

    public function testAPackagePanelsRecipeHasNoResetNorTermFromTheFirstConnection(): void
    {
        $raw = self::packagePanel();
        $raw['requests']['reset'] = $raw['requests']['delete'];
        $raw['requests']['create_on_hold'] = $raw['requests']['create'];
        $raw['requests']['update_on_hold'] = $raw['requests']['update'];

        self::assertSame([
            'درخواست صفر کردن مصرف: در دستورهای پنل پکیجی به کار نمی‌رود: حجم و زمان کاربر را پکیج تعیین می‌کند.',
            'درخواست ساخت کاربر با شروع از اولین اتصال: در دستورهای پنل پکیجی به کار نمی‌رود: حجم و زمان کاربر را پکیج تعیین می‌کند.',
            'درخواست ویرایش کاربر با شروع از اولین اتصال: در دستورهای پنل پکیجی به کار نمی‌رود: حجم و زمان کاربر را پکیج تعیین می‌کند.',
        ], self::refused($raw));
    }

    public function testATermsPanelsRecipeHasNoCatalogueRenewalNorDaysAdded(): void
    {
        $raw = self::marzban();
        foreach (['packages', 'renew', 'add_days'] as $key) {
            $raw['requests'][$key] = self::packagePanel()['requests'][$key];
        }

        self::assertSame([
            'درخواست خواندن پکیج‌ها: فقط در دستورهای پنل پکیجی به کار می‌رود؛ جای پکیج‌ها در جواب (packages) داده نشده است.',
            'درخواست تمدید با پکیج: فقط در دستورهای پنل پکیجی به کار می‌رود؛ جای پکیج‌ها در جواب (packages) داده نشده است.',
            'درخواست افزودن روز: فقط در دستورهای پنل پکیجی به کار می‌رود؛ جای پکیج‌ها در جواب (packages) داده نشده است.',
        ], self::refused($raw));
    }

    public function testAPackagePanelsCreateAndRenewalSayThePackage(): void
    {
        $raw = self::packagePanel();
        $raw['requests']['create']['body']['form'] = [['password', '{{secret}}'], ['name', '{{username}}']];
        $raw['requests']['renew']['body']['json'] = '{"id": "{{id}}"}';

        self::assertSame([
            'درخواست ساخت کاربر: جای‌نمای ' . self::latin('{{package}}') . ' به کار نرفته؛ پنل باید بداند کاربر روی کدام پکیج ساخته شود.',
            'درخواست تمدید با پکیج: جای‌نمای ' . self::latin('{{package}}') . ' به کار نرفته؛ پنل باید بداند کدام پکیج دوباره خریده شود.',
        ], self::refused($raw));
    }

    public function testTheNewPlaceholdersAreRefusedWhereTheyAreNotAllowed(): void
    {
        $raw = self::packagePanel();
        $raw['requests']['get']['query'][] = ['plan', '{{second_id}}'];
        $raw['requests']['update']['body']['json'] = '{"id": "{{id}}", "password": "{{secret}}"}';
        $raw['requests']['delete']['path'] = '/clients/delete/{{page}}';
        $raw['requests']['enable']['body']['json'] = '{"id": "{{id}}", "is_active": true, "plan": "{{package}}"}';
        $raw['requests']['renew']['body']['json'] = '{"id": "{{id}}", "plan_id": "{{package}}", "days": "{{add_days}}"}';

        self::assertSame([
            'درخواست خواندن کاربر › پارامترهای query › ' . self::latin('plan') . ': جای‌نمای ' . self::latin('{{second_id}}') . ' اینجا به کار نمی‌رود.',
            'درخواست ویرایش مشخصات › بدنه درخواست › JSON: جای‌نمای ' . self::latin('{{secret}}') . ' اینجا به کار نمی‌رود.',
            'درخواست حذف کاربر › مسیر: جای‌نمای ' . self::latin('{{page}}') . ' اینجا به کار نمی‌رود.',
            'درخواست روشن کردن کاربر › بدنه درخواست › JSON: جای‌نمای ' . self::latin('{{package}}') . ' اینجا به کار نمی‌رود.',
            'درخواست تمدید با پکیج › بدنه درخواست › JSON: جای‌نمای ' . self::latin('{{add_days}}') . ' اینجا به کار نمی‌رود.',
        ], self::refused($raw));

        $raw = self::marzban();
        $raw['requests']['create']['body']['json'] = '{"username": "{{username}}", "plan": "{{package}}"}';
        self::assertSame(['درخواست ساخت کاربر › بدنه درخواست › JSON: جای‌نمای ' . self::latin('{{package}}') . ' اینجا به کار نمی‌رود.'], self::refused($raw), 'a terms panel has no package');
    }

    public function testASecondIdOrASecretUsedMustBeGiven(): void
    {
        $raw = self::packagePanel();
        unset($raw['user']['second_id']);
        self::assertSame(['درخواست افزودن روز: جای‌نمای ' . self::latin('{{second_id}}') . ' به کار رفته، اما جای «شناسه دوم» در جواب (user.second_id) داده نشده است.'], self::refused($raw), 'a request holding it could never be sent');

        $raw = self::packagePanel();
        unset($raw['secret']);
        self::assertSame(['درخواست ساخت کاربر: جای‌نمای ' . self::latin('{{secret}}') . ' به کار رفته، اما «رمز کاربرها» (secret) داده نشده است.'], self::refused($raw));

        // A terms panel may hand over the secret it sends too, and say what a second id is.
        $raw = self::marzban();
        $raw['secret'] = ['length' => 12, 'chars' => 'a-zA-Z0-9'];
        $raw['requests']['create']['body']['json'] = '{"username": "{{username}}", "password": "{{secret}}"}';
        $raw['requests']['rotate']['body'] = ['type' => 'json', 'json' => '{"password": "{{secret}}", "sub": "{{second_id}}"}', 'form' => []];
        $raw['user']['second_id'] = 'sub_id';
        $raw['user']['credentials'] = [];
        $recipe = Recipe::parse($raw);
        self::assertFalse($recipe->sellsPackages());
        self::assertSame(['username' => '', 'password' => ''], $recipe->toArray()['user']['credentials'], 'blank: the shop\'s name and the secret it sent');
    }

    public function testASecretIsOfItsRule(): void
    {
        foreach ([['a-z0-9', 8, '/^[a-z0-9]{8}\z/'], ['0-9', 4, '/^\d{4}\z/'], ['a-zA-Z0-9', 64, '/^[a-zA-Z0-9]{64}\z/']] as [$chars, $length, $pattern]) {
            self::assertMatchesRegularExpression($pattern, (new SecretRule($length, $chars))->generate());
        }
        self::assertNotSame((new SecretRule(16, 'a-z0-9'))->generate(), (new SecretRule(16, 'a-z0-9'))->generate(), 'a new one every time');

        $raw = self::packagePanel();
        $raw['secret'] = ['length' => 3, 'chars' => 'a-z'];
        self::assertSame([
            'رمز کاربرها › طول رمز (حرف): باید عدد صحیح بین 4 و 64 باشد.',
            'رمز کاربرها › حرف‌های مجاز: ' . self::oneOf('0-9', 'a-z0-9', 'a-zA-Z0-9'),
        ], self::refused($raw));
    }

    public function testAPagedListOrCatalogueNeedsItsPageSize(): void
    {
        $raw = self::packagePanel();
        unset($raw['list']['page_size']);
        self::assertSame(['درخواست لیست کاربرها: جای‌نمای ' . self::latin('{{page}}') . '، ' . self::latin('{{page_size}}') . ' به کار رفته، اما «کاربرهای هر صفحه» (list.page_size) داده نشده است.'], self::refused($raw));

        $raw = self::packagePanel();
        $raw['requests']['packages']['query'] = [['offset', '{{offset}}']];
        self::assertSame(['درخواست خواندن پکیج‌ها: جای‌نمای ' . self::latin('{{offset}}') . ' به کار رفته، اما «پکیج‌های هر صفحه» (packages.page_size) داده نشده است.'], self::refused($raw));
        $raw['packages']['page_size'] = 50;
        self::assertSame(50, Recipe::parse($raw)->packages?->pageSize);
        self::assertTrue(Recipe::parse($raw)->requests['packages']->paged());

        $raw = self::packagePanel();
        $raw['list']['page_size'] = 501;
        self::assertSame(['خواندن جواب › کاربرهای هر صفحه: باید عدد صحیح بین 1 و 500 باشد.'], self::refused($raw));

        $raw = self::packagePanel();
        $raw['requests']['list']['query'] = [['recordPerPage', '{{page_size}}']];
        self::assertSame(['درخواست لیست کاربرها: جای‌نمای ' . self::latin('{{page_size}}') . ' فقط همراه ' . self::latin('{{page}}') . ' یا ' . self::latin('{{offset}}') . ' به کار می‌رود.'], self::refused($raw), 'a list is paged or asked once');
    }

    public function testAPageSizeWithoutAPagingPlaceholderIsNotKept(): void
    {
        $raw = self::packagePanel();
        $raw['packages']['page_size'] = 50;
        $raw['requests']['list']['query'] = [['recordPerPage', '100']];
        $recipe = Recipe::parse($raw);

        self::assertNull($recipe->packages?->pageSize);
        self::assertNull($recipe->list?->pageSize);
        self::assertSame(['items' => 'clients.data', 'total' => 'total_clients'], $recipe->toArray()['list']);
        self::assertArrayNotHasKey('page_size', $recipe->toArray()['packages']);
    }

    public function testThePanelsCreditIsReadWhereItsRequestIs(): void
    {
        $raw = self::packagePanel();
        unset($raw['balance']);
        self::assertSame(['خواندن جواب › اعتبار پنل: درخواست اعتبار پنل هست، اما جای اعتبار در جواب آن (balance) داده نشده است.'], self::refused($raw));

        $raw['balance'] = [];
        self::assertSame(['خواندن جواب › اعتبار پنل: «اعتبار مانده» یا «مسدود بودن» را بدهید؛ یکی از این دو لازم است.'], self::refused($raw));

        $raw['balance'] = ['blocked' => ['path' => 'blocked', 'values' => []]];
        self::assertSame(['خواندن جواب › اعتبار پنل › مسدود بودن › مقدارهای مسدود: فهرست مقدارها را بدهید (مثل [true])، حداکثر 20 تا.'], self::refused($raw));

        $raw['balance'] = ['blocked' => ['path' => 'blocked', 'values' => [1]]];
        self::assertNull(Recipe::parse($raw)->balance?->available, 'one of the two is enough');

        // A credit part without its request is not kept, as a list part.
        unset($raw['requests']['balance']);
        self::assertArrayNotHasKey('balance', Recipe::parse($raw)->toArray());

        $raw = self::packagePanel();
        $raw['requests']['balance']['method'] = 'DELETE';
        $raw['requests']['packages']['method'] = 'PUT';
        self::assertSame([
            'درخواست خواندن پکیج‌ها › متد: این درخواست فقط می‌خواند: متدش GET یا POST است، نه PUT، PATCH یا DELETE.',
            'درخواست اعتبار پنل › متد: این درخواست فقط می‌خواند: متدش GET یا POST است، نه PUT، PATCH یا DELETE.',
        ], self::refused($raw));
    }

    public function testThePackagesPartIsHeldToItsShape(): void
    {
        $raw = self::packagePanel();
        $raw['packages'] = ['items' => 'plans', 'unlimited' => 'Unlimited'];
        self::assertSame([
            'خواندن جواب › پکیج‌ها › شناسه پکیج: مسیر در جواب داده نشده است.',
            'خواندن جواب › پکیج‌ها › نام پکیج: مسیر در جواب داده نشده است.',
            'خواندن جواب › پکیج‌ها › حجم پکیج: جای حجم پکیج در جواب (packages.traffic) داده نشده است.',
            'خواندن جواب › پکیج‌ها › مقدارهای حجم نامحدود: باید فهرستی از متن‌ها باشد (مثل ["Unlimited"])، حداکثر 20 تا.',
            'خواندن جواب › پکیج‌ها › روزهای پکیج: مسیر در جواب داده نشده است.',
        ], self::refused($raw));

        $raw['packages'] = 'plans';
        self::assertSame(['خواندن جواب › پکیج‌ها: باید یک شیء JSON باشد.'], self::refused($raw), 'still a package panel\'s: its requests are not refused for it');

        $raw = self::packagePanel();
        $raw['packages']['traffic']['unit'] = 'tb';
        self::assertSame(['خواندن جواب › پکیج‌ها › حجم پکیج › واحد: ' . self::oneOf('bytes', 'kb', 'mb', 'gb')], self::refused($raw));

        $raw = self::packagePanel();
        $raw['packages']['unlimited'] = [' Unlimited ', 'Unlimited'];
        self::assertSame(['Unlimited'], Recipe::parse($raw)->packages?->unlimited, 'a blank around a word would keep it from ever matching');

        unset($raw['packages']['unlimited'], $raw['packages']['devices'], $raw['packages']['price']);
        self::assertSame(['items' => 'plans', 'key' => 'id', 'title' => 'title', 'traffic' => ['path' => 'traffic_amount', 'unit' => 'gb'], 'days' => 'full_period_days'], Recipe::parse($raw)->toArray()['packages'], 'what is not given is not kept');
    }

    public function testTheUsersEndAndCredentialsAreHeldToTheirShape(): void
    {
        $raw = self::packagePanel();
        $raw['user']['ended'] = ['path' => 'is_expired', 'values' => true];
        $raw['user']['credentials'] = ['username' => 'username', 'password' => 'a..b'];
        self::assertSame([
            'خواندن جواب › تمام شده › مقدارهای تمام شده: فهرست مقدارها را بدهید (مثل [true])، حداکثر 20 تا.',
            'خواندن جواب › نام کاربری و رمز › رمز: مسیر ' . '«' . self::latin('a..b') . '»' . ' درست نیست: بخش‌ها با یک نقطه از هم جدا می‌شوند (مثل data.user.name).',
        ], self::refused($raw));
    }

    public function testAListAnsweredReadSaysHowManyMatchOnlyAsAList(): void
    {
        $recipe = Recipe::parse(self::packagePanel());
        self::assertSame('clients.total', $recipe->user->total);
        self::assertSame('clients.total', $recipe->toArray()['user']['total']);
        self::assertEquals($recipe, Recipe::parse($recipe->toArray()), 'read again, the same');

        $raw = self::marzban();
        $raw['user']['total'] = 'total';
        self::assertSame(['خواندن جواب › تعداد کل در جواب: فقط با «در این جا لیستی از کاربرهاست» به کار می‌رود.'], self::refused($raw), 'a single user\'s answer has no count');

        $raw['user']['total'] = '';
        self::assertArrayNotHasKey('total', Recipe::parse($raw)->toArray()['user'], 'blank is none');
    }

    public function testNoCreditIsAMatchAsTheOthers(): void
    {
        $raw = self::packagePanel();
        $raw['errors']['no_credit'] = [];
        self::assertSame(['خطاها › اعتبار کافی نیست: کدهای وضعیت یا متنی را که جواب باید داشته باشد بدهید.'], self::refused($raw));

        $raw['errors']['no_credit'] = ['status' => [403], 'path' => 'message', 'contains' => 'credit'];
        self::assertSame(['status' => [403], 'path' => 'message', 'contains' => 'credit'], Recipe::parse($raw)->toArray()['errors']['no_credit']);
    }

    public function testBasicAuthSendsTheFormsUsernameAndPasswordWithoutASignIn(): void
    {
        $raw = self::marzban();
        $raw['auth']['mode'] = 'basic';
        $recipe = Recipe::parse($raw);

        self::assertSame(Auth::BASIC, $recipe->auth->mode);
        self::assertSame(['mode' => 'basic'], $recipe->toArray()['auth'], 'a sign-in request given is not kept');
        self::assertFalse($recipe->auth->cookies());
        self::assertSame(RecipeField::NO_LOGIN, RecipeField::unsigned($recipe->auth, 'tok', 'admin', ''));
        self::assertNull(RecipeField::unsigned($recipe->auth, null, 'admin', 'pass'));
    }

    public function testAMultipartBodyHasRowsAsAForm(): void
    {
        $raw = self::marzban();
        $raw['requests']['update']['body'] = ['type' => 'multipart', 'json' => '{"a": 1}', 'form' => [['limit', '{{traffic_bytes}}'], ['note', '{{comment}}']]];
        $recipe = Recipe::parse($raw);

        self::assertTrue($recipe->requests['update']->uses('traffic_bytes'));
        self::assertSame(['type' => 'multipart', 'json' => '', 'form' => [['limit', '{{traffic_bytes}}'], ['note', '{{comment}}']]], $recipe->toArray()['requests']['update']['body']);

        $raw['requests']['update']['body']['form'] = [['x', '{{password}}']];
        self::assertSame(['درخواست ویرایش کاربر › بدنه درخواست › فیلدهای فرم › ' . self::latin('x') . ': جای‌نمای ' . self::latin('{{password}}') . ' اینجا به کار نمی‌رود.'], self::refused($raw));

        $raw['requests']['update']['body']['form'] = [];
        self::assertSame(['درخواست ویرایش کاربر › بدنه درخواست › فیلدهای فرم: بدنه فرم ردیفی ندارد.'], self::refused($raw));
    }

    /** @return array<string, mixed> The package panel's recipe of the fixtures */
    public static function packagePanel(): array
    {
        $recipe = json_decode((string) file_get_contents(__DIR__ . '/../../../Fixtures/custom-panel-package.json'), true);
        self::assertIsArray($recipe);

        /** @var array<string, mixed> $recipe */
        return $recipe;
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

    /** The refusal of a value that is none of `$allowed` (Problems::choice()). */
    private static function oneOf(string ...$allowed): string
    {
        return 'باید یکی از این‌ها باشد: ' . implode('، ', array_map(self::latin(...), $allowed)) . '.';
    }

    /** Latin text as a refusal sets it apart (Problems::latin()). */
    private static function latin(string $text): string
    {
        return "\u{2068}{$text}\u{2069}";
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
