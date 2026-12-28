<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\XPanel;

use App\Modules\Providers\Forms\HostField;

/**
 * The host an X-Panel server's customers connect to, where it is not the panel's address's (HostField). Blank: the
 * address's own host.
 */
final class CustomerHost extends HostField
{
    /** The longest host name there is (RFC 1035). */
    private const MAX = 253;

    protected function label(): string
    {
        return 'آدرس اتصال مشتری';
    }

    protected function notAHost(): string
    {
        return "آدرس اتصال مشتری باید نام هاست یا \u{2068}IP\u{2069} باشد، بدون \u{2068}http://\u{2069} و بدون پورت (مثل \u{2068}ssh.example.com\u{2069} یا \u{2068}203.0.113.10\u{2069}).";
    }

    protected function longest(): int
    {
        return self::MAX;
    }
}
