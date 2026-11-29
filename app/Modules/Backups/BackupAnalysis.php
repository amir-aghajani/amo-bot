<?php

declare(strict_types=1);

namespace App\Modules\Backups;

use App\Support\Persian;

/**
 * What restoring a backup changes or leaves as it is (Restorer::analyse()): for a shop's, the ids each of its references
 * (BackupTables::SHOP_REFERENCES, by index) names that are gone, and the rows that leaves out or clears; for either, what
 * a file made before 0.11.1 does not hold and so stays as it is now — «آموزش» (`$keepsTutorials`), the payment methods'
 * allow and block lists and their least account age (`$keepsRules`).
 */
final readonly class BackupAnalysis
{
    /**
     * @param array<int, list<string>> $missing
     * @param array<'drop'|'null', array<string, int>> $counts Rows left out (`drop`) or cleared (`null`), by table
     */
    public function __construct(
        public array $missing,
        public array $counts,
        public bool $keepsTutorials = false,
        public bool $keepsRules = false,
    ) {}

    /**
     * What the admin is told before restoring, a line each.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        $words = [
            'plan_servers' => 'سرور در پلن‌ها، روی سرورهایی که دیگر نیستند',
            'plan_server_inbounds' => 'اینباند در پلن‌ها، که دیگر نیستند',
            'orders' => 'سفارش، که سرورشان دیگر نیست و بی‌سرور بازگردانده می‌شوند',
            'test_accounts' => 'اکانت تست، که سرورشان دیگر نیست و بی‌سرور بازگردانده می‌شوند',
            'users' => 'مشتری، که سطح نمایندگی‌شان دیگر نیست و بدون آن بازگردانده می‌شوند',
        ];
        $warnings = [];
        foreach (['drop' => 'کنار گذاشته می‌شود: %s %s.', 'null' => 'تغییر می‌کند: %s %s.'] as $rule => $sentence) {
            foreach ($this->counts[$rule] ?? [] as $table => $rows) {
                $warnings[] = sprintf($sentence, Persian::number($rows), $words[$table] ?? $table);
            }
        }
        if ($this->keepsTutorials) {
            $warnings[] = '«آموزش» در این پشتیبان نیست (پیش از نسخه 0.11.1 ساخته شده): دستگاه‌ها، آموزش‌ها و فایل‌هایشان همان‌طور که الان هست می‌ماند.';
        }
        if ($this->keepsRules) {
            $warnings[] = 'لیست سفید و سیاه روش‌های پرداخت و حداقل عمر حساب در این پشتیبان نیست (پیش از نسخه 0.11.1 ساخته شده): آنچه الان برای مشتری‌ها و روش‌هایی که پشتیبان برمی‌گرداند تنظیم شده، می‌ماند.';
        }

        return $warnings;
    }
}
