<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Subscriptions\Tasks\SyncSubscriptionsTask;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\HttpTestCase;

/**
 * A server whose row holds an address the form refuses today (two ports, an open bracket: saved before, or restored): it
 * reads as an address to correct — in its check, on its page, in the sync and in a sale — and never as a crash.
 */
final class MalformedServerAddressTest extends HttpTestCase
{
    /** @return iterable<string, array{string}> */
    public static function addresses(): iterable
    {
        yield 'two ports' => ['https://panel.example:2053:443/base'];
        yield 'a bracket left open' => ['https://[2001:db8::1:2053'];
        yield 'an IPv6 address without brackets' => ['https://2001:db8::1:2053'];
        yield 'a backslash' => ['https://panel.example\\x:2053'];
    }

    #[DataProvider('addresses')]
    public function testItsCheckSaysToCorrectIt(string $address): void
    {
        $server = $this->serverAt($address);
        $this->loginAsAdmin();

        $answer = $this->postJson("/api/admin/servers/{$server->id}/test");

        self::assertSame(200, $answer->getStatusCode(), (string) $answer->getBody());
        self::assertSame([false, self::words()], [$this->decode($answer)['probe']['ok'], $this->decode($answer)['probe']['error']]);
        self::assertSame(self::words(), $server->refresh()->last_error);
        self::assertSame(200, $this->get("/api/admin/servers/{$server->id}")->getStatusCode(), 'its page opens');
    }

    #[DataProvider('addresses')]
    public function testTheSyncGoesPastItAndASaleFailsWithTheReason(string $address): void
    {
        $server = $this->serverAt($address);
        $plan = $this->plan([], $server);
        $ali = $this->wallet($this->customer(['username' => 'ali']), $plan->price);
        $order = $this->service(OrderService::class)->openPurchase($ali, $plan, $server);
        $this->subscription($ali, $plan, $server, 'ali_1');

        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        self::assertSame(OrderStatus::Failed, $order->refresh()->status);
        self::assertSame(self::words(), $order->diagnosis);

        $server->refresh()->forceFill(['last_error' => null, 'last_checked_at' => null])->save();
        $this->service(SyncSubscriptionsTask::class)->run();
        self::assertSame(self::words(), $server->refresh()->last_error);
    }

    /** A 3x-ui server on sale at `$address`. No answer is queued: a request sent to it would fail the test. */
    private function serverAt(string $address): Server
    {
        $this->telegram();
        $this->panelHttp();
        $server = $this->panelServer('Berlin', ['base_url' => $address, 'serves_subscriptions' => true]);
        $this->inbound($server, '1');

        return $server;
    }

    private static function words(): string
    {
        return ProviderErrorPresenter::describe(new ConnectionException(ConnectionFailure::Address, ''));
    }
}
