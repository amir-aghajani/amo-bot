<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Support;

use App\Modules\Tutorials\Enums\PlatformKind;
use App\Support\Persian;

/**
 * The «آموزش» every shop starts with: four devices, each with the apps customers use most there — the steps the mini app
 * carried before 0.11.1, worded for the bot and the mini app alike (install the app, copy the service's subscription link
 * from «سرویس‌های من», add it the app's own way, connect) —, their install links and the address that hands an app the
 * link («اتصال سریع»). No media. A fresh install gives them to the main shop (database/schema.php's rows), an agent's
 * shop gets them as it opens and «بازگرداندن پیش‌فرض‌ها» adds back the ones a shop lacks (Services\DefaultTutorials);
 * database/upgrades/0.11.1.php carries its own copy, which UpgradesTest holds equal to this one.
 */
final class Defaults
{
    /** The address that hands each app the link («اتصال سریع»), by app: the bot's management offers them for any guide. */
    public const IMPORT_URLS = [
        'v2rayng' => 'v2rayng://install-sub?url={link_encoded}#{name}',
        'happ' => 'happ://add/{link}',
        'hiddify' => 'hiddify://import/{link}#{name}',
        'streisand' => 'streisand://import/{link}#{name}',
    ];

    /** The step every guide shares: the link, from the service's page. */
    private const COPY_LINK = 'در «سرویس‌های من» سرویس خود را باز کنید و لینک اشتراک آن را کپی کنید.';

    /** Happ's last step where the device asks to add a VPN (a phone, a Mac). */
    private const HAPP_CONNECT = 'یک سرور را انتخاب کنید و دکمه بزرگ اتصال را بزنید؛ بار اول اجازه افزودن VPN را بدهید.';

    /**
     * Every default platform, in order, with its guides in order.
     *
     * @return list<array{name: string, kind: PlatformKind, guides: list<array{title: string, body: string, links: list<array{label: string, url: string}>|null, import_url: string|null, featured: bool}>}>
     */
    public static function platforms(): array
    {
        return [
            ['name' => '🤖 اندروید', 'kind' => PlatformKind::Android, 'guides' => [
                self::v2rayNg(),
                self::happ('برنامه Happ را از Google Play نصب کنید.', self::HAPP_CONNECT),
                self::hiddify(),
            ]],
            ['name' => '🍏 آیفون و آیپد', 'kind' => PlatformKind::Ios, 'guides' => [
                self::streisand(),
                self::happ('برنامه Happ را از App Store نصب کنید.', self::HAPP_CONNECT),
                self::hiddify(),
            ]],
            ['name' => '💻 ویندوز', 'kind' => PlatformKind::Windows, 'guides' => [
                self::v2rayN(),
                self::happ('نسخه ویندوز برنامه Happ را نصب کنید.', 'یک سرور را انتخاب کنید و دکمه بزرگ اتصال را بزنید.'),
                self::hiddify(),
            ]],
            ['name' => '🍎 مک', 'kind' => PlatformKind::Macos, 'guides' => [
                self::streisand(),
                self::happ('نسخه مک برنامه Happ را نصب کنید.', self::HAPP_CONNECT),
                self::hiddify(),
            ]],
        ];
    }

    /**
     * The main shop's platforms as a fresh install puts them in (database/schema.php's rows): the n-th is id n, which
     * guideRows() names.
     *
     * @return list<array<string, mixed>>
     */
    public static function platformRows(\DateTimeInterface $now): array
    {
        $rows = [];
        foreach (self::platforms() as $position => $platform) {
            $rows[] = [
                'id' => $position + 1, 'name' => $platform['name'], 'emoji_id' => null, 'kind' => $platform['kind']->value, 'note' => null,
                'is_active' => true, 'sort' => $position + 1, 'created_at' => $now, 'updated_at' => $now,
            ];
        }

        return $rows;
    }

    /**
     * The main shop's guides as a fresh install puts them in, each under its platform's id of platformRows().
     *
     * @return list<array<string, mixed>>
     */
    public static function guideRows(\DateTimeInterface $now): array
    {
        $rows = [];
        foreach (self::platforms() as $position => $platform) {
            foreach ($platform['guides'] as $place => $guide) {
                $rows[] = [
                    'platform_id' => $position + 1, 'title' => $guide['title'], 'emoji_id' => null, 'body' => $guide['body'],
                    'links' => $guide['links'] === null ? null : json_encode($guide['links'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    'import_url' => $guide['import_url'], 'featured' => $guide['featured'], 'is_active' => true, 'sort' => $place + 1,
                    'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }

        return $rows;
    }

    /** @return array{title: string, body: string, links: list<array{label: string, url: string}>|null, import_url: string|null, featured: bool} */
    private static function v2rayNg(): array
    {
        return [
            'title' => 'v2rayNG',
            'body' => self::steps(
                'برنامه v2rayNG را از Google Play یا صفحه GitHub آن نصب کنید.',
                self::COPY_LINK,
                'در v2rayNG از منوی کناری «گروه اشتراک» (Subscription group setting) را باز کنید، با + یک گروه بسازید، لینک را در قسمت URL بگذارید و ذخیره کنید.',
                'در صفحه اصلی برنامه از منوی سه‌نقطه بالا «به‌روزرسانی اشتراک» (Update subscription) را بزنید تا سرورها بیایند.',
                'یک سرور را انتخاب کنید و دکمه گرد پایین صفحه را بزنید؛ درخواست اتصال VPN اندروید را تایید کنید.',
            ),
            'links' => [
                ['label' => 'Google Play', 'url' => 'https://play.google.com/store/apps/details?id=com.v2ray.ang'],
                ['label' => 'GitHub', 'url' => 'https://github.com/2dust/v2rayNG/releases'],
            ],
            'import_url' => self::IMPORT_URLS['v2rayng'],
            'featured' => true,
        ];
    }

    /** @return array{title: string, body: string, links: list<array{label: string, url: string}>|null, import_url: string|null, featured: bool} */
    private static function happ(string $install, string $connect): array
    {
        return [
            'title' => 'Happ',
            'body' => self::steps(
                $install,
                self::COPY_LINK,
                'در Happ دکمه + بالای صفحه را بزنید و افزودن از کلیپ‌بورد (From clipboard) را انتخاب کنید.',
                $connect,
            ),
            'links' => null,
            'import_url' => self::IMPORT_URLS['happ'],
            'featured' => false,
        ];
    }

    /** @return array{title: string, body: string, links: list<array{label: string, url: string}>|null, import_url: string|null, featured: bool} */
    private static function hiddify(): array
    {
        return [
            'title' => 'Hiddify',
            'body' => self::steps(
                'برنامه Hiddify را نصب کنید.',
                self::COPY_LINK,
                'در Hiddify دکمه «پروفایل جدید» را بزنید و «افزودن از کلیپ‌بورد» را انتخاب کنید.',
                'دکمه بزرگ اتصال را بزنید؛ بار اول اجازه افزودن VPN را بدهید.',
            ),
            'links' => null,
            'import_url' => self::IMPORT_URLS['hiddify'],
            'featured' => false,
        ];
    }

    /** @return array{title: string, body: string, links: list<array{label: string, url: string}>|null, import_url: string|null, featured: bool} */
    private static function streisand(): array
    {
        return [
            'title' => 'Streisand',
            'body' => self::steps(
                'برنامه Streisand را از App Store نصب کنید.',
                self::COPY_LINK,
                'در Streisand دکمه + بالای صفحه را بزنید و افزودن از کلیپ‌بورد را انتخاب کنید.',
                'یک سرور را انتخاب کنید و کلید اتصال را روشن کنید؛ بار اول اجازه افزودن VPN را بدهید.',
            ),
            'links' => null,
            'import_url' => self::IMPORT_URLS['streisand'],
            'featured' => true,
        ];
    }

    /** @return array{title: string, body: string, links: list<array{label: string, url: string}>|null, import_url: string|null, featured: bool} */
    private static function v2rayN(): array
    {
        return [
            'title' => 'v2rayN',
            'body' => self::steps(
                'آخرین نسخه v2rayN برای ویندوز را از صفحه GitHub آن دانلود کنید، فایل را از حالت فشرده خارج کنید و v2rayN را باز کنید.',
                self::COPY_LINK,
                'در v2rayN از منوی «گروه اشتراک» (Subscription group) گزینه «تنظیمات گروه اشتراک» را باز کنید، «افزودن» را بزنید، لینک را در قسمت URL بگذارید و تایید کنید.',
                'از همان منو «به‌روزرسانی اشتراک» (Update subscription) را بزنید تا سرورها بیایند.',
                'یک سرور را انتخاب کنید و Enter را بزنید تا سرور فعال شود؛ بعد پایین پنجره «پراکسی سیستم» را روی Set system proxy بگذارید.',
            ),
            'links' => [['label' => 'GitHub', 'url' => 'https://github.com/2dust/v2rayN/releases']],
            // v2rayN takes no address that adds a subscription: its link is added by hand.
            'import_url' => null,
            'featured' => true,
        ];
    }

    /** The steps as Telegram HTML: a line each, numbered in Persian digits («۱. …»). */
    private static function steps(string ...$steps): string
    {
        $lines = [];
        foreach (array_values($steps) as $index => $step) {
            $lines[] = Persian::number($index + 1) . '. ' . $step;
        }

        return implode("\n", $lines);
    }
}
