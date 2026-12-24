<?php

declare(strict_types=1);

namespace App\Modules\Backups;

use App\Support\Persian;
use App\Support\Text;

/**
 * What restoring a backup changes or leaves as it is (Restorer::analyse()): for a shop's, the ids each of its references
 * (BackupTables::SHOP_REFERENCES, by index) names that are gone, and the rows that leaves out or clears; for either, what
 * a file made before 0.11.1 does not hold and so stays as it is now — «آموزش» (`$keepsTutorials`), the payment methods'
 * allow and block lists and their least account age (`$keepsRules`) — or before 0.11.2 — the cards' customer groups
 * (`$keepsCardGroups`), with how many cards that switches off (`$cardsOff`) — or before 0.13.0: the offers of «هدیه همراه
 * خرید» (`$keepsGifts`). And for a shop's, its «پرداخت به ازای مصرف» services:
 * those the file holds (`$metered`), and those it does not, whose clients the restore removes from their panels
 * (`$removed`, ShopMeters::removed()).
 */
final readonly class BackupAnalysis
{
    /** How many of the services it removes a warning names. */
    private const NAMED = 5;

    /**
     * @param array<int, list<string>> $missing
     * @param array<'drop'|'null', array<string, int>> $counts Rows left out (`drop`) or cleared (`null`), by table
     * @param array<int, string> $metered The clients of the file's metered services (ShopMeters::client()), by id
     * @param array<int, string> $removed The names of the metered services the restore removes, by id
     */
    public function __construct(
        public array $missing,
        public array $counts,
        public bool $keepsTutorials = false,
        public bool $keepsRules = false,
        public bool $keepsCardGroups = false,
        public int $cardsOff = 0,
        public array $metered = [],
        public array $removed = [],
        public bool $keepsGifts = false,
    ) {}

    /**
     * What the admin is told before restoring, a line each.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        $words = [
            'plan_servers' => 'سرور از پلن‌ها، چون دیگر وجود ندارند',
            'plan_server_inbounds' => 'اینباند از پلن‌ها، چون دیگر وجود ندارند',
            'orders' => 'سفارش، که سرورشان دیگر نیست و بی‌سرور بازگردانده می‌شوند',
            'test_accounts' => 'اکانت تست، که سرورشان دیگر نیست و بی‌سرور بازگردانده می‌شوند',
            'usage_charges' => 'برداشت بابت سرویس‌های «پرداخت به ازای مصرف»، که سرورشان دیگر نیست و بی‌سرور بازگردانده می‌شوند',
            'users' => 'مشتری، که سطح نمایندگی‌شان دیگر نیست و بدون آن بازگردانده می‌شوند',
        ];
        $warnings = [];
        if ($this->removed !== []) {
            $more = count($this->removed) - self::NAMED;
            $warnings[] = sprintf(
                'حذف می‌شود: %s سرویس «پرداخت به ازای مصرف» که بعد از این پشتیبان فروخته شده: %s%s. کلاینتشان از پنل هم پاک می‌شود و با بازگردانی حالت قبل هم برنمی‌گردد؛ به مشتری‌هایشان سرویس تازه بفروشید.',
                Persian::number(count($this->removed)),
                implode('، ', array_map(Text::isolated(...), array_slice($this->removed, 0, self::NAMED))),
                $more > 0 ? sprintf(' و %s سرویس دیگر', Persian::number($more)) : '',
            );
        }
        foreach (['drop' => 'کنار گذاشته می‌شود: %s %s.', 'null' => 'تغییر می‌کند: %s %s.'] as $rule => $sentence) {
            foreach ($this->counts[$rule] ?? [] as $table => $rows) {
                $warnings[] = sprintf($sentence, Persian::number($rows), $words[$table] ?? $table);
            }
        }
        if ($this->keepsTutorials) {
            $warnings[] = '«آموزش» در این پشتیبان نیست (پیش از نسخه 0.11.1 ساخته شده): دستگاه‌ها، آموزش‌ها و فایل‌هایشان همان‌طور که الان هستند می‌مانند.';
        }
        if ($this->keepsRules) {
            $warnings[] = 'لیست سفید و سیاه روش‌های پرداخت و حداقل عمر حساب در این پشتیبان نیست (پیش از نسخه 0.11.1 ساخته شده): آنچه الان برای مشتری‌ها و روش‌هایی که پشتیبان برمی‌گرداند تنظیم شده، می‌ماند.';
        }
        if ($this->keepsCardGroups) {
            $warnings[] = 'گروه‌هایی که هر کارت بانکی به آن‌ها نشان داده می‌شود در این پشتیبان نیست (پیش از نسخه 0.11.2 ساخته شده): آنچه الان برای کارت‌ها و گروه‌هایی که پشتیبان برمی‌گرداند تنظیم شده، می‌ماند. «زیرمجموعه‌ها هم عضو شوند» هم در آن نیست و گروه‌ها با آن خاموش برمی‌گردند.';
        }
        if ($this->keepsGifts) {
            $warnings[] = '«هدیه همراه خرید» در این پشتیبان نیست (پیش از نسخه 0.13.0 ساخته شده): هدیه‌هایی که الان تعریف شده‌اند همان‌طور که هستند می‌مانند.';
        }
        if ($this->cardsOff > 0) {
            $warnings[] = sprintf('خاموش می‌شود: %s کارت بانکی، که فقط برای گروه‌هایی است که پشتیبان برنمی‌گرداند؛ تا به همه نشان داده نشود.', Persian::number($this->cardsOff));
        }

        return $warnings;
    }
}
