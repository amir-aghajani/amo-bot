<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Providers\Drivers\Custom\CustomApiException;
use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Drivers\Custom\CustomPass;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Tests\HttpTestCase;
use Tests\Support\FakePackagePanel;
use Tests\Support\FakePanel;
use Tests\Unit\Providers\Custom\RecipeTest;

/**
 * «پنل سفارشی»'s connection test reads a made-up name with «خواندن کاربر»: a success instead of "not found" fails, and
 * the failure says the name was made up on purpose, what came back by its shape alone (never a value), and — a search
 * read as one user, the mistake an owner typing a recipe by hand makes — the switch to turn on and where the list is.
 */
final class CustomConnectionTestHintTest extends HttpTestCase
{
    private const LIST_SWITCH = '«در این جا لیستی از کاربرهاست؛ کاربر با نامش پیدا می‌شود»';

    public function testTheHandWrittenRecipePasses(): void
    {
        $this->provider(self::recipe())->testConnection();
        self::assertSame(['GET /clients'], $this->outgoingFake(FakePackagePanel::class)->calls, 'one search for a made-up name');
    }

    public function testASearchReadAsOneUserNamesTheListSwitch(): void
    {
        $recipe = self::recipe();
        $recipe['user']['many'] = false;
        unset($recipe['user']['total']);

        $failure = $this->failure($recipe);
        self::assertStringContainsString('عمدا نامی ساختگی', $failure->hint);
        self::assertStringContainsString(self::LIST_SWITCH, $failure->hint);
        self::assertStringNotContainsString('«جای کاربر در جواب» را', $failure->hint, 'the list is where the recipe reads its user');
        self::assertSame("جواب پنل (\u{2068}HTTP 200\u{2069}): یک شیء با کلیدهای \u{2068}total_clients, clients\u{2069}", $failure->panelMessage);
        self::assertSame(['message' => 'پنل درخواست را رد کرد. ' . $failure->hint, 'detail' => $failure->panelMessage], ProviderErrorPresenter::explain($failure));
    }

    public function testASearchReadAsOneUserAtTheAnswersTopSaysWhereTheListIs(): void
    {
        $recipe = self::recipe();
        $recipe['user']['many'] = false;
        $recipe['user']['root'] = '';
        unset($recipe['user']['total']);

        $failure = $this->failure($recipe);
        self::assertStringContainsString(self::LIST_SWITCH, $failure->hint);
        self::assertStringContainsString("«جای کاربر در جواب» را \u{2068}clients.data\u{2069} بگذارید", $failure->hint);
    }

    public function testAnObjectThatIsNoListKeepsTheNotFoundHintAndShowsNoValue(): void
    {
        $recipe = self::recipe();
        $recipe['requests']['get'] = ['method' => 'GET', 'path' => '/seller/balance', 'query' => [['name', '{{username}}']], 'headers' => [], 'body' => ['type' => 'none', 'json' => '', 'form' => []]];
        $recipe['user']['many'] = false;
        $recipe['user']['root'] = '';
        unset($recipe['user']['total']);

        $failure = $this->failure($recipe);
        self::assertStringContainsString('«خطاها › کاربر پیدا نشد»', $failure->hint);
        self::assertStringNotContainsString(self::LIST_SWITCH, $failure->hint);
        self::assertStringContainsString('یک شیء با کلیدهای', $failure->panelMessage);
        self::assertStringNotContainsString('1000000', $failure->panelMessage, 'never a value of the answer');
    }

    /**
     * Answers a terms panel might give its made-up name with a 200, and what the failure then says: the hint's kind and
     * its detail. An empty object is no list (the answer is read again with objects kept), an error's empty list gets
     * both pieces of advice, a user object never the list switch, keys that are ids only counted.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function answers(): iterable
    {
        yield 'a list of users' => ['[{"username":"ali"}]', 'list', 'جواب پنل (' . self::latin('HTTP 200') . '): یک لیست با 1 مورد'];
        yield 'an empty list' => ['[]', 'empty', 'جواب پنل (' . self::latin('HTTP 200') . '): یک لیست خالی'];
        yield 'an empty object' => ['{}', 'plain', 'جواب پنل (' . self::latin('HTTP 200') . '): یک شیء خالی'];
        yield 'an object holding an empty object' => ['{"id":1,"meta":{}}', 'plain', 'جواب پنل (' . self::latin('HTTP 200') . '): یک شیء با کلیدهای ' . self::latin('id, meta')];
        yield "an error's empty list" => ['{"success":false,"message":"not found","errors":[]}', 'empty at errors', 'جواب پنل (' . self::latin('HTTP 200') . '): یک شیء با کلیدهای ' . self::latin('success, message, errors')];
        yield 'users deeper' => ['{"data":{"users":[{"username":"ali"}]}}', 'list at data.users', 'جواب پنل (' . self::latin('HTTP 200') . '): یک شیء با کلیدهای ' . self::latin('data')];
        yield 'users three keys deep' => ['{"a":{"b":{"c":[{"username":"ali"}]}}}', 'list at a.b.c', 'جواب پنل (' . self::latin('HTTP 200') . '): یک شیء با کلیدهای ' . self::latin('a')];
        yield 'users past the depth looked at' => ['{"a":{"b":{"c":{"d":[{"username":"ali"}]}}}}', 'plain', 'جواب پنل (' . self::latin('HTTP 200') . '): یک شیء با کلیدهای ' . self::latin('a')];
        yield 'a key with a dot' => ['{"a.b":[{"username":"ali"}]}', 'plain', 'جواب پنل (' . self::latin('HTTP 200') . '): یک شیء با 1 کلید'];
        yield 'a user' => ['{"username":"someone","status":"active","links":[]}', 'plain', 'جواب پنل (' . self::latin('HTTP 200') . '): یک شیء با کلیدهای ' . self::latin('username, status, links')];
        yield 'users by their ids' => ['{"3f2a9e17-0c1d-4b5e-9f6a-7b8c9d0e1f2a":{"up":1},"9e9e9e9e-1111-2222-3333-444455556666":{"up":2}}', 'plain', 'جواب پنل (' . self::latin('HTTP 200') . '): یک شیء با 2 کلید'];
        yield 'a long hex key' => ['{"0123456789abcdef0123":[]}', 'plain', 'جواب پنل (' . self::latin('HTTP 200') . '): یک شیء با 1 کلید'];
        yield "the panel's own words" => ['{"detail":"nothing here"}', 'plain', 'nothing here'];
        yield 'no JSON' => ['OK', 'plain', 'OK'];
    }

    #[DataProvider('answers')]
    public function testTheFailureSaysWhatCameBack(string $body, string $kind, string $detail): void
    {
        $panel = new FakePanel();
        $panel->raw(new Response(200, ['Content-Type' => 'application/json'], $body));
        $raw = RecipeTest::marzban();
        $raw['auth'] = ['mode' => 'token', 'token' => ['in' => 'header', 'name' => 'Authorization', 'value' => 'Bearer {{token}}']];
        $recipe = Recipe::parse($raw);
        $server = new Server(['name' => 'CP', 'driver' => 'custom', 'base_url' => 'https://panel.example', 'api_token' => 'token-123456', 'meta' => ['recipe' => $recipe->toArray()]]);
        $provider = $this->service(CustomDriver::class)->connectWith($server, new PanelHttp($panel->client(), new NullLogger()), $recipe);

        try {
            $provider->testConnection();
            self::fail('expected the connection test to fail');
        } catch (CustomApiException $failure) {
        }

        self::assertSame($detail, $failure->panelMessage);
        [$list, $at] = array_pad(explode(' at ', $kind, 2), 2, null);
        if ($list === 'plain') {
            self::assertStringContainsString('«خطاها › کاربر پیدا نشد» را مطابق جواب پنل', $failure->hint);
            self::assertStringNotContainsString(self::LIST_SWITCH, $failure->hint);

            return;
        }
        self::assertStringContainsString('عمدا نامی ساختگی', $failure->hint);
        self::assertStringContainsString(self::LIST_SWITCH, $failure->hint);
        self::assertSame($list === 'empty', str_contains($failure->hint, 'وگرنه «خطاها › کاربر پیدا نشد» را مطابق همین جواب تنظیم کنید'), 'an empty list may be an error\'s too');
        if ($at === null) {
            self::assertStringNotContainsString('«جای کاربر در جواب» را', $failure->hint);
        } else {
            self::assertStringContainsString('«جای کاربر در جواب» را ' . self::latin($at) . ' بگذارید', $failure->hint);
        }
    }

    private static function latin(string $text): string
    {
        return "\u{2068}{$text}\u{2069}";
    }

    /** @param array<string, mixed> $recipe */
    private function failure(array $recipe): CustomApiException
    {
        try {
            $this->provider($recipe)->testConnection();
        } catch (ProviderException $e) {
            self::assertInstanceOf(CustomApiException::class, $e);

            return $e;
        }

        self::fail('expected the connection test to fail');
    }

    /** @param array<string, mixed> $raw */
    private function provider(array $raw): \App\Modules\Providers\Contracts\ProviderInterface
    {
        Carbon::setTestNow(new Carbon('2026-12-08 10:00:00', 'UTC'));
        $this->outgoingFake(FakePackagePanel::class);
        $recipe = Recipe::parse($raw);
        $address = 'https://panel.example' . FakePackagePanel::BASE;
        $server = $this->panelServer('PK', [
            'driver' => 'custom', 'base_url' => $address, 'api_token' => FakePackagePanel::TOKEN, 'username' => null, 'password' => null, 'serves_subscriptions' => true,
            'meta' => ['recipe' => $recipe->toArray(), CustomPass::META => CustomPass::fingerprint($recipe, $address, Delivery::Subscription)],
        ]);

        return $this->service(ProviderRegistry::class)->forServer($server);
    }

    /** @return array<string, mixed> The hand-written package panel recipe the docs show */
    private static function recipe(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/custom-panel-package.json'), true);
    }
}
