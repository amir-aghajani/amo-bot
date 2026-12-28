<?php

declare(strict_types=1);

namespace Tests\Unit\Telegram;

use App\Core\Drivers\Registry;
use App\Modules\Providers\Contracts\PanelDriver;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Services\ServerReadiness;
use App\Modules\Providers\Services\ServerService;
use App\Modules\Telegram\Admin\Sections\Owner\Servers\ServerWords;
use App\Modules\Telegram\Admin\Ui\Fmt;
use Tests\TestCase;

/**
 * The bot's words of a connection test on a server that delivers links its panel does not serve: on every connector they
 * advise what the server's own reason does (ServerReadiness::noLinks()); and every line in the panel's words.
 */
final class ServerProbeWordsTest extends TestCase
{
    private const INSTEAD = 'به جای آن می‌توانید «تحویل سرویس»';

    public function testATestOffersInsteadOfLinksWhatTheReadinessOffersOnEveryConnector(): void
    {
        $drivers = $this->app()->container()->get('panel.drivers');
        self::assertInstanceOf(Registry::class, $drivers);
        $offered = [];
        foreach ((array) json_decode((string) json_encode($this->service(ServerService::class)->drivers()), true) as $described) {
            $driver = $drivers->get($described['key']);
            self::assertInstanceOf(PanelDriver::class, $driver);
            $can = $driver->capabilities();
            $probe = ['ok' => true, 'status' => null, 'inbounds' => [], 'serves_subscriptions' => false, 'subscription_probed' => true, 'capabilities' => ['configs' => $can->configs, 'credentials' => $can->credentials]];

            $said = ServerWords::probe($probe, $described, Delivery::Subscription)[1];
            $reason = ServerReadiness::noLinks($can);

            self::assertSame(str_contains($reason, self::INSTEAD), str_contains($said, self::INSTEAD), $described['key']);
            if (str_contains($said, self::INSTEAD)) {
                self::assertSame(str_replace(' سرور را ', ' را ', strstr($reason, self::INSTEAD) ?: ''), strstr($said, self::INSTEAD), $described['key']);
                $offered[] = $described['key'];
            } elseif ($can->noLinks !== null) {
                self::assertStringEndsWith(Fmt::e($can->noLinks), $said, "{$described['key']}: its own sentence says what to choose");
            }
        }

        self::assertContains('3x-ui', $offered);
        self::assertSame([], array_intersect(['wgdashboard', 'wg-easy', 'x-panel', 'ibsng'], $offered), 'a panel without links is not offered its own choice twice');
    }

    /** The panel's sentences (probe-result.tsx), each read there: the two say one thing in one way. */
    public function testATestIsWordedAsThePanelWordsIt(): void
    {
        $panel = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/panel/src/components/servers/probe-result.tsx');
        $probe = ['ok' => true, 'status' => null, 'inbounds' => null, 'serves_subscriptions' => false, 'subscription_probed' => true, 'capabilities' => ['inbounds' => true, 'configs' => false]];
        $gives = ['capabilities' => ['inbounds' => true, 'configs' => true, 'credentials' => true]] + $probe;
        $said = [
            'پنل این سرور کانفیگ نمی‌دهد و با «تحویل سرویس»' => ServerWords::probe($probe, null, Delivery::Configs)[1],
            'پنل این سرور نام کاربری و رمز مشتری را نمی‌دهد و با «تحویل سرویس»' => ServerWords::probe($probe, null, Delivery::Credentials)[1],
            'مشتری کانفیگ‌های کلاینت را جدا می‌گیرد' => ServerWords::probe($gives, null, Delivery::Configs)[1],
            'مشتری نام کاربری و رمز را می‌گیرد' => ServerWords::probe($gives, null, Delivery::Credentials)[1],
            '؛ لینک اشتراک لازم نیست.' => ServerWords::probe($gives, null, Delivery::Credentials)[1],
            'لینک اشتراک برای مشتریان ساخته نمی‌شود و این سرور قابل فروش نیست.' => ServerWords::probe($probe)[1],
            'مشخص نشد؛ سرور را دوباره بررسی کنید.' => ServerWords::probe(['subscription_probed' => false] + $probe)[1],
        ];
        foreach ($said as $sentence => $line) {
            self::assertStringContainsString($sentence, $line);
            self::assertStringContainsString($sentence, $panel, 'the panel says it otherwise');
        }
        self::assertStringEndsWith('مشتری لینک اشتراک را می‌گیرد.', ServerWords::probe(['serves_subscriptions' => true] + $probe)[1]);
    }

    public function testAPackagePanelsPackagesAreCalledSoAndASoldWholeServerByTheProbesOwnWord(): void
    {
        $package = ['remark' => 'Gold', 'enabled' => true, 'package' => ['total_bytes' => 30 * 1024 ** 3, 'days' => 30, 'ip_limit' => 2]];
        $probe = ['ok' => true, 'status' => null, 'inbounds' => [$package], 'serves_subscriptions' => true, 'subscription_probed' => true, 'capabilities' => ['inbounds' => true, 'configs' => false, 'packages' => true]];

        [$verdict, $line] = ServerWords::probe($probe);
        self::assertStringEndsWith('۱ پکیج (۱ فعال)', $verdict);
        self::assertStringEndsWith(ServerWords::packageTerms($package), $line);
        self::assertStringEndsWith('پکیج‌ها خوانده نشدند', ServerWords::probe(['inbounds' => null] + $probe)[0]);
        self::assertStringEndsWith('کل سرور فروخته می‌شود', ServerWords::probe(['inbounds' => [], 'capabilities' => ['inbounds' => false]] + $probe, ['traits' => ['inbounds' => true]])[0], 'a recipe that reads none');
    }
}
