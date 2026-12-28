<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Core\Http\ErrorHandler;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\ConfigFile;
use App\Modules\Settings\Services\Settings;
use App\Modules\Store\Exceptions\QrCardUnavailableException;
use App\Modules\Store\Models\Website;
use App\Modules\Store\Services\CustomerSubscriptions;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Qr\QrBackground;
use App\Modules\Telegram\Qr\QrCard;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Http\Message\ResponseInterface;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * A service's QR card, as the bot sends it with a delivery: the customer's own service with a link alone, never cached;
 * a config's card among those the customer opened — handed over, or inside the link as `GET …/configs` last read them —;
 * a 503 when the server cannot draw it (or has no such config), and 30 a minute at most.
 */
#[RequiresPhpExtension('gd')]
final class StoreQrTest extends HttpTestCase
{
    private Website $website;

    private User $customer;

    private Server $server;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-08 12:00:00');
        $this->telegram();
        $this->website = $this->website();
        $this->customer = $this->customer();
        $this->server = $this->sellingServer();
        $this->plan = $this->plan([], $this->server);
        $this->bearer($this->customerSession($this->customer));
    }

    public function testTheirServiceIsItsLinkDrawnOnTheShopsCard(): void
    {
        $subscription = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1');

        $response = $this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}/qr"));

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['image/jpeg', 'private, no-cache'], [$response->getHeaderLine('Content-Type'), $response->getHeaderLine('Cache-Control')]);
        $size = getimagesizefromstring((string) $response->getBody());
        self::assertNotFalse($size);
        self::assertSame(['image/jpeg', 1024, 1024], [$size['mime'], $size[0], $size[1]], "the shipped background's card, as the bot sends it");
        self::assertSame([], $this->telegram()->calls(), 'nothing sent in Telegram');
    }

    public function testAnothersServiceOrOneWithoutALinkIsA404(): void
    {
        $theirs = $this->subscription($this->customer(['telegram_id' => 7272]), $this->plan, $this->server, 'reza_1');
        $deleted = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1', ['status' => SubscriptionStatus::Deleted]);

        foreach ([$theirs, $deleted] as $subscription) {
            $response = $this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}/qr"));
            self::assertSame([404, ErrorHandler::NOT_FOUND], [$response->getStatusCode(), $this->decode($response)['message']], $subscription->remote_name);
        }
    }

    public function testAConfigsCardIsThatConfigDrawnOnTheShopsCard(): void
    {
        $server = $this->sellingServer('Rome', ['meta' => ['delivery' => 'both']]);
        $subscription = $this->subscription($this->customer, $this->plan, $server, 'ali_1', ['configs' => [
            'vless://0d1f-uuid@de.example.com:443?security=reality#Rome%20VLESS',
            'trojan://secret@de.example.com:8443#Rome%20Trojan',
        ]]);
        $card = function (string $query) use ($subscription): string {
            $response = $this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}/qr{$query}"));
            self::assertSame(200, $response->getStatusCode(), $query . ': ' . $response->getBody());
            self::assertSame(['image/jpeg', 'private, no-cache'], [$response->getHeaderLine('Content-Type'), $response->getHeaderLine('Cache-Control')]);

            return (string) $response->getBody();
        };

        $link = $card('');
        $first = $card('?config=0');
        $second = $card('?config=1');

        foreach ([$first, $second] as $config) {
            $size = getimagesizefromstring($config);
            self::assertNotFalse($size);
            self::assertSame(['image/jpeg', 1024, 1024], [$size['mime'], $size[0], $size[1]], "the shipped background's card, as the link's");
        }
        self::assertCount(3, array_unique([$link, $first, $second]), 'each its own code');
    }

    public function testAFilesCardIsItsTextDrawn(): void
    {
        $server = $this->sellingServer('Oslo', ['meta' => ['delivery' => 'configs']]);
        $text = "[Interface]\nPrivateKey = bm90LWEtcmVhbC1rZXk=\n";
        $subscription = $this->subscription($this->customer, $this->plan, $server, 'ali_1', ['subscription_url' => null, 'configs' => [ConfigFile::line('ali_1.conf', $text), 'conf://AAAA#broken.conf', ConfigFile::line('long.conf', str_repeat('a', QrCard::FILE_TEXT_MOST)), ConfigFile::line('most.conf', str_repeat('a', QrCard::FILE_TEXT_MOST - 1))]]);

        $response = $this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}/qr?config=0"));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame($this->service(QrCard::class)->renderFile($text), (string) $response->getBody(), 'what its app scans: never the line that carries it');

        // No whole file; and, its line break with it, a byte longer than a phone scans off the card.
        foreach ([1, 2] as $index) {
            $none = $this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}/qr?config={$index}"));
            self::assertSame([503, QrCardUnavailableException::FILE, null], [$none->getStatusCode(), $this->decode($none)['message'], $this->decode($none)['errors'] ?? null], "config {$index}");
        }
        self::assertSame(200, $this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}/qr?config=3"))->getStatusCode(), 'the longest');
    }

    public function testNoConfigAtThePlaceOrOneTooLongForACodeIsA503AndCounts(): void
    {
        $configsServer = $this->sellingServer('Paris', ['meta' => ['delivery' => 'configs']]);
        $long = 'vless://0d1f-uuid@de.example.com:443?type=xhttp&extra=' . str_repeat('a', 3000) . '#long';
        $subscription = $this->subscription($this->customer, $this->plan, $configsServer, 'ali_1', ['subscription_url' => null, 'configs' => ['trojan://secret@de.example.com:8443#Paris', $long]]);
        $unread = $this->subscription($this->customer, $this->plan, $configsServer, 'ali_2', ['subscription_url' => null]);
        // The configs inside its link switched off by the owner: what it keeps of them is offered no more.
        $linkOnly = $this->subscription($this->customer, $this->plan, $this->sellingServer('Berlin', ['meta' => ['link_configs' => false]]), 'ali_3', ['configs' => ['trojan://secret@de.example.com:8443#Berlin']]);
        // None at the place: said under `config`, for a client to read the configs again — one too long is no such word.
        $refused = function (Subscription $service, string $query, string $message = QrCardUnavailableException::CONFIG_GONE): void {
            $response = $this->get($this->storeApi($this->website, "/subscriptions/{$service->id}/qr{$query}"));
            $body = $this->decode($response);
            $field = $message === QrCardUnavailableException::CONFIG_GONE ? ['config' => [$message]] : null;
            self::assertSame([503, $message, $field], [$response->getStatusCode(), $body['message'], $body['errors'] ?? null], "{$service->remote_name}{$query}");
        };

        $refused($subscription, '?config=1', QrCardUnavailableException::CONFIG);
        $refused($subscription, '?config=2');
        $refused($unread, '?config=0');
        $refused($linkOnly, '?config=0');
        $this->unchecked();
        $refused($subscription, '?config=first');

        foreach (range(6, CustomerSubscriptions::QR_CARDS) as $n) {
            $refused($subscription, '?config=' . (2 + $n));
        }
        $response = $this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}/qr?config=0"));
        self::assertSame([429, '60'], [$response->getStatusCode(), $response->getHeaderLine('Retry-After')], 'every card asked counts, a config the service has not among them');
    }

    public function testAConfigInsideTheLinkIsDrawnFromTheListTheCustomerOpened(): void
    {
        $trojan = 'trojan://secret@de.example.com:8443#Berlin%20Trojan';
        $subscription = $this->mirrored($this->subscription($this->customer, $this->plan, $this->server, 'ali_1'));
        FakeProvider::$configs[$this->server->id]['ali_1'] = ['vless://0d1f-uuid@de.example.com:443#Berlin', $trojan];
        $card = fn(): ResponseInterface => $this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}/qr?config=1"));

        $none = $card();
        self::assertSame([503, QrCardUnavailableException::CONFIG_GONE], [$none->getStatusCode(), $this->decode($none)['message']], 'none opened yet: none to draw');

        self::assertSame(200, $this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}/configs"))->getStatusCode());
        FakeProvider::$configs[$this->server->id]['ali_1'] = ['vless://0d1f-uuid@de.example.com:443#Berlin'];
        $response = $card();

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame($this->service(QrCard::class)->render($trojan), (string) $response->getBody(), 'the second of the list shown, though its panel has one config now');
        self::assertSame(['ali_1'], FakeProvider::$configsAsked, 'a card asks the panel nothing');
    }

    public function testANewLinkLeavesNoConfigInsideTheOldOneToDraw(): void
    {
        $subscription = $this->mirrored($this->subscription($this->customer, $this->plan, $this->server, 'ali_1'));
        $path = $this->storeApi($this->website, "/subscriptions/{$subscription->id}");
        self::assertSame(200, $this->get("{$path}/configs")->getStatusCode());
        self::assertSame(200, $this->get("{$path}/qr?config=0")->getStatusCode(), 'drawn from the list opened');

        self::assertSame(200, $this->postJson("{$path}/rotate-link")->getStatusCode());
        $response = $this->get("{$path}/qr?config=0");

        self::assertSame([503, ['config' => [QrCardUnavailableException::CONFIG_GONE]]], [$response->getStatusCode(), $this->decode($response)['errors'] ?? null], 'the old link\'s configs dropped with it: read them again');
    }

    public function testTheLinksCardOfAServiceHandedNoLinkIsA404ItsConfigsCardsAreNot(): void
    {
        $configsServer = $this->sellingServer('Paris', ['meta' => ['delivery' => 'configs']]);
        $subscription = $this->subscription($this->customer, $this->plan, $configsServer, 'ali_1', ['configs' => ['trojan://secret@de.example.com:8443#Paris']]);
        $deleted = $this->subscription($this->customer, $this->plan, $configsServer, 'ali_2', ['status' => SubscriptionStatus::Deleted, 'configs' => ['trojan://secret@de.example.com:8443#Paris']]);

        $response = $this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}/qr"));
        self::assertSame([404, ErrorHandler::NOT_FOUND], [$response->getStatusCode(), $this->decode($response)['message']], 'its server hands no link: a link it keeps has no card');
        self::assertSame(200, $this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}/qr?config=0"))->getStatusCode());

        $response = $this->get($this->storeApi($this->website, "/subscriptions/{$deleted->id}/qr?config=0"));
        self::assertSame([404, ErrorHandler::NOT_FOUND], [$response->getStatusCode(), $this->decode($response)['message']], 'gone from its panel: none of its configs works');
    }

    public function testACardTheServerCannotDrawIsA503(): void
    {
        $subscription = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1');
        $this->unreadableBackground();

        $response = $this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}/qr"));

        self::assertSame([503, QrCardUnavailableException::MESSAGE], [$response->getStatusCode(), $this->decode($response)['message']]);
    }

    public function testACustomerAsksForThirtyCardsAMinuteAtMost(): void
    {
        $subscription = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1');
        // Each card refused at once, rather than drawn: the window counts what is asked.
        $this->unreadableBackground();
        $card = fn(): ResponseInterface => $this->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}/qr"));
        foreach (range(1, CustomerSubscriptions::QR_CARDS) as $n) {
            self::assertSame(503, $card()->getStatusCode(), "card {$n}");
        }

        $response = $card();

        self::assertSame([429, '60'], [$response->getStatusCode(), $response->getHeaderLine('Retry-After')]);
        Carbon::setTestNow(now()->addMinute());
        self::assertSame(503, $card()->getStatusCode(), 'the minute over');
    }

    public function testSignedInOnly(): void
    {
        $subscription = $this->subscription($this->customer, $this->plan, $this->server, 'ali_1');
        $this->bearer(null);

        self::assertSame(401, $this->unchecked()->get($this->storeApi($this->website, "/subscriptions/{$subscription->id}/qr"))->getStatusCode());
    }

    /** The bot's own background, as the uploads folder keeps one: bytes GD cannot read, so no card can be drawn. */
    private function unreadableBackground(): void
    {
        $dir = (string) $this->app()->container()->get('qr.backgrounds');
        mkdir($dir);
        file_put_contents("{$dir}/background.png", 'not a picture');
        $this->service(Settings::class)->set(QrBackground::KEY, 'background.png');
    }
}
