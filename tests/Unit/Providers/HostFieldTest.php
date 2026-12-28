<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Core\Forms\Fields\FieldRefused;
use App\Core\Forms\FieldType;
use App\Modules\Providers\Drivers\XPanel\CustomerHost;
use App\Modules\Providers\Forms\ProxyHost;
use PHPUnit\Framework\TestCase;

/**
 * The fields that take a host by itself, a proxy's and an X-Panel's for its customers: one rule of what a host is and
 * how it is kept, each with its own name, its own longest and its own word on a blank one.
 */
final class HostFieldTest extends TestCase
{
    public function testAHostIsKeptInOneFormWhateverWayItWasTyped(): void
    {
        foreach ([new ProxyHost('host', 'host'), new CustomerHost('host', 'host')] as $field) {
            foreach ([' Proxy.Example.COM ' => 'proxy.example.com', 'localhost' => 'localhost', '۲۰۳.0.113.۱۰' => '203.0.113.10', '[2001:DB8::1]' => '2001:db8::1', '2001:db8::1' => '2001:db8::1'] as $typed => $kept) {
                self::assertSame($kept, $field->read(['host' => $typed], null), $typed);
            }
            self::assertSame([FieldType::Host, 'as it is kept', ''], [$field->type(), $field->cast('as it is kept'), $field->cast(null)]);
        }
    }

    public function testWhatIsNoHostIsRefusedInTheFieldsOwnWords(): void
    {
        foreach (['آدرس پراکسی باید' => new ProxyHost('host', 'host'), 'آدرس اتصال مشتری باید' => new CustomerHost('host', 'host')] as $words => $field) {
            foreach (['socks5://proxy.example.com', 'proxy.example.com:1080', 'proxy.example.com/x', 'a b', 'user@host', '203.0.113.300', '1.2', 'a_b.example.com', '[]x'] as $typed) {
                self::assertStringStartsWith($words, self::refusal($field, $typed), $typed);
            }
        }
    }

    public function testEachHasItsLongestAndItsWordOnABlankOne(): void
    {
        [$proxy, $customers] = [new ProxyHost('host', 'host'), new CustomerHost('host', 'host')];

        self::assertStringContainsString('255', self::refusal($proxy, str_repeat('a', 256)));
        self::assertStringContainsString('253', self::refusal($customers, str_repeat('a', 254)));
        self::assertSame([true, false], [$proxy->required(), $customers->required()]);
        foreach (['', '  ', '[]'] as $blank) {
            self::assertSame('آدرس پراکسی را وارد کنید.', self::refusal($proxy, $blank));
            self::assertSame('', $customers->read(['host' => $blank], null), 'the panel\'s own host');
        }
    }

    private static function refusal(ProxyHost|CustomerHost $field, string $typed): string
    {
        try {
            $field->read(['host' => $typed], null);
        } catch (FieldRefused $refused) {
            return $refused->getMessage();
        }
        self::fail("taken: {$typed}");
    }
}
