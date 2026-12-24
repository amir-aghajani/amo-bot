<?php

declare(strict_types=1);

namespace App\Modules\Imports\Migrators\MirzaBot;

/**
 * What a plan of a bot of MirzaBot's line keeps beyond its product's traffic, days and price, decided from the panels it
 * is sold on, as each bot held its products there: its devices — one limit a plan, which only the connectors that
 * enforce one send —, and the order of its categories.
 */
final class PlanTerms
{
    /** The connectors that hold a client to a plan's devices (Capabilities::$ipLimit): elsewhere the limit is never sent. */
    private const DEVICE_LIMITED = ['3x-ui', 'rebecca', 'remnawave', 'nxpanel', 'hmpanel'];

    /**
     * A product's terms that read as free or without a limit when they are 0, each with the least above it a plan keeps: a
     * Toman, 0.01 GB, a day, a device (`limit_ip` MirzaBot's, `ip_limit` and `hwid_limit` Faoxima's).
     */
    private const LEAST = ['price_product' => '1', 'Volume_constraint' => '0.01', 'Service_time' => '1', 'limit_ip' => '1', 'ip_limit' => '1', 'hwid_limit' => '1'];

    /**
     * Whether a product's price, traffic, days and device limits are each 0, or a number of at least the least a plan keeps
     * (or left empty, as each bot does for none): any other would read as 0, free or unlimited, so it comes as no plan
     * (ImportedPlan::$readable) and pairs with none.
     *
     * @param array<string, ?string> $product
     */
    public static function readable(array $product): bool
    {
        foreach (self::LEAST as $term => $least) {
            $number = Cell::number($product[$term] ?? null) ?? '0';
            if (!Cell::readable($product[$term] ?? null) || ($number !== '0' && bccomp($number, $least, 6) < 0)) {
                return false;
            }
        }

        return true;
    }

    /**
     * A plan's devices: the limit the bot held a client to on the panels it is sold on whose connector here enforces one
     * (`$heldTo`, by that connector) — 0 where none does —; null when those panels' limits differ, which one plan cannot
     * keep.
     *
     * @param list<string> $drivers The connectors of the panels it is sold on
     * @param \Closure(string): int $heldTo
     */
    public static function devices(array $drivers, \Closure $heldTo): ?int
    {
        $limits = [];
        foreach (array_unique($drivers) as $driver) {
            if (in_array($driver, self::DEVICE_LIMITED, true)) {
                $limits[max(0, $heldTo($driver))] = true;
            }
        }

        return count($limits) > 1 ? null : (int) (array_key_first($limits) ?? 0);
    }

    /**
     * The places of a bot's categories in its own order (its `category` rows, sorted by `$order`), by their names folded
     * (fold()), each with its name as the bot shows it.
     *
     * @param list<array<string, ?string>> $rows
     * @param \Closure(array<string, ?string>): array<int, mixed> $order
     * @return array<string, array{place: int, name: string}>
     */
    public static function categories(array $rows, \Closure $order): array
    {
        usort($rows, static fn(array $a, array $b): int => $order($a) <=> $order($b));
        $places = [];
        foreach ($rows as $row) {
            $name = Cell::text($row['remark'] ?? null);
            if ($name !== null) {
                $places[self::fold($name)] ??= ['place' => count($places) + 1, 'name' => $name];
            }
        }

        return $places;
    }

    /** A category's name as the bots match one: trimmed, in lower case. */
    public static function fold(string $name): string
    {
        return mb_strtolower(trim($name), 'UTF-8');
    }
}
