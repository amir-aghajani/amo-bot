<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Services\ServerReadiness;
use App\Modules\Providers\Services\ServerService;
use PHPUnit\Framework\TestCase;

/**
 * What a server is told to choose when its «تحویل سرویس» asks its panel for what the connector does not give: only what
 * that panel can hand over — never the link on a panel that has none.
 */
final class ServerReadinessWordsTest extends TestCase
{
    public function testAPanelWithLinksIsToldOfTheLinkAsEver(): void
    {
        $links = new Capabilities(inbounds: true);

        self::assertSame(ServerReadiness::NO_CONFIGS, ServerReadiness::noConfigs($links));
        self::assertSame(ServerService::NO_CREDENTIALS, ServerReadiness::noCredentials($links));
        self::assertSame('سرور را دوباره بررسی کنید.', ServerReadiness::noLinks($links));
        self::assertSame(
            'زیرمجموعه را روشن کنید. به جای آن می‌توانید «تحویل سرویس» سرور را «کانفیگ» کنید.',
            ServerReadiness::noLinks(new Capabilities(inbounds: true, noLinks: 'زیرمجموعه را روشن کنید.', configs: true)),
            'one that may serve none is told what else it gives',
        );
    }

    public function testAPanelWithoutLinksIsToldOnlyOfWhatItGives(): void
    {
        $accounts = new Capabilities(noLinks: 'این پنل لینک ندارد: «نام کاربری و رمز» را انتخاب کنید.', credentials: true, delivery: Delivery::Credentials);
        $files = new Capabilities(noLinks: 'این پنل لینک ندارد: «کانفیگ» را انتخاب کنید.', configs: true, delivery: Delivery::Configs);
        $both = new Capabilities(noLinks: 'این پنل لینک ندارد.', configs: true, credentials: true, delivery: Delivery::Credentials);

        self::assertSame('این اتصال کانفیگ نمی‌دهد؛ «تحویل سرویس» سرور را «نام کاربری و رمز» کنید.', ServerReadiness::noConfigs($accounts));
        self::assertSame('این اتصال نام کاربری و رمز مشتری را نمی‌دهد؛ «تحویل سرویس» را «کانفیگ» انتخاب کنید.', ServerReadiness::noCredentials($files));
        self::assertSame('این اتصال کانفیگ نمی‌دهد؛ «تحویل سرویس» سرور را «نام کاربری و رمز» کنید.', ServerReadiness::noConfigs(new Capabilities(noLinks: 'این پنل لینک ندارد.', credentials: true, delivery: Delivery::Credentials)));
        foreach ([$accounts, $files, $both] as $panel) {
            self::assertSame($panel->noLinks, ServerReadiness::noLinks($panel), 'its own sentence says what to choose: nothing is said twice');
        }
        self::assertStringNotContainsString('«لینک اشتراک»', ServerReadiness::noConfigs($accounts) . ServerReadiness::noCredentials($files), 'never the link on a panel that has none');
    }
}
