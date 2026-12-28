<?php

declare(strict_types=1);

namespace App\Modules\Providers\Forms;

/** The host of a panel's SOCKS5 proxy, whose port has a field of its own (HostField). Required. */
final class ProxyHost extends HostField
{
    /** The longest host kept (servers.proxy_host). */
    private const MAX = 255;

    public function required(): bool
    {
        return true;
    }

    protected function label(): string
    {
        return 'آدرس پراکسی';
    }

    protected function notAHost(): string
    {
        return 'آدرس پراکسی باید نام هاست یا IP باشد، بدون socks5:// و بدون پورت (مثل proxy.example.com یا 203.0.113.10).';
    }

    protected function longest(): int
    {
        return self::MAX;
    }
}
