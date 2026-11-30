<?php

declare(strict_types=1);

namespace App\Modules\Backups;

use App\Support\Persian;

/**
 * What restoring a backup changes or leaves as it is (Restorer::analyse()): for a shop's, the ids each of its references
 * (BackupTables::SHOP_REFERENCES, by index) names that are gone, and the rows that leaves out or clears; for either, what
 * a file made before 0.11.1 does not hold and so stays as it is now — «آموزش» (`$keepsTutorials`), the payment methods'
 * allow and block lists and their least account age (`$keepsRules`) — or before 0.11.2 — the cards' customer groups
 * (`$keepsCardGroups`), with the cards it brings back switched on that are then left in none of their groups, switched
 * off (`$cardsOff`: one it brings back off is not counted); its groups come back with «زیرمجموعه‌ها هم عضو شوند» off (switched on by a restore, it would not have
 * brought the members' referrals in as switching it on does).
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
        public bool $keepsCardGroups = false,
        public int $cardsOff = 0,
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
        if ($this->keepsCardGroups) {
            $warnings[] = 'گروه‌هایی که هر کارت بانکی به آن‌ها نشان داده می‌شود در این پشتیبان نیست (پیش از نسخه 0.11.2 ساخته شده): آنچه الان برای کارت‌ها و گروه‌هایی که پشتیبان برمی‌گرداند تنظیم شده، می‌ماند. «زیرمجموعه‌ها هم عضو شوند» هم در آن نیست و گروه‌ها با آن خاموش برمی‌گردند.';
        }
        if ($this->cardsOff > 0) {
            $warnings[] = sprintf('خاموش می‌شود: %s کارت بانکی، که فقط برای گروه‌هایی است که پشتیبان برنمی‌گرداند؛ تا به همه نشان داده نشود.', Persian::number($this->cardsOff));
        }

        return $warnings;
    }
}
