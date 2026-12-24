<?php

declare(strict_types=1);

namespace App\Modules\Updates;

use App\Core\Database\DatabaseManager;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Telegram\Reports\ReportGroupState;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Telegram\Reports\Topic;
use App\Support\Persian;
use App\Support\Text;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

/**
 * The unique and foreign keys an upgrade could not give a table back, since rows that stand there already break them
 * (database/upgrades/0.13.0.php, which writes them down): said on the update screen for as long as they are missing, and
 * once in the report group. The mark is read off the table, never through Settings: a request that has just run the
 * upgrade read its settings before it.
 */
final class MissingKeys
{
    /** The main shop's `settings` key the upgrade writes: {keys: [{table, kind, columns, rows}], told}. */
    public const MARK = 'upgrade.missing_keys';

    private const TITLE = 'بعضی محافظ‌های دیتابیس ساخته نشد';

    private const WHY = 'نصب این فروشگاه زمانی وسط کار قطع شده و جدولی ناقص مانده بود. به‌روزرسانی آن را کامل کرد، جز این‌ها که با اطلاعات فعلی جور نیست:';

    private const WAY_OUT = "فروشگاه کار می‌کند و فقط همین محافظ‌ها را ندارد: تا درست نشوند، دیتابیس جلوی ثبت تکراری یا ناقص این اطلاعات را نمی‌گیرد. برای درست کردنشان، همین متن را در یک \u{2068}Issue\u{2069} در صفحه پروژه در \u{2068}GitHub\u{2069} بنویسید.";

    public function __construct(
        private readonly Connection $db,
        private readonly DatabaseManager $databases,
        private readonly ShopReports $reports,
        private readonly ReportGroupState $group,
    ) {}

    /** What is missing and what to do about it, for the owner; null when nothing is — or somebody added it since. */
    public function said(): ?string
    {
        $keys = $this->missing($this->marked()['keys'] ?? []);

        return $keys === [] ? null : implode("\n", [self::WHY, ...array_map(self::line(...), $keys), self::WAY_OUT]);
    }

    /** Tell the main shop's report group, once: not before one is connected. */
    public function tell(): void
    {
        $mark = $this->marked();
        if ($mark === null || $mark['told']) {
            return;
        }
        CurrentBot::run(CurrentBot::main(), function () use ($mark): void {
            $said = $this->said();
            if ($said !== null && $this->group->chatId() === null) {
                return;
            }
            $this->mark()->update(['value' => json_encode(['told' => true] + $mark, JSON_THROW_ON_ERROR)]);
            if ($said !== null) {
                $this->reports->notice(Topic::Errors, '⚠️ <b>' . self::TITLE . "</b>\n" . $said);
            }
        });
    }

    /** @param array{table: string, kind: string, columns: list<string>, rows: int} $key */
    private static function line(array $key): string
    {
        $table = Text::isolated($key['table']);
        $columns = Text::isolated(implode(', ', $key['columns']));
        $rows = Persian::digits((string) $key['rows']);

        return '• ' . match (true) {
            $key['rows'] === 0 => "جدول {$table}: کلید {$columns} ساخته نشد.",
            $key['kind'] === 'unique' => "جدول {$table}: نباید دو ردیف با {$columns} یکسان داشته باشد، ولی {$rows} ردیف تکراری دارد.",
            default => "جدول {$table}: ستون {$columns} در {$rows} ردیف به چیزی اشاره می‌کند که دیگر وجود ندارد.",
        };
    }

    /**
     * Those of `$keys` the database still lacks.
     *
     * @param list<array{table: string, kind: string, columns: list<string>, rows: int}> $keys
     * @return list<array{table: string, kind: string, columns: list<string>, rows: int}>
     */
    private function missing(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $there = $this->databases->driver()->keys($this->db);

        return array_values(array_filter($keys, static fn(array $key): bool => !in_array($key['columns'], $there[$key['table']][$key['kind']] ?? [], true)));
    }

    /** @return array{keys: list<array{table: string, kind: string, columns: list<string>, rows: int}>, told: bool}|null */
    private function marked(): ?array
    {
        $kept = $this->mark()->value('value');
        $mark = is_string($kept) ? json_decode($kept, true) : null;

        return is_array($mark) && is_array($mark['keys'] ?? null) ? ['keys' => $mark['keys'], 'told' => ($mark['told'] ?? false) === true] : null;
    }

    private function mark(): Builder
    {
        return $this->db->table('settings')->where('bot_id', Bot::MAIN)->where('key', self::MARK);
    }
}
