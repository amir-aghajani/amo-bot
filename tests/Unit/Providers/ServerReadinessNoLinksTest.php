<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Services\ServerReadiness;
use PHPUnit\Framework\TestCase;

/** What to do about a panel serving no subscription links offers each delivery its connector gives instead. */
final class ServerReadinessNoLinksTest extends TestCase
{
    public function testItOffersTheDeliveriesTheConnectorGivesInstead(): void
    {
        $why = 'سرور اشتراک پنل خاموش است.';
        $instead = ' به جای آن می‌توانید «تحویل سرویس» سرور را %s کنید.';

        self::assertSame($why, ServerReadiness::noLinks(new Capabilities(noLinks: $why)), 'none to offer');
        self::assertSame($why . sprintf($instead, '«کانفیگ»'), ServerReadiness::noLinks(new Capabilities(noLinks: $why, configs: true)));
        self::assertSame($why . sprintf($instead, '«نام کاربری و رمز»'), ServerReadiness::noLinks(new Capabilities(noLinks: $why, credentials: true)));
        self::assertSame($why . sprintf($instead, '«کانفیگ» یا «نام کاربری و رمز»'), ServerReadiness::noLinks(new Capabilities(noLinks: $why, configs: true, credentials: true)));
        self::assertSame('سرور را دوباره بررسی کنید.', ServerReadiness::noLinks(new Capabilities()), 'a connector whose panels always serve links');
    }
}
