<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\ServerService;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceConfigs;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;

/**
 * «کانفیگ‌های داخل لینک»: a server that hands its customers the subscription link lets them open the configs inside it,
 * each with its own link and QR code — unless the owner switched it off, its connector gives none, or the service does
 * not run. They are read from the panel only when the customer opens them, never on a look or the sync, and kept on the
 * row: what a config picked from the list is found in is the list as the row holds it after the read. Configs a server
 * hands over are offered as before. The purchase message and the service as handed over (Deliverable) never carry them.
 */
final class LinkConfigsTest extends DatabaseTestCase
{
    private const VLESS = 'vless://b1c0e3f4-1234-4abc-8def-0123456789ab@de.example.com:443?type=tcp#Berlin-VLESS';
    private const TROJAN = 'trojan://secret@de.example.com:8443#Berlin-Trojan';
    private const OLD = 'vless://00000000-0000-4000-8000-000000000000@old.example.com:443#Old';

    private User $ali;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-11 12:00:00');
        $this->fakePanel();
        $this->ali = $this->customer(['username' => 'ali']);
    }

    public function testTheConfigsInsideALinkAreOfferedWhereTheLinkIsHandedAndTheOwnerLeftThemOn(): void
    {
        $cases = [
            'the link' => [Delivery::Subscription, null, true, true],
            'the link, the option kept on' => [Delivery::Subscription, true, true, true],
            'the link, the option switched off' => [Delivery::Subscription, false, false, false],
            'the link and the username and password' => [Delivery::SubscriptionCredentials, null, true, true],
            'configs handed over' => [Delivery::Configs, false, true, false],
            'the link and configs handed over' => [Delivery::Both, false, true, false],
            'the username and password alone' => [Delivery::Credentials, null, false, false],
        ];
        foreach ($cases as $why => [$delivery, $option, $offered, $inside]) {
            $server = $this->linkServer($why, $delivery, $option);
            $service = $this->subscription($this->ali, $this->plan([], $server), $server, 'c_' . md5($why));

            self::assertSame([$offered, $inside], [$this->configs()->offered($service), $this->configs()->insideLink($service)], $why);
        }
        self::assertTrue($this->fakeServer('Plain')->linkConfigs(), 'a server saved before the option has it on');
    }

    public function testTheConfigsInsideALinkAreNotOfferedOnAConnectorWithoutThemOrForAServiceThatDoesNotRun(): void
    {
        $server = $this->linkServer('Berlin', Delivery::Subscription);
        $plan = $this->plan([], $server);
        $ended = $this->subscription($this->ali, $plan, $server, 'ali_1', ['status' => SubscriptionStatus::Expired, 'expires_at' => now()->subDay()]);
        $off = $this->subscription($this->ali, $plan, $server, 'ali_2', ['status' => SubscriptionStatus::Disabled, 'disabled_at' => now()]);
        $gone = $this->subscription($this->ali, $plan, $server, 'ali_3', ['status' => SubscriptionStatus::Deleted, 'ended_at' => now()]);
        foreach (['ended' => $ended, 'switched off' => $off, 'gone' => $gone] as $why => $service) {
            self::assertFalse($this->configs()->offered($service), "{$why}: a panel may give such a client notice configs");
        }

        $linkless = $this->subscription($this->ali, $plan, $server, 'ali_6', ['subscription_url' => null]);
        self::assertFalse($this->configs()->offered($linkless), 'no link handed: nothing to look inside');

        $running = $this->subscription($this->ali, $plan, $server, 'ali_4');
        FakeProvider::$capabilities = new Capabilities(inbounds: true, linkRotation: true, ipLimit: true);
        self::assertFalse($this->configs()->offered($running), 'its connector gives no configs');

        $handed = $this->linkServer('Paris', Delivery::Configs);
        $stopped = $this->subscription($this->ali, $this->plan([], $handed), $handed, 'ali_5', ['status' => SubscriptionStatus::Disabled, 'disabled_at' => now(), 'configs' => [self::OLD]]);
        self::assertTrue($this->configs()->offered($stopped), 'handed configs as before: shown while the service is not gone, whatever the connector says now');
    }

    public function testOpeningTheConfigsInsideALinkReadsThePanelAndKeepsThem(): void
    {
        $server = $this->linkServer('Berlin', Delivery::Subscription);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan([], $server), $server, 'ali_1'));
        FakeProvider::$configs[$server->id]['ali_1'] = [self::VLESS, self::TROJAN];

        self::assertSame([self::VLESS, self::TROJAN], $this->configs()->opened($service));
        self::assertSame([self::VLESS, self::TROJAN], $service->refresh()->configs, 'kept on the row');
        self::assertSame([self::VLESS, self::TROJAN], $this->configs()->kept($service), 'a config picked from the list is found in it');
        self::assertNull($service->deliverable()->configs, 'never handed over: the purchase message and the service as handed over carry none');

        FakeProvider::$configs[$server->id]['ali_1'] = [self::TROJAN];
        self::assertSame([self::TROJAN], $this->configs()->opened($service), 'read again at each opening');
        self::assertSame(['ali_1', 'ali_1'], FakeProvider::$configsAsked);
    }

    public function testALookOrTheConfigsKeptAskThePanelNothingMore(): void
    {
        $server = $this->linkServer('Berlin', Delivery::Subscription);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan([], $server), $server, 'ali_1', ['configs' => [self::OLD]]));

        $this->service(ProvisioningService::class)->look($service);
        self::assertSame([self::OLD], $this->configs()->kept($service));

        self::assertSame([], FakeProvider::$configsAsked, 'the service\'s screen and a config picked ask the panel nothing more than before');
    }

    public function testWhatIsShownIsTheRowsListWhenTheRowDidNotTakeTheRead(): void
    {
        $server = $this->linkServer('Berlin', Delivery::Subscription);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan([], $server), $server, 'ali_1', ['configs' => [self::OLD]]));
        FakeProvider::$configs[$server->id]['ali_1'] = [self::VLESS];
        // Another change holds the service: the read is not kept, and the list shown is the row's.
        $service->forceFill(['lease_token' => str_repeat('a', 32), 'leased_until' => now()->addMinute()])->save();

        self::assertSame([self::OLD], $this->configs()->opened($service), 'never the fresh list the row did not take: a config picked would not be found');
        self::assertSame([self::OLD], $service->refresh()->configs);
        self::assertSame(['ali_1'], FakeProvider::$configsAsked, 'not read again: the hold would refuse it the same');
    }

    public function testARowWrittenWhileThePanelIsReadIsReadOnceMoreSoAFirstOpeningStillShowsThem(): void
    {
        $server = $this->linkServer('Berlin', Delivery::Subscription);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan([], $server), $server, 'ali_1'));
        FakeProvider::$configs[$server->id]['ali_1'] = [self::VLESS];
        // The page's own look writes the row a second later, while the configs are first read.
        $wrote = false;
        FakeProvider::$onCall = static function (int $id, string $call) use ($service, &$wrote): void {
            if ($call === 'configsOf' && !$wrote) {
                $wrote = true;
                Carbon::setTestNow(now()->addSecond());
                Subscription::query()->whereKey($service->id)->update(['updated_at' => now()]);
            }
        };

        self::assertSame([self::VLESS], $this->configs()->opened($service), 'read again from the row as it is now, and kept');
        self::assertSame([self::VLESS], $service->refresh()->configs);
        self::assertSame(['ali_1', 'ali_1'], FakeProvider::$configsAsked, 'one more read, no more');
    }

    public function testAServiceMovedWhileThePanelIsReadIsNotReadAgainFromTheOldPanel(): void
    {
        $server = $this->linkServer('Berlin', Delivery::Subscription);
        $paris = $this->linkServer('Paris', Delivery::Subscription);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan([], [$server, $paris]), $server, 'ali_1'));
        FakeProvider::$configs[$server->id]['ali_1'] = [self::OLD];
        // A move onto Paris, under the same client name, finishes while Berlin is read.
        $moved = false;
        FakeProvider::$onCall = static function (int $id, string $call) use ($service, $paris, &$moved): void {
            if ($call === 'configsOf' && !$moved) {
                $moved = true;
                Carbon::setTestNow(now()->addSecond());
                Subscription::query()->whereKey($service->id)->update(['server_id' => $paris->id, 'configs' => null, 'updated_at' => now()]);
            }
        };

        self::assertNull($this->configs()->opened($service), 'none kept on the moved row: never the old panel\'s');
        self::assertNull($service->refresh()->configs);
        self::assertSame(['ali_1'], FakeProvider::$configsAsked, 'the old panel asked once, not again');
    }

    public function testAFailedReadShowsTheConfigsKeptAndAPanelLeftAloneIsNotAsked(): void
    {
        $server = $this->linkServer('Berlin', Delivery::Subscription);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan([], $server), $server, 'ali_1', ['configs' => [self::OLD]]));
        FakeProvider::$failing[$server->id] = ['configsOf' => ConnectionFailure::Timeout];
        $logs = $this->logs();

        self::assertSame([self::OLD], $this->configs()->opened($service));
        self::assertTrue($logs->hasWarningThatContains('Could not read the config links of service #' . $service->id));

        $never = $this->subscription($this->ali, $this->plan([], $server), $server, 'ali_2');
        self::assertNull($this->configs()->opened($never), 'none ever read: none to show');

        $resting = $this->linkServer('Paris', Delivery::Subscription, null, ['last_error' => 'Connection timed out', 'last_checked_at' => now()]);
        $left = $this->subscription($this->ali, $this->plan([], $resting), $resting, 'ali_3', ['configs' => [self::OLD]]);
        FakeProvider::$configsAsked = [];
        self::assertSame([self::OLD], $this->configs()->opened($left));
        self::assertSame([], FakeProvider::$configsAsked, 'a panel being left alone after a failure is not asked');
    }

    public function testHandedConfigsAreOpenedAsBefore(): void
    {
        $server = $this->linkServer('Berlin', Delivery::Configs);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan([], $server), $server, 'ali_1', ['configs' => [self::OLD]]));
        FakeProvider::$configs[$server->id]['ali_1'] = [self::VLESS];

        self::assertSame([self::OLD], $this->configs()->opened($service), 'the kept ones: a look reads them again');
        self::assertSame([], FakeProvider::$configsAsked);

        $empty = $this->mirrored($this->subscription($this->ali, $this->plan([], $server), $server, 'ali_2'));
        FakeProvider::$configs[$server->id]['ali_2'] = [self::TROJAN];
        self::assertSame([self::TROJAN], $this->configs()->opened($empty), 'none kept: read once');
    }

    public function testTheServerFormKeepsTheOption(): void
    {
        $fields = array_column($this->service(ServerService::class)->drivers()[0]['fields'] ?? [], null, 'name');

        self::assertArrayHasKey('link_configs', $fields, 'beside «تحویل سرویس» in the server form, the panel\'s and the bot\'s alike');
        self::assertSame(['کانفیگ‌های داخل لینک', true], [$fields['link_configs']['label'] ?? null, $fields['link_configs']['advanced'] ?? null]);
    }

    /**
     * A server on the fake panel delivering as said, its «کانفیگ‌های داخل لینک» as `$option` (null: never saved).
     *
     * @param array<string, mixed> $overrides
     */
    private function linkServer(string $name, Delivery $delivery, ?bool $option = null, array $overrides = []): Server
    {
        $meta = ['delivery' => $delivery->value] + ($option === null ? [] : ['link_configs' => $option]);
        $server = $this->fakeServer($name, $overrides + ['meta' => $meta]);
        $this->inbound($server, '1');

        return $server;
    }

    private function configs(): ServiceConfigs
    {
        return $this->service(ServiceConfigs::class);
    }
}
