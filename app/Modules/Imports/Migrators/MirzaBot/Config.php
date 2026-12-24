<?php

declare(strict_types=1);

namespace App\Modules\Imports\Migrators\MirzaBot;

use App\Modules\Imports\Staging\Staged;
use App\Modules\Imports\Staging\Table;

/**
 * A bot of MirzaBot's line's settings, one map a scope, however its version keeps them: MirzaBot from 0.9.3 in `config`
 * (scope, name, value: «setting», «pay», «shop», «topic»); before it, and Faoxima still, in the wide one-row `setting`,
 * `PaySetting` (NamePay, ValuePay), `shopSetting` (Namevalue, value) and `topicid` (report, idreport). Where both are
 * staged, `config` wins: MirzaBot's migration moved the old tables into it and dropped them.
 */
final class Config
{
    public const SETTING = 'setting';
    public const PAY = 'pay';
    public const SHOP = 'shop';
    public const TOPIC = 'topic';

    /**
     * The columns of `setting` the import reads, of either bot — and `text_edit`, which says how new a MirzaBot was
     * (Panels::of()). No other is staged: the row also keeps the bot's own secrets, under names a fork may add to.
     */
    private const COLUMNS = [
        'Channel_Report', 'Debtsettlement', 'Dice', 'Lottery_prize', 'Lotteryagent', 'NotUser', 'affiliatespercentage', 'affiliatesstatus', 'agentreqprice', 'bulkbuy',
        'card_verify_status', 'categoryhelp', 'cron_status', 'daywarn', 'get_number', 'id_support', 'iran_number', 'keyboardmain', 'limit_usertest_all', 'premium_emoji_status',
        'removedayc', 'roll_Status', 'showcard', 'statuscategory', 'statuscategorygenral', 'statusfirstwheel', 'statusnewuser', 'statussupportpv', 'text_edit', 'timeauto_not_verify',
        'verifystart', 'volumewarn', 'wheelagent', ShopSettings::WHEEL_SWITCH, ShopSettings::WHEEL_PRIZE,
    ];

    /** @param array<string, array<string, ?string>> $scopes */
    private function __construct(private readonly array $scopes) {}

    /**
     * The tables() entries of the settings, for a migrator to stage: every value that may be a key encrypted.
     *
     * @return array<string, Table>
     */
    public static function tables(): array
    {
        return [
            'setting' => new Table(self::COLUMNS),
            'config' => new Table(['scope', 'name', 'value'], secrets: ['value']),
            'paysetting' => new Table(['NamePay', 'ValuePay'], secrets: ['ValuePay']),
            'shopsetting' => new Table(['Namevalue', 'value']),
            'topicid' => new Table(['report', 'idreport']),
        ];
    }

    public static function of(Staged $staged): self
    {
        $scopes = [self::SETTING => [], self::PAY => [], self::SHOP => [], self::TOPIC => []];
        $scopes[self::SETTING] = $staged->all('setting')[0] ?? [];
        foreach (['paysetting' => [self::PAY, 'NamePay', 'ValuePay'], 'shopsetting' => [self::SHOP, 'Namevalue', 'value'], 'topicid' => [self::TOPIC, 'report', 'idreport']] as $table => [$scope, $name, $value]) {
            foreach ($staged->all($table) as $row) {
                $key = Cell::text($row[$name] ?? null);
                if ($key !== null) {
                    $scopes[$scope][$key] = $row[$value] ?? null;
                }
            }
        }
        foreach ($staged->all('config') as $row) {
            $scope = Cell::text($row['scope'] ?? null);
            $name = Cell::text($row['name'] ?? null);
            if ($scope !== null && $name !== null) {
                $scopes[$scope][$name] = $row['value'] ?? null;
            }
        }

        return new self($scopes);
    }

    /** A setting's value, trimmed; null when it is not set, empty or MirzaBot's «null». */
    public function get(string $scope, string $name): ?string
    {
        return Cell::text($this->scopes[$scope][$name] ?? null);
    }

    /** Whether a setting is one of `$values` (MirzaBot's switches are words: «oncard», «onnowpayment», «1»). */
    public function is(string $scope, string $name, string ...$values): bool
    {
        return in_array($this->get($scope, $name), $values, true);
    }

    /** A setting read as a whole number, or null when it is not one. */
    public function int(string $scope, string $name): ?int
    {
        $number = Cell::number($this->get($scope, $name));

        return $number !== null && !str_contains($number, '.') ? (int) $number : null;
    }

    /**
     * A setting kept as JSON, decoded (Cell::json()).
     *
     * @return array<array-key, mixed>
     */
    public function json(string $scope, string $name): array
    {
        return Cell::json($this->get($scope, $name));
    }

    /** Whether the database kept any setting at all (a backup without them says nothing of the bot's settings). */
    public function any(): bool
    {
        return array_filter($this->scopes) !== [];
    }
}
