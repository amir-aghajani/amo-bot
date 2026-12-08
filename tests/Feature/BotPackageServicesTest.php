<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Handlers\ExtrasHandler;
use App\Modules\Telegram\Handlers\SubscriptionHandler;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Fakes\FakePackageDriver;
use Tests\Fakes\FakeProvider;

/**
 * A service on a server that sells fixed packages in the customer's bot: its screen offers no extra its panel does not
 * take — never traffic or devices, days only where its panel adds them —, and a renewal's message says nothing of the
 * traffic left, which its panel decides.
 */
final class BotPackageServicesTest extends BotTestCase
{
    private User $ali;
    private Server $server;
    private Plan $plan;
    private Subscription $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-08 12:00:00');
        $this->withoutQr();
        $this->fakePanel();
        $this->ali = $this->wallet($this->customer(['username' => 'ali']), '500000.00');
        $this->extrasOnSale();
    }

    protected function tearDown(): void
    {
        $this->service(ProviderRegistry::class)->unregister(FakePackageDriver::KEY);

        parent::tearDown();
    }

    public function testItsScreenOffersDaysAloneWhereItsPanelAddsThem(): void
    {
        $this->onPackages(addDays: true);

        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->service->id)));

        self::assertSame([ExtrasHandler::screenCallback($this->service->id, ExtraKind::Time)], $this->extraCallbacks());
    }

    public function testItsScreenOffersNoExtraWhereItsPanelAddsNoDays(): void
    {
        $this->onPackages(addDays: false);

        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->service->id)));

        self::assertSame([], $this->extraCallbacks(), 'no dead button');
    }

    public function testARenewalSaysNothingOfTheTrafficLeft(): void
    {
        $this->botSettings('renewal', ['carry_traffic' => true]);
        $this->onPackages(addDays: false);
        // More left than the renewal gave: on a terms server the message would say it was carried over.
        $renewal = $this->purchaseOrder($this->ali, $this->plan, $this->server, [
            'type' => OrderType::Renewal,
            'status' => OrderStatus::Fulfilled,
            'subscription_id' => $this->service->id,
            'given_bytes' => Traffic::GIGABYTE,
        ]);

        self::assertSame(self::text(BotText::Renewed, [
            'client' => 'ali_1',
            'plan' => $this->plan->name,
            'expires' => Messages::expiry($this->service->expires_at, $this->service->duration_hours),
            'remaining' => Messages::bytes(30 * Traffic::GIGABYTE),
            'leftover' => '',
        ]), $this->service(ServiceCard::class)->settledText($renewal));
    }

    /** The customer's service on a package server, its panel adding days or not. */
    private function onPackages(bool $addDays): void
    {
        $this->service(ProviderRegistry::class)->register(new FakePackageDriver($addDays));
        $this->server = $this->fakeServer('کانکتیکس', ['driver' => FakePackageDriver::KEY]);
        $this->inbound($this->server, 'gold', ['package_bytes' => 30 * Traffic::GIGABYTE, 'package_days' => 30, 'package_ip_limit' => 1]);
        $this->plan = $this->plan(on: $this->server);
        $this->service = $this->subscription($this->ali, $this->plan, $this->server, 'ali_1');
        FakeProvider::mirror($this->service);
    }

    /** @return list<string> The extras' buttons on the screen drawn last. */
    private function extraCallbacks(): array
    {
        return array_values(array_filter($this->callbacks(0), static fn(string $data): bool => str_starts_with($data, ExtrasHandler::PREFIX)));
    }
}
