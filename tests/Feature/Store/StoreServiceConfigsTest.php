<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Core\Http\ErrorHandler;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Models\Server;
use App\Modules\Store\Exceptions\ConfigsUnavailableException;
use App\Modules\Store\Models\Website;
use App\Modules\Store\Services\CustomerSubscriptions;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * A service's configs opened one by one on the website (`GET …/configs`): those its server hands over as kept, or the
 * ones inside the link it hands read from its panel at each opening and kept — the panel failing, the ones kept, none
 * kept a 503 —; what a service offers said with it (`configs_offered`, `configs_inside_link`); another's or one gone a
 * 404, one offering none a 422; each opening counted with the customer's refreshes.
 */
final class StoreServiceConfigsTest extends HttpTestCase
{
    private const VLESS = 'vless://b1c0e3f4-1234-4abc-8def-0123456789ab@de.example.com:443?type=tcp#Berlin-VLESS';
    private const TROJAN = 'trojan://secret@de.example.com:8443#Berlin-Trojan';
    private const OLD = 'vless://00000000-0000-4000-8000-000000000000@old.example.com:443#Old';

    private Website $website;

    private User $customer;

    private Server $server;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-11 12:00:00');
        $this->telegram();
        $this->website = $this->website();
        $this->customer = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer('Berlin');
        $this->plan = $this->plan([], $this->server);
        $this->bearer($this->customerSession($this->customer));
    }

    public function testWhatAServiceOffersToOpenFollowsItsServer(): void
    {
        $off = $this->sellingServer('Vienna', ['meta' => ['link_configs' => false]]);
        $configs = $this->sellingServer('Paris', ['meta' => ['delivery' => 'configs']]);
        $both = $this->sellingServer('Rome', ['meta' => ['delivery' => 'both']]);
        $credentials = $this->sellingServer('Oslo', ['meta' => ['delivery' => 'credentials']]);
        $linkCredentials = $this->sellingServer('Bern', ['meta' => ['delivery' => 'subscription_credentials']]);
        $this->subscription($this->customer, $this->plan, $this->server, 'link');
        $this->subscription($this->customer, $this->plan, $this->server, 'link_ended', ['status' => SubscriptionStatus::Expired]);
        $this->subscription($this->customer, $this->plan, $off, 'link_off', ['configs' => [self::OLD]]);
        $this->subscription($this->customer, $this->plan, $configs, 'configs', ['configs' => [self::OLD]]);
        $this->subscription($this->customer, $this->plan, $configs, 'configs_ended', ['status' => SubscriptionStatus::Expired]);
        $this->subscription($this->customer, $this->plan, $configs, 'configs_gone', ['status' => SubscriptionStatus::Deleted]);
        $this->subscription($this->customer, $this->plan, $both, 'both');
        $this->subscription($this->customer, $this->plan, $credentials, 'credentials');
        $this->subscription($this->customer, $this->plan, $linkCredentials, 'link_credentials');
        $offers = fn(): array => array_map(
            static fn(array $row): array => [$row['configs_offered'], $row['configs_inside_link']],
            array_column($this->decode($this->get($this->storeApi($this->website, '/subscriptions')))['subscriptions'], null, 'name'),
        );

        self::assertSame([
            'link_credentials' => [true, true],
            'credentials' => [false, false],
            'both' => [true, false],
            'configs_gone' => [false, false],
            'configs_ended' => [true, false],
            'configs' => [true, false],
            'link_off' => [false, false],
            'link_ended' => [false, false],
            'link' => [true, true],
        ], $offers(), 'inside the link while it runs and the owner left them on; handed over while not gone, as before');

        FakeProvider::$capabilities = new Capabilities(inbounds: true, linkRotation: true, ipLimit: true);
        $offered = $offers();
        self::assertSame([[false, false], [true, false]], [$offered['link'], $offered['configs']], 'a connector giving none: none inside the link, never said to be; handed ones as kept');
    }

    public function testOpeningTheConfigsInsideTheLinkReadsThePanelEachTime(): void
    {
        $subscription = $this->mirrored($this->subscription($this->customer, $this->plan, $this->server, 'ali_1'));
        FakeProvider::$configs[$this->server->id]['ali_1'] = [self::VLESS, self::TROJAN];
        $path = $this->storeApi($this->website, "/subscriptions/{$subscription->id}");

        self::assertSame([], FakeProvider::$configsAsked, 'not read with the service');
        self::assertNull($this->decode($this->get($path))['subscription']['configs'], 'never among what it hands over');

        self::assertSame(['configs' => [self::VLESS, self::TROJAN], 'inside_link' => true], $this->decode($this->get("{$path}/configs")));
        self::assertSame([self::VLESS, self::TROJAN], $subscription->refresh()->configs, 'kept: a card asked next is drawn from them');

        FakeProvider::$configs[$this->server->id]['ali_1'] = [self::TROJAN];
        self::assertSame([self::TROJAN], $this->decode($this->get("{$path}/configs"))['configs'], 'read again at each opening');
        self::assertSame(['ali_1', 'ali_1'], FakeProvider::$configsAsked);
        self::assertSame([], $this->telegram()->calls());
    }

    public function testHandedConfigsAreTheOnesKept(): void
    {
        $server = $this->sellingServer('Paris', ['meta' => ['delivery' => 'configs']]);
        $subscription = $this->mirrored($this->subscription($this->customer, $this->plan, $server, 'ali_1', ['subscription_url' => null, 'configs' => [self::OLD]]));
        FakeProvider::$configs[$server->id]['ali_1'] = [self::VLESS];

        self::assertSame(['configs' => [self::OLD], 'inside_link' => false], $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}/configs"))));
        self::assertSame([], FakeProvider::$configsAsked, 'a look at the service reads them again, as before');
    }

    public function testAnothersServiceOrOneGoneFromItsPanelIsA404(): void
    {
        $theirs = $this->subscription($this->customer(['telegram_id' => 7272]), $this->plan, $this->server, 'reza_1');
        $configs = $this->sellingServer('Paris', ['meta' => ['delivery' => 'configs']]);
        $gone = $this->subscription($this->customer, $this->plan, $configs, 'ali_1', ['status' => SubscriptionStatus::Deleted, 'configs' => [self::OLD]]);

        foreach ([$theirs, $gone] as $subscription) {
            $response = $this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}/configs"));
            self::assertSame([404, ErrorHandler::NOT_FOUND], [$response->getStatusCode(), $this->decode($response)['message']], $subscription->remote_name);
        }
    }

    public function testAServiceOfferingNoConfigsIsRefusedOnItsStatus(): void
    {
        $off = $this->sellingServer('Vienna', ['meta' => ['link_configs' => false]]);
        $credentials = $this->sellingServer('Oslo', ['meta' => ['delivery' => 'credentials']]);
        $refused = [
            'the owner switched them off' => $this->mirrored($this->subscription($this->customer, $this->plan, $off, 'ali_1', ['configs' => [self::OLD]])),
            'the username and password alone' => $this->mirrored($this->subscription($this->customer, $this->plan, $credentials, 'ali_2')),
            'ended' => $this->mirrored($this->subscription($this->customer, $this->plan, $this->server, 'ali_3', ['status' => SubscriptionStatus::Expired, 'configs' => [self::OLD]])),
        ];

        foreach ($refused as $why => $subscription) {
            $this->assertRefusedUnder('status', CustomerSubscriptions::NO_CONFIGS, $this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}/configs")), message: $why);
        }

        $running = $this->mirrored($this->subscription($this->customer, $this->plan, $this->server, 'ali_4'));
        FakeProvider::$capabilities = new Capabilities(inbounds: true, linkRotation: true, ipLimit: true);
        $this->assertRefusedUnder('status', CustomerSubscriptions::NO_CONFIGS, $this->get($this->storeApi($this->website, "/subscriptions/{$running->id}/configs")), message: 'its connector gives none');
        self::assertSame([], FakeProvider::$configsAsked);
    }

    public function testAPanelThatFailsShowsTheConfigsKeptAndNoneKeptIsA503(): void
    {
        $never = $this->mirrored($this->subscription($this->customer, $this->plan, $this->server, 'ali_1'));
        $kept = $this->mirrored($this->subscription($this->customer, $this->plan, $this->server, 'ali_2', ['configs' => [self::OLD]]));
        FakeProvider::$failing[$this->server->id] = ['configsOf' => ConnectionFailure::Timeout];

        $response = $this->get($this->storeApi($this->website, "/subscriptions/{$never->id}/configs"));
        self::assertSame([503, ConfigsUnavailableException::MESSAGE], [$response->getStatusCode(), $this->decode($response)['message']], 'none ever read: none to show — never an empty list');

        self::assertSame(['configs' => [self::OLD], 'inside_link' => true], $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$kept->id}/configs"))), 'the ones last read');
    }

    public function testWhatTheConfigsAreIsSaidAsTheRowStandsAfterTheRead(): void
    {
        $paris = $this->sellingServer('Paris', ['meta' => ['delivery' => 'configs']]);
        $moved = $this->mirrored($this->subscription($this->customer, $this->plan, $this->server, 'ali_1'));
        $stopped = $this->mirrored($this->subscription($this->customer, $this->plan, $this->server, 'ali_2'));
        // While Berlin is read, a move onto Paris — which hands its configs over — finishes and saves the ones it handed;
        // at the next read, that service is switched off.
        $reads = 0;
        FakeProvider::$onCall = static function (int $id, string $call) use ($moved, $stopped, $paris, &$reads): void {
            if ($call !== 'configsOf') {
                return;
            }
            Carbon::setTestNow(now()->addSecond());
            $change = ++$reads === 1 ? ['server_id' => $paris->id, 'configs' => json_encode([self::TROJAN])] : ['status' => SubscriptionStatus::Disabled->value];
            Subscription::query()->whereKey($reads === 1 ? $moved->id : $stopped->id)->update($change + ['updated_at' => now()]);
        };

        self::assertSame(['configs' => [self::TROJAN], 'inside_link' => false], $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$moved->id}/configs"))), 'the configs the move handed over, said to be handed');
        $this->assertRefusedUnder('status', CustomerSubscriptions::NO_CONFIGS, $this->get($this->storeApi($this->website, "/subscriptions/{$stopped->id}/configs")), message: 'switched off meanwhile: offered no more, never «none now»');
    }

    public function testEachOpeningCountsWithTheCustomersRefreshes(): void
    {
        $subscription = $this->mirrored($this->subscription($this->customer, $this->plan, $this->server, 'ali_1'));
        $path = $this->storeApi($this->website, "/subscriptions/{$subscription->id}");
        $half = intdiv(CustomerSubscriptions::REFRESHES, 2);
        foreach (range(1, $half) as $n) {
            self::assertSame(200, $this->postJson("{$path}/refresh")->getStatusCode(), "refresh {$n}");
        }
        foreach (range($half + 1, CustomerSubscriptions::REFRESHES) as $n) {
            self::assertSame(200, $this->get("{$path}/configs")->getStatusCode(), "opening {$n}");
        }
        $asked = FakeProvider::$configsAsked;

        $response = $this->get("{$path}/configs");

        self::assertSame([429, '60'], [$response->getStatusCode(), $response->getHeaderLine('Retry-After')]);
        self::assertSame('کانفیگ‌ها و اطلاعات سرویس را زیاد از سرور خوانده‌اید؛ ۱ دقیقه دیگر دوباره امتحان کنید.', $this->decode($response)['message'], 'in words of its own: the configs and the refreshes counted together');
        self::assertSame($asked, FakeProvider::$configsAsked, 'its panel not asked');
        $refused = $this->postJson("{$path}/refresh");
        self::assertSame([429, 'اطلاعات سرویس را زیاد به‌روز کرده‌اید؛ ۱ دقیقه دیگر دوباره امتحان کنید.'], [$refused->getStatusCode(), $this->decode($refused)['message']], 'nor read otherwise');

        Carbon::setTestNow(now()->addMinute());
        self::assertSame(200, $this->get("{$path}/configs")->getStatusCode(), 'the minute over');
    }

    public function testSignedInOnly(): void
    {
        $subscription = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1');
        $this->bearer(null);

        self::assertSame(401, $this->unchecked()->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}/configs"))->getStatusCode());
    }
}
