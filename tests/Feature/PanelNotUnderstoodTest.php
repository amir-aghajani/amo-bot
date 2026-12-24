<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ServiceNotReadException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Tasks\CleanupServicesTask;
use App\Modules\Users\Models\User;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tests\DatabaseTestCase;
use Tests\Support\PanelFailures;

/**
 * A panel whose every answer says nothing of what was asked — another site's JSON, a page, a proxy's error, silence —,
 * through what the shop does with it, on each real connector: a sync marks no service gone, the clean-up of ended
 * services deletes none, and a sale delivers nothing it cannot see and makes no second client. What each connector makes
 * of such an answer is Unit\Providers\AnswerNotUnderstoodTest's.
 */
final class PanelNotUnderstoodTest extends DatabaseTestCase
{
    private User $ali;

    /** @var list<string> What the panel was asked, «METHOD path», a sign-in left out */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-23 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->ali = $this->customer(['username' => 'ali']);
    }

    /** @return iterable<string, array{string, array<string, string>, string}> The connector, its way in, and the key of an inbound of its */
    public static function panels(): iterable
    {
        yield '3X-UI' => ['3x-ui', ['api_token' => 'tok'], '1'];
        yield 'PasarGuard' => ['pasarguard', ['api_token' => 'pg_key_0f8e3b2a-1c4d-4e5f-8a9b-0c1d2e3f4a5b'], '1'];
        yield 'HMPanel' => ['hmpanel', ['api_token' => 'hmp_AbCdEfGhIjKlMnOpQrSt'], 'p1:in1'];
        yield 'Marzban' => ['marzban', ['username' => 'admin', 'password' => 'pw'], 'VLESS TCP'];
        yield 'Rebecca' => ['rebecca', ['api_token' => 'rk_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'], '1'];
        yield 'Remnawave' => ['remnawave', ['api_token' => 'eyJhbGciOiJIUzI1NiJ9.eyJ1dWlkIjoiYSJ9.ssssssssssssssssssssssssssssssssssssssssss0'], '7b1c2d3e-4f50-4a6b-8c7d-8e9fa0b1c2d3'];
        yield 'NX-Panel' => ['nxpanel', ['api_token' => 'nx_0123456789abcdef'], '3'];
        yield 'Hiddify' => ['hiddify', ['api_token' => '3f1c2b4a-5d6e-4f70-8a9b-0c1d2e3f4a5b'], '1'];
        yield 'S-UI' => ['s-ui', ['api_token' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'], '1'];
        yield 'F-UI' => ['f-ui', ['api_token' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'], '1'];
        yield 'W-UI' => ['w-ui', ['api_token' => 'wui_q3Jm9xT2vK7bR1nY5sL8wD4fH6gP0aZcXeUiOoVtBkM'], '1'];
        yield 'Guard' => ['guard', ['api_token' => 'gk_3f9a1c7e2b8d6a3f5e0c9b7a1d2e4f6a'], '3'];
        yield 'Zagros' => ['zagros', ['username' => 'admin', 'password' => 'pw'], 'xray:VLESS TCP'];
        yield 'VPN-UI' => ['vpn-ui', ['username' => 'admin', 'password' => 'pw'], '1'];
    }

    /** @param array<string, string> $wayIn */
    #[DataProvider('panels')]
    public function testASyncMarksNoServiceGone(string $driver, array $wayIn, string $inbound): void
    {
        foreach (self::answers() as $case => $answer) {
            $server = $this->server($driver, $wayIn, $inbound);
            $service = $this->subscription($this->ali, $this->plan([], $server), $server, 'ali_' . $server->id);
            $before = $service->refresh()->getAttributes();
            $this->answering($answer);

            try {
                $this->service(ProvisioningService::class)->syncServer($server);
            } catch (ProviderException) {
                // Out of reach: the server's turn is over.
            }

            self::assertNotSame([], $this->asked, $case);
            self::assertSame($before, $service->refresh()->getAttributes(), "{$case}: the service as it was");
        }
    }

    /**
     * A service its customer opens is read on its own: marked gone, no later sync would read it again.
     *
     * @param array<string, string> $wayIn
     */
    #[DataProvider('panels')]
    public function testAServiceOpenedIsNotMarkedGone(string $driver, array $wayIn, string $inbound): void
    {
        foreach (self::answers() as $case => $answer) {
            $server = $this->server($driver, $wayIn, $inbound);
            $service = $this->subscription($this->ali, $this->plan([], $server), $server, 'ali_' . $server->id);
            $this->answering($answer);

            try {
                $this->service(ProvisioningService::class)->look($service);
            } catch (ProviderException|ServiceNotReadException) {
                // Not read now: the last numbers are shown.
            }

            self::assertNotSame([], $this->asked, $case);
            self::assertSame(SubscriptionStatus::Active, $service->refresh()->status, $case);
        }
    }

    /** @param array<string, string> $wayIn */
    #[DataProvider('panels')]
    public function testTheCleanUpDeletesNoService(string $driver, array $wayIn, string $inbound): void
    {
        $this->botSettings('expired_services', ['expired_cleanup' => true, 'expired_cleanup_hours' => 0]);
        foreach (self::answers() as $case => $answer) {
            $server = $this->server($driver, $wayIn, $inbound);
            $service = $this->subscription($this->ali, $this->plan([], $server), $server, 'ali_' . $server->id, ['status' => SubscriptionStatus::Expired, 'starts_at' => now()->subDays(31), 'expires_at' => now()->subDay(), 'ended_at' => now()->subDay()]);
            $this->answering($answer);

            $this->service(CleanupServicesTask::class)->run();

            self::assertNotSame([], $this->asked, $case);
            self::assertSame(SubscriptionStatus::Expired, Subscription::query()->find($service->id)?->status, "{$case}: the service stays");
            self::assertSame([], array_values(array_filter($this->asked, static fn(string $call): bool => preg_match('/\ADELETE |del/i', $call) === 1)), "{$case}: nor is a delete sent on it");
            $service->delete();
        }
    }

    /** @param array<string, string> $wayIn */
    #[DataProvider('panels')]
    public function testASaleDeliversNothingItCannotSeeAndMakesNoSecondClient(string $driver, array $wayIn, string $inbound): void
    {
        foreach (self::answers() as $case => $answer) {
            $server = $this->server($driver, $wayIn, $inbound);
            $plan = $this->plan([], $server);
            $this->wallet($this->ali, $plan->price);
            $order = $this->service(OrderService::class)->openPurchase($this->ali, $plan, $server);
            $this->answering($answer);

            $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

            self::assertSame([OrderStatus::Failed, null, '0.00'], [$order->refresh()->status, $order->subscription_id, $this->ali->balance()], "{$case}: paid, and support's to deliver or give back");
            $creates = array_filter($this->asked, static fn(string $call): bool => str_starts_with($call, 'POST '));
            self::assertLessThanOrEqual(1, count($creates), "{$case}: " . implode(', ', $this->asked));
        }
        self::assertSame(0, Subscription::query()->count());
    }

    /**
     * A gateway in front of the panel gives up, in JSON of its own, on a create the panel finished: the shop finds that
     * client and delivers it, rather than a second one beside it.
     */
    public function testASaleAGatewayGaveUpOnDeliversTheClientThePanelMade(): void
    {
        $server = $this->server('rebecca', ['api_token' => 'rk_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'], '1');
        $plan = $this->plan([], $server);
        $this->wallet($this->ali, $plan->price);
        $order = $this->service(OrderService::class)->openPurchase($this->ali, $plan, $server);
        $made = [];
        $this->served(static function (RequestInterface $request) use (&$made): Response {
            $json = static fn(int $status, array $body): Response => new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
            if ($request->getMethod() === 'POST') {
                $user = json_decode((string) $request->getBody(), true);
                $made[$user['username']] = $user + ['used_traffic' => 0, 'subscription_url' => "/sub/{$user['username']}-token-000000"];

                return $json(504, ['error' => 'upstream request timeout', 'status' => 504]);
            }
            $user = $made[basename($request->getUri()->getPath())] ?? null;

            return $user !== null ? $json(200, $user) : $json(404, ['detail' => 'User not found']);
        });

        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        self::assertCount(1, $made, 'clients on the panel for one order: ' . implode(', ', array_keys($made)));
        self::assertSame([OrderStatus::Fulfilled, array_key_first($made)], [$order->refresh()->status, $order->subscription?->remote_name]);
    }

    /** @return array<string, \Throwable|Response> What the panel answers to everything */
    private static function answers(): array
    {
        $failures = PanelFailures::all();
        $json = static fn(mixed $body): Response => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));

        return [
            'another site\'s JSON' => $json(['status' => 'ok']),
            'the same in each panel\'s envelope' => $json(['success' => true, 'obj' => ['status' => 'ok'], 'response' => ['status' => 'ok'], 'status' => 'ok']),
            'its database\'s fault, in 3X-UI\'s envelope' => $json(['success' => false, 'msg' => 'Failed to obtain (unable to open database file: no such file or directory)', 'obj' => null]),
            'a bare true' => $json(true),
            'nothing' => new Response(200),
            'another site\'s page' => $failures['another site\'s page'][0],
            'a proxy that gave up waiting' => $failures['a proxy that gave up waiting'][0],
            'the panel\'s own error' => $failures['the panel\'s own error'][0],
            'silence' => $failures['timed out once sent'][0],
        ];
    }

    /** @param array<string, string> $wayIn */
    private function server(string $driver, array $wayIn, string $inbound): Server
    {
        $server = $this->panelServer("{$driver} " . Server::query()->count(), $wayIn + ['driver' => $driver, 'api_token' => null, 'serves_subscriptions' => true, 'is_active' => true, 'meta' => ['subscription_url' => 'https://sub.example.com/sub']]);
        $this->inbound($server, $inbound);

        return $server;
    }

    /** Every call from here on is answered so, but a sign-in, which gives its token. */
    private function answering(\Throwable|Response $answer): void
    {
        $this->served(static function () use ($answer): \Throwable|Response {
            if ($answer instanceof Response) {
                $answer->getBody()->rewind();
            }

            return $answer;
        });
    }

    /**
     * Every call from here on is answered by `$panel`, but a sign-in, which gives its token.
     *
     * @param \Closure(RequestInterface): (\Throwable|Response) $panel
     */
    private function served(\Closure $panel): void
    {
        $this->asked = [];
        $this->panelHttp();
        $transport = $this->app()->container()->get('http.transport');
        self::assertInstanceOf(HandlerStack::class, $transport);
        $transport->setHandler(function (RequestInterface $request) use ($panel): PromiseInterface {
            $path = $request->getUri()->getPath();
            if (str_ends_with($path, '/api/admin/token')) {
                return new FulfilledPromise(new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"jwt","token_type":"bearer"}'));
            }
            // VPN-UI's sign-in gives a session cookie.
            if (str_ends_with($path, '/login')) {
                return new FulfilledPromise(new Response(200, ['Content-Type' => 'application/json', 'Set-Cookie' => 'vpn-ui=session-1; Path=/; HttpOnly'], '{"success":true,"msg":"","obj":null}'));
            }
            $this->asked[] = "{$request->getMethod()} {$path}";
            $answer = $panel($request);

            return $answer instanceof \Throwable ? new RejectedPromise($answer) : new FulfilledPromise($answer);
        });
    }
}
