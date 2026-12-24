<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Metering\MeteredGates;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Models\Server;
use App\Modules\Store\Services\CustomerSubscriptions;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\ResponseInterface;
use Tests\Fakes\FakeProvider;
use Tests\Feature\Metering\MeteredServices;
use Tests\HttpTestCase;

/**
 * A change a customer or an admin asks for one at a time — a new link, a switch, a delete, a device more —, done by the
 * panel though its answer was lost: the shop looks on the panel and says what is true. Done is a success, not done a
 * failure, and a panel that cannot be asked "it may have been", never "it failed". The bot's own words for a new link are
 * BotSubscriptionDetailTest's; what an order adds is PanelWritesOnceTest's too.
 */
final class LostAnswersTest extends HttpTestCase
{
    use MeteredServices;

    private const GB = Traffic::GIGABYTE;

    private User $ali;
    private Server $server;
    private Subscription $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-10 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->loginAsAdmin();
        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali']);
        $this->server = $this->sellingServer();
        $this->service = $this->mirrored($this->subscription($this->ali, $this->plan(['ip_limit' => 2], $this->server), $this->server, 'ali_1', ['ip_limit' => 2]));
    }

    /** @return iterable<string, array{\Closure(int, string): void}> The panel does `$call`, and the shop gets no answer of it */
    public static function losses(): iterable
    {
        yield 'a timeout once sent' => [static function (int $server, string $call): void {
            FakeProvider::$unanswered = [$server => [$call]];
        }];
        yield 'a proxy\'s 504 page' => [static function (int $server, string $call): void {
            FakeProvider::$unanswered = [$server => [$call]];
            FakeProvider::$silence = new UnexpectedResponseException(504, '504 Gateway Time-out');
        }];
    }

    // --- a new link ---

    /** @param \Closure(int, string): void $lose */
    #[DataProvider('losses')]
    public function testANewLinkThePanelGaveWithoutAnAnswerIsGivenOnTheWebsite(\Closure $lose): void
    {
        $lose($this->server->id, 'rotateClientCredentials');

        $response = $this->rotate();

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('https://fake.test/sub/sub-rotated-1', $this->decode($response)['subscription']['link']);
        self::assertSame('https://fake.test/sub/sub-rotated-1', $this->service->refresh()->subscription_url);
        self::assertSame(['ali_1'], FakeProvider::$rotated, 'changed once');
    }

    public function testANewLinkWhoseReadAfterItWasRefusedIsGivenAllTheSame(): void
    {
        FakeProvider::$unread = [$this->server->id => ['rotateClientCredentials']];

        self::assertSame(200, $this->rotate()->getStatusCode());
        self::assertSame('https://fake.test/sub/sub-rotated-1', $this->service->refresh()->subscription_url);
    }

    public function testANewLinkThePanelNeverMadeIsSaidNotToHaveChanged(): void
    {
        FakeProvider::$failing = [$this->server->id => ['rotateClientCredentials' => ConnectionFailure::Timeout]];

        $response = $this->rotate();

        self::assertSame([502, CustomerSubscriptions::NOT_ROTATED . 'سرور در دسترس نبود.'], [$response->getStatusCode(), $this->decode($response)['message']]);
        self::assertSame('https://fake.test/sub/ali_1', $this->service->refresh()->subscription_url);
    }

    public function testANewLinkThePanelCannotBeAskedAboutMayHaveBeenMadeAndTheNextReadShowsIt(): void
    {
        FakeProvider::$unanswered = [$this->server->id => ['rotateClientCredentials']];
        FakeProvider::$failing = [$this->server->id => ['findClient' => ConnectionFailure::Timeout]];

        $response = $this->rotate();

        self::assertSame([502, CustomerSubscriptions::MAYBE_ROTATED, ['panel' => [CustomerSubscriptions::MAYBE_ROTATED]]], [$response->getStatusCode(), $this->decode($response)['message'], $this->decode($response)['errors']]);

        FakeProvider::$unanswered = FakeProvider::$failing = [];
        $this->service(ProvisioningService::class)->syncServer($this->server->refresh());
        self::assertSame('https://fake.test/sub/sub-rotated-1', $this->service->refresh()->subscription_url);
    }

    public function testAnotherAddressBeforeTheSameLinkIsNoNewLink(): void
    {
        // The panel's subscription server moved since the row was read, and the change never reached the panel.
        $this->service->forceFill(['subscription_url' => 'https://fake.test/sub/ali-secret-1'])->save();
        FakeProvider::mirror($this->service);
        $client = FakeProvider::$clients[$this->server->id]['ali_1'];
        FakeProvider::put($this->server, new ClientInfo('ali_1', true, totalBytes: $client->totalBytes, expiry: $client->expiry, subscriptionUrl: 'https://new.test/s/ali-secret-1', ipLimit: 2));
        FakeProvider::$failing = [$this->server->id => ['rotateClientCredentials' => ConnectionFailure::Timeout]];

        $response = $this->rotate();

        self::assertStringStartsWith(CustomerSubscriptions::NOT_ROTATED, $this->decode($response)['message'], 'the old link works on');
    }

    public function testOnAServerWhosePanelServesNoLinkANewSetOfConfigsMayHaveBeenMade(): void
    {
        $this->server->forceFill(['meta' => ['delivery' => Delivery::Configs->value]])->save();
        $this->service->forceFill(['subscription_url' => null])->save();
        FakeProvider::mirror($this->service);
        FakeProvider::$subscriptionBase = null;
        FakeProvider::$unanswered = [$this->server->id => ['rotateClientCredentials']];

        $response = $this->rotate();

        self::assertSame([502, CustomerSubscriptions::MAYBE_ROTATED], [$response->getStatusCode(), $this->decode($response)['message']]);
    }

    // --- a switch ---

    /** @param \Closure(int, string): void $lose */
    #[DataProvider('losses')]
    public function testASwitchThePanelMadeWithoutAnAnswerIsMade(\Closure $lose): void
    {
        $lose($this->server->id, 'setClientEnabled');

        self::assertSame(200, $this->switch('disable')->getStatusCode());
        self::assertSame([SubscriptionStatus::Disabled, false], [$this->service->refresh()->status, $this->onPanel()]);
        self::assertCount(1, $this->telegram()->sentTo(1001), 'and its customer told');

        self::assertSame(200, $this->switch('enable')->getStatusCode());
        self::assertSame([SubscriptionStatus::Active, true], [$this->service->refresh()->status, $this->onPanel()]);
        self::assertSame([false, true], array_column(FakeProvider::$enabled, 'enabled'), 'each sent once');
    }

    public function testASwitchThePanelNeverMadeFailsAndSaysNothingOfAMaybe(): void
    {
        FakeProvider::$failing = [$this->server->id => ['setClientEnabled' => ConnectionFailure::Timeout]];

        $response = $this->switch('disable');

        self::assertSame(502, $response->getStatusCode());
        self::assertStringNotContainsString(SubscriptionActions::MAYBE_DONE, $this->decode($response)['message']);
        self::assertSame(SubscriptionStatus::Active, $this->service->refresh()->status);
    }

    public function testASwitchThePanelCannotBeAskedAboutMayHaveBeenMadeAndAnotherTrySettlesIt(): void
    {
        FakeProvider::$unanswered = [$this->server->id => ['setClientEnabled']];
        FakeProvider::$failing = [$this->server->id => ['findClient' => ConnectionFailure::Timeout]];

        $response = $this->switch('disable');

        self::assertSame(502, $response->getStatusCode());
        self::assertStringEndsWith(SubscriptionActions::MAYBE_DONE, $this->decode($response)['message']);
        self::assertSame([], $this->telegram()->sentTo(1001));

        FakeProvider::$unanswered = FakeProvider::$failing = [];
        self::assertSame(200, $this->switch('disable')->getStatusCode());
        self::assertSame(SubscriptionStatus::Disabled, $this->service->refresh()->status);
    }

    // --- a delete ---

    /** @param \Closure(int, string): void $lose */
    #[DataProvider('losses')]
    public function testADeleteThePanelMadeWithoutAnAnswerIsMade(\Closure $lose): void
    {
        $lose($this->server->id, 'deleteClient');

        self::assertLessThan(300, $this->deleteIt()->getStatusCode());

        self::assertNull(Subscription::query()->find($this->service->id), 'no row left for a later clean-up to delete by its name again');
        self::assertCount(1, FakeProvider::$deleted);
    }

    public function testADeleteThePanelNeverMadeFails(): void
    {
        FakeProvider::$failing = [$this->server->id => ['deleteClient' => ConnectionFailure::Timeout]];

        $response = $this->deleteIt();

        self::assertSame(502, $response->getStatusCode());
        self::assertStringNotContainsString(SubscriptionActions::MAYBE_DONE, $this->decode($response)['message']);
        self::assertSame(SubscriptionStatus::Active, $this->service->refresh()->status);
    }

    public function testADeleteThePanelCannotBeAskedAboutMayHaveBeenMadeAndTheTimerDeletesNothingOnThePanelAgain(): void
    {
        FakeProvider::$unanswered = [$this->server->id => ['deleteClient']];
        FakeProvider::$failing = [$this->server->id => ['findClient' => ConnectionFailure::Timeout]];

        $response = $this->deleteIt();

        self::assertSame(502, $response->getStatusCode());
        self::assertStringEndsWith(SubscriptionActions::MAYBE_DONE, $this->decode($response)['message']);

        // A timer's delete reads the panel first: the client gone, only the row goes.
        FakeProvider::$unanswered = FakeProvider::$failing = [];
        self::assertTrue($this->service(ProvisioningService::class)->deleteIf($this->service->refresh(), static fn(): bool => true));
        self::assertCount(1, FakeProvider::$deleted);
    }

    public function testACustomersOwnDeleteIsNeverSaidToHaveLeftTheServiceWhenItMayBeGone(): void
    {
        $metered = $this->meteredService($this->wallet($this->ali, '50000'), $this->usagePlan($this->server), $this->server, 'ali_m');
        FakeProvider::$unanswered = [$this->server->id => ['deleteClient']];
        $deleting = false;
        FakeProvider::$onCall = static function (int $server, string $call) use (&$deleting): void {
            if ($deleting && $call === 'findClient') {
                throw new ConnectionException(ConnectionFailure::Timeout, 'Connection timed out');
            }
            $deleting = $deleting || $call === 'deleteClient';
        };
        $this->bearer($this->customerSession($this->ali));
        $website = $this->website();
        $path = $this->storeApi($website, "/subscriptions/{$metered->id}/delete");

        $response = $this->postJson($path);

        self::assertSame([502, MeteredGates::DELETE_UNSURE_CUSTOMER], [$response->getStatusCode(), $this->decode($response)['message']]);

        FakeProvider::$onCall = null;
        FakeProvider::$unanswered = [];
        // Past the backoff its silence put its server in.
        Carbon::setTestNow(now()->addMinutes(11));
        self::assertSame(204, $this->postJson($path)->getStatusCode(), 'asked again, it is gone');
        self::assertNull(Subscription::query()->find($metered->id));
    }

    // --- the counters and the device limit ---

    public function testCountersThePanelResetWithoutAnAnswerDoNotStopThePeriodNorGiveItsTrafficTwice(): void
    {
        // 27 of its 30 GB used, and a renewed period of 50 GB begins now: the 3 GB left are all it carries.
        $this->service->forceFill(['download_bytes' => 27 * self::GB, 'period_ends_at' => now()->subMinute(), 'next_period_bytes' => 50 * self::GB])->save();
        FakeProvider::mirror($this->service);
        FakeProvider::$unanswered = [$this->server->id => ['resetClientTraffic']];
        $left = $this->service->remainingBytes();

        $this->service(ProvisioningService::class)->startNextPeriod($this->service);

        self::assertSame([null, $left, 0], [$this->service->refresh()->period_ends_at, $this->service->traffic_limit_bytes, $this->service->usedBytes()]);
        self::assertSame(['ali_1'], FakeProvider::$trafficReset, 'reset once');
    }

    /** @param bool $done Whether the panel did the reset it gave no answer of */
    #[TestWith([true], 'the reset done')]
    #[TestWith([false], 'the reset never done')]
    public function testAPeriodWhoseResetNobodyCanSayWasDoneBeginsWithWhatWasLeftOnTheNextTry(bool $done): void
    {
        $this->service->forceFill(['download_bytes' => 27 * self::GB, 'period_ends_at' => now()->subMinute(), 'next_period_bytes' => 50 * self::GB])->save();
        FakeProvider::mirror($this->service);
        $left = $this->service->remainingBytes();
        // The answer lost, and the panel silent from then on.
        $silent = false;
        FakeProvider::$onCall = static function (int $server, string $call) use (&$silent, $done): void {
            if ($silent || (!$done && $call === 'resetClientTraffic')) {
                $silent = true;
                throw new ConnectionException(ConnectionFailure::Timeout, 'Connection timed out');
            }
            $silent = $call === 'resetClientTraffic';
        };
        FakeProvider::$unanswered = [$this->server->id => ['resetClientTraffic']];
        try {
            $this->service(ProvisioningService::class)->startNextPeriod($this->service);
            self::fail('The period began though nobody could say its counters were reset.');
        } catch (ConnectionException) {
        }

        FakeProvider::$onCall = null;
        FakeProvider::$unanswered = [];
        $this->service(ProvisioningService::class)->startNextPeriod($this->service->refresh());

        self::assertSame([null, $left, 0], [$this->service->refresh()->period_ends_at, $this->service->traffic_limit_bytes, $this->service->usedBytes()], 'the 3 GB left, not the whole quota the emptied counters show');
    }

    public function testADeviceMoreThePanelTookWithoutAnAnswerIsDeliveredOnce(): void
    {
        $order = $this->service(OrderService::class)->openExtra($this->ali, $this->service, ExtraKind::Devices, 1, '50000');
        $this->cardPayment($order, $this->cardMethod(), ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        $order->forceFill(['status' => OrderStatus::Paid])->save();
        FakeProvider::$unanswered = [$this->server->id => ['updateClient']];

        $this->service(OrderService::class)->deliver($order->refresh());

        self::assertSame([OrderStatus::Fulfilled, 3], [$order->refresh()->status, $this->service->refresh()->ip_limit], (string) $order->notes);
        self::assertSame(3, FakeProvider::$clients[$this->server->id]['ali_1']->ipLimit);
        self::assertCount(1, FakeProvider::$updated);
    }

    // --- a new client ---

    public function testAClientMadeWithoutAnAnswerWithFewerDaysThanAskedIsNotSoldAsWhole(): void
    {
        $server = $this->sellingServer('Paris');
        $logs = $this->logs();
        // The panel makes it with 10 of its 30 days, and the answer is lost.
        FakeProvider::$unanswered = [$server->id => ['createClient']];
        FakeProvider::$onCall = static function (int $on, string $call, ?string $name) use ($server): void {
            $made = $call === 'findClient' ? FakeProvider::$clients[$server->id][$name] ?? null : null;
            if ($made !== null) {
                FakeProvider::put($server, new ClientInfo($made->name, true, totalBytes: $made->totalBytes, expiry: Expiry::afterFirstUse(10 * 86400), subscriptionUrl: $made->subscriptionUrl, ipLimit: $made->ipLimit));
            }
        };

        $plan = $this->plan([], $server);
        $this->wallet($this->ali, $plan->price);
        $order = $this->service(OrderService::class)->openPurchase($this->ali, $plan, $server);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        self::assertSame([OrderStatus::Failed, null], [$order->refresh()->status, $order->subscription_id]);
        self::assertTrue($logs->hasWarningThatContains('has a client'));
    }

    private function rotate(): ResponseInterface
    {
        $this->bearer($this->customerSession($this->ali));

        return $this->postJson($this->storeApi($this->website(), "/subscriptions/{$this->service->id}/rotate-link"));
    }

    private function switch(string $to): ResponseInterface
    {
        return $this->postJson("/api/admin/subscriptions/{$this->service->id}/{$to}", []);
    }

    private function deleteIt(): ResponseInterface
    {
        return $this->postJson("/api/admin/subscriptions/{$this->service->id}/delete", []);
    }

    /** Whether its client is switched on on its panel. */
    private function onPanel(): bool
    {
        return FakeProvider::$clients[$this->server->id]['ali_1']->enabled;
    }
}
