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

    /** @param array<string, array<string, ?string>> $scopes */
    private function __construct(private readonly array $scopes) {}

    /**
     * The tables() entries of the settings, for a migrator to stage: `setting` whole (its secrets marked), the rest by
     * their name and value columns, every value that may be a key encrypted.
     *
     * @param list<string> $settingSecrets
     * @return array<string, Table>
     */
    public static function tables(array $settingSecrets): array
    {
        return [
            'setting' => new Table(null, secrets: $settingSecrets),
            'config' => new Table(['scope', 'name', 'value'], secrets: ['value']),
            'paysetting' => new Table(['NamePay', 'ValuePay'], secrets: ['ValuePay']),
            'shopsetting' => new Table(['Namevalue', 'value']),
            'topicid' => new Table(['report', 'idreport']),
        ];
    }

    public static function of(Staged $staged): self
    {
        $scopes = [self::SETTING => [], self::PAY => [], self::SHOP => [], self::TOPIC => []];
        foreach ($staged->all('setting') as $row) {
            unset($row['id']);
            $scopes[self::SETTING] = $row;

            break;
        }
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
        $value = $this->get($scope, $name);

        return $value !== null && preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : null;
    }

    /**
     * A setting kept as JSON, decoded; null when it is not set or not an object or list.
     *
     * @return array<array-key, mixed>|null
     */
    public function json(string $scope, string $name): ?array
    {
        $value = json_decode((string) $this->get($scope, $name), true);

        return is_array($value) ? $value : null;
    }

    /** Whether the database kept any setting at all (a backup without them says nothing of the bot's settings). */
    public function any(): bool
    {
        return array_filter($this->scopes) !== [];
    }
}
