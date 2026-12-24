<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Enums\ConnectionFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/** The log's word on a client made for a sale that fell through, when its delete failed: still there, or maybe gone. */
final class ClientTakenBackTest extends HttpTestCase
{
    /** @return iterable<string, array{\Closure(int): void, string}> How the delete fails, and what the admin is told */
    public static function failures(): iterable
    {
        yield 'deleted, its answer lost' => [static function (int $server): void {
            FakeProvider::$unanswered = [$server => ['deleteClient']];
        }, 'Berlin did not say whether it took back client ali_1; delete it there by hand if it is still there'];
        yield 'never reached' => [static function (int $server): void {
            FakeProvider::$failing = [$server => ['deleteClient' => ConnectionFailure::Refused]];
        }, 'Could not take back client ali_1 on Berlin; delete it by hand'];
    }

    /** @param \Closure(int): void $fail */
    #[DataProvider('failures')]
    public function testTheAdminIsToldToDeleteAClientOnlyAsFarAsItIsKnownToBeThere(\Closure $fail, string $told): void
    {
        $this->telegram();
        $server = $this->sellingServer('Berlin');
        $plan = $this->plan([], $server);
        $ali = $this->wallet($this->customer(['username' => 'ali']), $plan->price);
        $logs = $this->logs();
        FakeProvider::$mintsSubId = false; // No link: the client is taken back.
        $fail($server->id);

        $order = $this->service(OrderService::class)->openPurchase($ali, $plan, $server);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        self::assertSame(OrderStatus::Failed, $order->refresh()->status);
        self::assertTrue($logs->hasErrorThatContains($told));
    }
}
