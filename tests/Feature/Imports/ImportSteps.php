<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Core\Security\Encrypter;
use App\Modules\Imports\Budget;
use App\Modules\Imports\Enums\ImportPhase;
use App\Modules\Imports\Imports;
use App\Modules\Imports\Models\Import;

/**
 * How a bot's end-to-end test (an HttpTestCase) moves its import on — continued through the panels' API as the page does,
 * or stepped straight, a few checks at a time — and what it reads of its panels in review.
 */
trait ImportSteps
{
    /**
     * Continue the import while it is in `$phase`, as the page does.
     *
     * @return array<string, mixed> The import as it left it
     */
    private function continueWhile(int $id, string $phase): array
    {
        for ($step = 0; $step < 50; $step++) {
            $response = $this->postJson("/api/admin/imports/{$id}/continue");
            self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            $import = $this->decode($response)['import'];
            if ($import['phase'] !== $phase) {
                return $import;
            }
        }

        self::fail("Import #{$id} stayed {$phase} after 50 steps.");
    }

    /**
     * Step the import while it is in `$phase`, each step spent after `$checks` checks; `$after` sees it after each.
     *
     * @param (\Closure(Import): void)|null $after
     * @return int The steps it took
     */
    private function stepWhile(Import $import, ImportPhase $phase, int $checks, ?\Closure $after = null): int
    {
        $imports = $this->service(Imports::class);
        for ($steps = 1; $steps <= 1000; $steps++) {
            $imports->advance($import, Budget::checks($checks));
            if ($after !== null) {
                $after($import);
            }
            if ($import->phase !== $phase) {
                return $steps;
            }
        }

        self::fail("Import #{$import->id} stayed {$phase->value} after 1000 steps.");
    }

    /**
     * A backup with some of its values another way: each key, found in it once, as its value.
     *
     * @param array<string, string> $changes
     */
    private static function altered(string $sql, array $changes): string
    {
        foreach ($changes as $was => $is) {
            self::assertSame(1, substr_count($sql, $was), "the backup has it once: {$was}");
            $sql = str_replace($was, $is, $sql);
        }

        return $sql;
    }

    /**
     * What an import's report names of its services: each one's key in the other bot, why, and what finds it.
     *
     * @return list<array{mixed, mixed, mixed}>
     */
    private function servicesLeft(int $id): array
    {
        $problems = $this->decode($this->get("/api/admin/imports/{$id}/problems"))['problems'];

        return array_values(array_map(static fn(array $problem): array => [$problem['source_key'], $problem['reason'], $problem['detail']], array_filter($problems, static fn(array $problem): bool => $problem['kind'] === 'services')));
    }

    /**
     * The survey's panels, each as [key, type, driver, addable, services, suggested server, why unsupported].
     *
     * @param array<string, mixed> $survey
     * @return list<list<mixed>>
     */
    private static function panelRows(array $survey): array
    {
        return array_map(static fn(array $panel): array => [$panel['key'], $panel['type'], $panel['driver'], $panel['addable'], $panel['services'], $panel['suggested_server_id'], $panel['unsupported']], $survey['panels']);
    }

    /**
     * What the import keeps of a panel's connection (encrypted apart from the survey), as `$fields`.
     *
     * @param list<string> $fields
     * @return list<mixed>
     */
    private function kept(int $id, string $panel, array $fields): array
    {
        $kept = json_decode($this->service(Encrypter::class)->decrypt((string) Import::query()->findOrFail($id)->panels), true);
        self::assertIsArray($kept);
        self::assertIsArray($kept[$panel] ?? null, $panel);

        return array_map(static fn(string $field): mixed => $kept[$panel][$field] ?? null, $fields);
    }
}
