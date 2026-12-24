<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Core\Support\Files;
use App\Modules\Auth\Services\SignInThrottle;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\HttpTestCase;

/**
 * A host on IPv6 is handed a whole /64 and may send each try from another address of it: counted address by address,
 * it would never wait — and would leave a file behind in the throttle's folder for every try, until a shared host's
 * file quota ran out. An IPv6 address is counted by its /64; an IPv4 address — mapped into IPv6 too — by itself.
 */
final class SignInThrottleAddressesTest extends HttpTestCase
{
    private const WAY = 'link';

    public function testOneIpv6NetworkIsOneCountHoweverManyAddressesItTriesFrom(): void
    {
        $throttle = $this->service(SignInThrottle::class);
        for ($i = 1; $i <= SignInThrottle::MAX_ATTEMPTS; $i++) {
            $throttle->failed(self::WAY, self::from(sprintf('2001:db8:5:7:%x:%x::1', $i, 0xffff - $i)));
        }

        foreach (['2001:db8:5:7:ffff::42', '2001:DB8:5:7::', '2001:0db8:0005:0007:0:0:0:1', '2001:db8:5:7::198.51.100.7'] as $same) {
            self::assertGreaterThan(0, $throttle->wait(self::WAY, self::from($same)), "{$same}: any address of that /64 waits, however it is written");
        }
        self::assertSame(0, $throttle->wait(self::WAY, self::from('2001:db8:5:8::1')), 'the next /64 is someone else');
        self::assertCount(1, Files::in((string) $this->app()->container()->get('throttle.path'), '.json'), 'one count, one file');
    }

    /** Nobody buys another count with a header: without a proxy the shop trusts, X-Forwarded-For and its kin name nobody. */
    public function testAnAddressAClientWritesOfItselfIsNoOther(): void
    {
        $throttle = $this->service(SignInThrottle::class);
        for ($i = 1; $i <= SignInThrottle::MAX_ATTEMPTS; $i++) {
            $claimed = "198.51.100.{$i}";
            $throttle->failed(self::WAY, self::from('203.0.113.20')->withHeader('X-Forwarded-For', $claimed)->withHeader('X-Real-IP', $claimed)->withHeader('CF-Connecting-IP', $claimed)->withHeader('Forwarded', "for={$claimed}"));
        }

        self::assertGreaterThan(0, $throttle->wait(self::WAY, self::from('203.0.113.20')->withHeader('X-Forwarded-For', '198.51.100.200')), 'the connection\'s address waits, whatever it says of itself');
        self::assertSame(0, $throttle->wait(self::WAY, self::from('198.51.100.1')), 'and nobody it named is locked out');
    }

    public function testIpv4AddressesAreCountedOneByOneMappedOrNot(): void
    {
        $throttle = $this->service(SignInThrottle::class);
        for ($i = 1; $i <= SignInThrottle::MAX_ATTEMPTS; $i++) {
            $throttle->failed(self::WAY, self::from('::ffff:198.51.100.7'));
        }

        self::assertGreaterThan(0, $throttle->wait(self::WAY, self::from('::ffff:198.51.100.7')));
        self::assertSame(0, $throttle->wait(self::WAY, self::from('::ffff:198.51.100.8')), 'mapped IPv4 addresses share no /64');
        self::assertSame(0, $throttle->wait(self::WAY, self::from('198.51.100.8')));
    }

    public function testAWebsitesAddressTakesMoreFailuresThanAPanelsForTheManyCustomersBehindOneOnAMobileNetwork(): void
    {
        $throttle = $this->service(SignInThrottle::class);
        for ($i = 1; $i <= SignInThrottle::MAX_ATTEMPTS; $i++) {
            $throttle->failed(self::WAY, self::from('203.0.113.9'));
            $throttle->failed(SignInThrottle::WEBSITE, self::from('203.0.113.9'));
        }

        self::assertGreaterThan(0, $throttle->wait(self::WAY, self::from('203.0.113.9')), "a panel's way in waits");
        self::assertSame(0, $throttle->wait(SignInThrottle::WEBSITE, self::from('203.0.113.9')), 'a website still takes tries from a carrier\'s shared address');
        for ($i = SignInThrottle::MAX_ATTEMPTS + 1; $i <= SignInThrottle::WEBSITE_ATTEMPTS; $i++) {
            $throttle->failed(SignInThrottle::WEBSITE, self::from('203.0.113.9'));
        }
        self::assertGreaterThan(0, $throttle->wait(SignInThrottle::WEBSITE, self::from('203.0.113.9')), 'until its own count is spent');
    }

    private static function from(string $address): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/api/agent/auth/link', ['REMOTE_ADDR' => $address]);
    }
}
