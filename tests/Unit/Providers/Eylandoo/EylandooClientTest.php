<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Eylandoo;

use App\Modules\Providers\Drivers\Eylandoo\EylandooApiException;
use App\Modules\Providers\Drivers\Eylandoo\EylandooClient;
use App\Modules\Providers\Drivers\Eylandoo\EylandooProvider;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\PanelFailures;
use Tests\Support\PlainPersian;

/**
 * The Eylandoo transport: the API key on every call, and every way the panel, or something in front of it, can answer, as
 * a typed failure. The reference names no HTTP status for a refusal, so each is tried under several.
 */
final class EylandooClientTest extends TestCase
{
    use AsksEylandoo;
    use CatchesPanelFailures;
    use PlainPersian;

    private const PATH = '/api/v1/users/amir_1';

    public function testEveryCallCarriesTheKeyInItsHeaderAndItsBodyAsJson(): void
    {
        $client = $this->client([self::json(['success' => true, 'a' => 1]), self::done(), self::done(), self::done()]);

        self::assertSame(['success' => true, 'a' => 1], $client->get(self::PATH));
        $client->put(self::PATH, ['data_limit' => 10.25]);
        $client->post(self::PATH . '/revoke');
        $client->delete(self::PATH);

        self::assertSame(['GET ' . self::PATH, 'PUT ' . self::PATH, 'POST ' . self::PATH . '/revoke', 'DELETE ' . self::PATH], $this->panel->calls());
        foreach (array_keys($this->panel->history) as $i) {
            self::assertSame([self::API_KEY, 'application/json'], [$this->panel->request($i)->getHeaderLine('X-API-KEY'), $this->panel->request($i)->getHeaderLine('Accept')]);
        }
        self::assertSame('{"data_limit":10.25}', (string) $this->panel->request(1)->getBody());
        self::assertSame('', (string) $this->panel->request(2)->getBody(), 'a call without fields has no body');
    }

    public function testAServerWithoutAKeyAsksNothing(): void
    {
        $failure = self::failure(fn() => $this->client([], key: '')->get(self::PATH));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Missing, $failure->failure);
        self::assertSame([], $this->panel->calls());
    }

    public function testAKeyRefusedIsTheCredentialsWhateverTheStatus(): void
    {
        foreach ([200, 400, 401, 403] as $status) {
            foreach (['API key is missing', 'Invalid or inactive API key'] as $words) {
                $failure = self::failure(fn() => $this->client([self::refusal($words, $status)])->put(self::PATH, []));

                self::assertInstanceOf(AuthenticationException::class, $failure, "{$status} {$words}");
                self::assertSame([AuthenticationFailure::Token, $words, false], [$failure->failure, $failure->panelMessage, $failure->mayHaveBeenDone()]);
                self::assertStringContainsString('API Keys', $failure->hint);
            }
        }
        foreach (['words not known' => self::refusal('Nope', 401), 'no body' => new Response(401), 'a page' => new Response(401, [], '<h1>Unauthorized</h1>')] as $case => $answer) {
            $failure = self::failure(fn() => $this->client([$answer])->get(self::PATH), $case);
            self::assertInstanceOf(AuthenticationException::class, $failure, $case);
        }

        $scope = self::failure(fn() => $this->client([self::refusal('Permission denied: Main admin API key required.', 403)])->get(self::PATH));
        self::assertInstanceOf(AuthenticationException::class, $scope);
        self::assertSame(AuthenticationFailure::Scope, $scope->failure);
    }

    /** Only the reference's own sentence, whole: a word of it in another refusal says nothing of the user. */
    public function testOnlyThePanelsOwnWordsMeanNoSuchUser(): void
    {
        foreach (['User not found or permission denied', 'User not found or permission denied.', 'User not found'] as $words) {
            foreach ([200, 400, 403, 404] as $status) {
                self::assertInstanceOf(NotFoundException::class, self::failure(fn() => $this->client([self::refusal($words, $status)])->get(self::PATH)), "{$status} {$words}");
            }
        }
        foreach (['Node not found', 'Inbound of this user not found', 'User not found in cache, try again'] as $words) {
            $failure = self::failure(fn() => $this->client([self::refusal($words, 404)])->get(self::PATH));
            self::assertInstanceOf(EylandooApiException::class, $failure, $words);
            self::assertSame([404, $words], [$failure->httpStatus, $failure->panelMessage]);
        }
    }

    /** `success` decides, whatever the status; and a refusal's status whatever `success` says (a node's 404 says true). */
    public function testARefusalIsThePanelsNoAndNeverANameTaken(): void
    {
        foreach ([200, 400, 403, 404, 409, 422] as $status) {
            $failure = self::failure(fn() => $this->client([self::refusal('Username already exists', $status)])->post('/api/v1/users', []));

            self::assertInstanceOf(EylandooApiException::class, $failure);
            self::assertSame(['Username already exists', $status], [$failure->panelMessage, $failure->httpStatus]);
            self::assertSame([false, false, false], [$failure->mayHaveBeenDone(), $failure->hidesAnothersClient(), $failure->unavailable()]);
            self::assertStringContainsString('نماینده', $failure->hint, 'what of a reseller\'s stands in the way of a write');
        }

        $odd = self::failure(fn() => $this->client([self::json(['success' => true, 'message' => 'Gone'], 404)])->get(self::PATH));
        self::assertInstanceOf(EylandooApiException::class, $odd);
        self::assertSame('', $odd->hint, 'a read is no write');
    }

    public function testAnErrorOfThePanelsOwnLeavesAWriteMaybeDone(): void
    {
        $answer = self::refusal('An internal error occurred.', 500);

        self::assertTrue(self::failure(fn() => $this->client([$answer])->put(self::PATH, []))->mayHaveBeenDone());
        self::assertFalse(self::failure(fn() => $this->client([self::refusal('An internal error occurred.', 500)])->get(self::PATH))->mayHaveBeenDone());
    }

    public function testASuccessWithoutItsEnvelopeIsNotThisPanel(): void
    {
        foreach (['another panel\'s JSON' => '{"status":"ok"}', 'a list' => '[1]', 'cut short' => '{"success":true,"singbox_password":"Hnge', 'a bare value' => 'true'] as $case => $body) {
            $read = self::failure(fn() => $this->client([new Response(200, ['Content-Type' => 'application/json'], $body)])->get(self::PATH), $case);

            self::assertInstanceOf(UnexpectedResponseException::class, $read, $case);
            self::assertStringNotContainsString('Hnge', $read->getMessage() . $read->excerpt);
        }
        foreach (['{"status":"ok"}', '{"success":true,"mess'] as $body) {
            self::assertTrue(self::failure(fn() => $this->client([new Response(200, ['Content-Type' => 'application/json'], $body)])->put(self::PATH, []))->mayHaveBeenDone(), $body);
        }
        self::assertSame([], $this->client([new Response(204)])->delete(self::PATH), 'a write done, with nothing to say of it');

        $page = self::failure(fn() => $this->client([new Response(200, ['Content-Type' => 'text/html'], '<title>Login</title>')])->get(self::PATH));
        self::assertInstanceOf(UnexpectedResponseException::class, $page);
        self::assertSame(EylandooClient::HINT_NOT_API, $page->hint);

        $redirect = self::failure(fn() => $this->client([new Response(301, ['Location' => 'https://eylan.test/'])])->get(self::PATH));
        self::assertInstanceOf(UnexpectedResponseException::class, $redirect);
        self::assertTrue($redirect->isRedirect());
    }

    public function testEveryWriteSaysWhetherItMayHaveBeenDone(): void
    {
        foreach (PanelFailures::all() as $case => [$failure, $mayHave]) {
            self::assertSame($mayHave, self::failure(fn() => $this->client([$failure])->put(self::PATH, []), $case)->mayHaveBeenDone(), $case);
        }
    }

    /** No tanwin, harakat nor a hamza over a he, no Arabic yeh or kaf. */
    public function testEveryHintIsPlainPersian(): void
    {
        $hints = [];
        foreach ([EylandooClient::class, EylandooApiException::class, EylandooProvider::class] as $class) {
            foreach ((new \ReflectionClass($class))->getConstants() as $name => $value) {
                if (str_starts_with($name, 'HINT_') && is_string($value)) {
                    $hints["{$class}::{$name}"] = $value;
                }
            }
        }

        self::assertGreaterThan(8, count($hints));
        foreach ($hints as $name => $hint) {
            self::assertPlainPersian($hint, $name);
            self::assertLatinSetApart($hint, $name);
        }
    }
}
