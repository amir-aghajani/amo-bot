<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Sales;

use App\Modules\Metering\Enums\MeterState;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\View;

/**
 * A service the wallet pays as it is used («پرداخت به ازای مصرف»: the API's `meter`, null for any other) as the bot's
 * management shows it, in place of a traffic and a time it has none of: where it stands, what it used and what that cost,
 * and its last charges (all of them by pages: UsageChargesScreen).
 */
final class ServiceMeter
{
    /** The section's heading, and the kind in a word where space is tight (a list's row). */
    public const TITLE = '📊 پرداخت به ازای مصرف';
    public const SHORT = 'مصرفی';

    /** Of one frozen with its server and off for the wallet too: what it waits for besides its server. */
    public const FROZEN_UNPAID = 'بعد از راه افتادن سرور هم فقط وقتی روشن می‌شود که موجودی کیف پول مشتری (و در فروشگاه نماینده، حجم نمایندگی) برایش کافی باشد';

    /** The newest charges the section lists; the rest are a tap away (UsageChargesScreen). */
    public const CHARGES_SHOWN = 5;

    /**
     * The meter of the service, as the API answers it; null for a service that is not metered.
     *
     * @param array<string, mixed> $service
     * @return array<string, mixed>|null
     */
    public static function of(array $service): ?array
    {
        return Json::object($service, 'meter');
    }

    /**
     * Whether a metered service is switched off for its wallet now (`meter.off_at`: for its balance, or paused).
     *
     * @param array<string, mixed> $service
     */
    public static function off(array $service): bool
    {
        return Json::text(self::of($service) ?? [], 'off_at') !== null;
    }

    /**
     * A list's row of a metered service in a word: «مصرفی», and «خاموش» while off for the wallet; null for any other.
     *
     * @param array<string, mixed> $service
     */
    public static function mark(array $service): ?string
    {
        if (self::of($service) === null) {
            return null;
        }

        return self::SHORT . (($service['status'] ?? '') === 'active' && self::off($service) ? ' · خاموش' : '');
    }

    /**
     * The meter's section (HTML lines into `$view`): the card of where it stands — the service's one state line — and its
     * figures, then its last charges — a gone service's too, its history kept. The number of its charges in all: the
     * screen offers them all (UsageChargesScreen) when there is any.
     *
     * @param array<string, mixed> $service
     */
    public static function section(Admin $admin, View $view, array $service): int
    {
        $meter = self::of($service) ?? [];
        $used = (int) ($meter['used_bytes'] ?? 0);
        $unbilled = (int) ($meter['unbilled_bytes'] ?? 0);
        $removes = Json::text($service, 'removes_at');
        $view->section(self::TITLE)->card([
            'وضعیت' => self::state($service),
            'مصرف تا الان' => Fmt::bytes($used) . ($unbilled > 0 ? ' <i>(' . Fmt::bytes($unbilled) . ' هنوز برداشت نشده)</i>' : ''),
            'هزینه تا الان' => Fmt::money(Json::text($meter, 'spent') ?? '0'),
            'قیمت هر گیگابایت' => Fmt::money(Json::text($meter, 'gb_price')),
            'آخرین برداشت' => Sales::when($meter, 'charged_at') ?? 'هنوز نه',
            'حذف خودکار' => $removes === null ? null : Sales::removal($removes) . (($service['status'] ?? '') === 'active' && self::off($service) ? ' <i>(مگر پیش از آن دوباره روشن شود)</i>' : ''),
        ]);
        [$lines, $total] = self::charges($admin, (int) ($service['id'] ?? 0));
        $view->lines(...$lines);

        return $total;
    }

    /** A state's chip: its mark, then its name. */
    public static function chip(MeterState $state): string
    {
        return ($state === MeterState::Running ? '🟢 ' : '⏸ ') . $state->label();
    }

    /**
     * The meter's state as support reads it; null for none the API knows.
     *
     * @param array<string, mixed> $meter
     */
    private static function read(array $meter): ?MeterState
    {
        return MeterState::tryFrom(Json::text($meter, 'state') ?? '')?->asSupport(Json::on($meter, 'pool_out'));
    }

    /**
     * Where the metered service stands (HTML), its one state line: gone, ended or frozen in the service's own words, else by
     * the meter — what switches it on again, since when it is off, and whether its panel took the switch yet.
     *
     * @param array<string, mixed> $service
     */
    public static function state(array $service): string
    {
        $meter = self::of($service) ?? [];
        $state = self::read($meter);
        $panelOff = Json::on($meter, 'panel_off');
        $since = ' · از ' . Fmt::date(Json::text($meter, 'off_at'), true) . ($panelOff ? '' : ' <i>(پنل هنوز خاموشش نکرده؛ در اجرای بعدی دوباره امتحان می‌شود)</i>');
        $status = (string) ($service['status'] ?? '');
        $disabledAt = Json::text($service, 'disabled_at');

        return match (true) {
            $status === 'frozen' && self::off($service) => Sales::standing($service) . ' <i>(' . self::FROZEN_UNPAID . ')</i>',
            !in_array($status, ['active', 'disabled'], true) => Sales::standing($service),
            $state === MeterState::Disabled => Fmt::e(Sales::word(Sales::subscriptionStatuses(), 'disabled')) . ($disabledAt === null ? '' : ' · از ' . Fmt::date($disabledAt, true)) . ' <i>(به دست پشتیبانی؛ شارژ کیف پول روشنش نمی‌کند)</i>',
            $state === MeterState::OffForBalance => Fmt::e(self::chip($state)) . $since . ' <i>(با شارژ کیف پول خودکار روشن می‌شود)</i>',
            $state === MeterState::PoolOut => Fmt::e(self::chip($state)) . $since . ' <i>(کیف پول مشتری هزینه‌اش را می‌دهد؛ با خرید حجم نمایندگی خودکار روشن می‌شود)</i>',
            $state === MeterState::Paused => Fmt::e(self::chip($state)) . $since . ' <i>(کیف پول تازه شارژ شده و خودکار روشن می‌شود)</i>',
            $panelOff => Fmt::e(self::chip(MeterState::Running)) . ' <i>(هنوز روی پنل روشن نشده؛ خودکار دوباره امتحان می‌شود)</i>',
            default => Fmt::e(self::chip(MeterState::Running)) . ' · کیف پول هزینه مصرفش را می‌پردازد',
        };
    }

    /**
     * Said after its name (plain) in place of «دوباره فعال شد» when «فعال کردن دوباره» leaves a metered service off all
     * the same: support's switch gone, its meter's not; null for any other.
     *
     * @param array<string, mixed> $service
     */
    public static function stillOff(array $service): ?string
    {
        $meter = self::of($service);

        return $meter === null || ($service['status'] ?? '') !== 'active' ? null : match (self::read($meter)) {
            MeterState::OffForBalance => 'دیگر غیرفعال نیست، ولی به‌خاطر موجودی خاموش است؛ با شارژ کیف پول مشتری خودکار روشن می‌شود',
            MeterState::PoolOut => 'دیگر غیرفعال نیست، ولی به‌خاطر حجم نمایندگی خاموش است؛ با خرید حجم نمایندگی خودکار روشن می‌شود',
            MeterState::Paused => 'دیگر غیرفعال نیست و در اجرای بعدی خودکار روشن می‌شود',
            default => null,
        };
    }

    /**
     * The service's last charges (HTML lines, UsageChargesScreen::line()), the newest CHARGES_SHOWN, and how many there
     * are in all; none read (none yet, or the list not answered) says nothing.
     *
     * @return array{0: list<string>, 1: int}
     */
    private static function charges(Admin $admin, int $id): array
    {
        try {
            $answer = $admin->api->get("/subscriptions/{$id}/usage-charges");
        } catch (ApiRefusal) {
            return [[], 0];
        }
        $charges = Json::rows($answer, 'charges');
        if ($charges === []) {
            return [[], 0];
        }
        $lines = ['', '<b>🧾 آخرین برداشت‌ها</b>'];
        foreach (array_slice($charges, 0, self::CHARGES_SHOWN) as $charge) {
            $lines[] = UsageChargesScreen::line($charge);
        }
        $total = (int) (Json::part($answer, 'meta')['total'] ?? count($charges));
        if ($total > self::CHARGES_SHOWN) {
            $lines[] = '<i>و ' . Fmt::number($total - self::CHARGES_SHOWN) . ' برداشت دیگر؛ «' . UsageChargesScreen::TITLE . '» همه را نشان می‌دهد.</i>';
        }

        return [$lines, $total];
    }
}
