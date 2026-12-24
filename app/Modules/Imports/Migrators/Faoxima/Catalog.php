<?php

declare(strict_types=1);

namespace App\Modules\Imports\Migrators\Faoxima;

use App\Modules\Imports\Migrators\MirzaBot\Cell;
use App\Modules\Imports\Migrators\MirzaBot\Config;
use App\Modules\Imports\Migrators\MirzaBot\PlanTerms;
use App\Modules\Imports\Migrators\MirzaBot\Sold;
use App\Modules\Imports\Migrators\MirzaBot\Twins;
use App\Modules\Imports\Records\ImportedPlan;
use App\Modules\Imports\Staging\Staged;

/**
 * Faoxima's products as this shop's plans. Faoxima prices its agents apart as MirzaBot does (Twins): a product only its
 * agents see (`agent` n or n2, never f or all) beside a customers' one of the same traffic, days and panels is that plan's
 * agent price, and an agents' product with no twin a plan of its own, only for agents. A plan is sold on its product's
 * panels but those it is hidden from (`hide_panel`) — while the services sold there before keep it, as Faoxima renews
 * them from it —, with the device limit Faoxima held its clients to there (`ip_limit` on 3x-ui and Rebecca, `hwid_limit`
 * on Remnawave) and its first category as Faoxima named it — switched on while Faoxima asked its customers for a
 * category first —, selling the extras at the shop's prices (its panels' one price, where they charged one, comes as the
 * shop's: ShopSettings).
 */
final class Catalog
{
    /** Every panel, as `Location` names it. */
    private const EVERY_PANEL = '/all';

    /** A product's traffic reset that is none (`data_limit_reset`); any other resets it on a schedule. */
    private const NO_RESET = 'no_reset';

    /** Who sees a product, as Faoxima's `agent` lists them: customers (`f`), or everyone. */
    private const FOR_CUSTOMERS = ['f', 'all', 'allusers'];

    /** The connectors that hold a client to `ip_limit` there, and to `hwid_limit`, as Faoxima sent them (PanelProvisioning). */
    private const BY_ADDRESSES = ['3x-ui', 'rebecca'];
    private const BY_DEVICES = ['remnawave'];

    /** The connectors whose panels Faoxima sent a `hwid_limit` to that this shop's connector does not (3x-ui's `limitHwid`, PasarGuard's). */
    private const DEVICES_LOST = ['3x-ui', 'pasarguard'];

    /**
     * @param array<int, ImportedPlan> $plans By their place in Faoxima's order, from 1
     * @param array<string, list<string>> $byCategory A category's name → the plans listed under it beside their first
     * @param array<string, array{place: int, name: string}> $categories
     */
    private function __construct(
        private readonly array $plans,
        /** Which plan a product, or a service, was sold under. */
        public readonly Sold $sold,
        private readonly array $byCategory,
        /** Whether some product had a price only for advanced agents (n2), which no plan keeps apart. */
        public readonly bool $seniorPrices,
        /** How many products had options no plan here keeps: a device limit its panels held to apart, one purchase each, traffic reset on a schedule. */
        public readonly int $withOptions,
        /** How many panels' prices of extra traffic and days do not come as the shop's (LinePanels::extrasLeft()): charged apart, or their agents' own. */
        public readonly int $extrasLeft,
        /** The bot's categories by their names folded (PlanTerms::fold()), with their place and name. */
        private readonly array $categories,
    ) {}

    /**
     * The staged copy's products, paired and keyed (`code_product`, else the product's id) — in Faoxima's order, or, while
     * it asked for a category first on any panel, its categories' order and theirs within each.
     */
    public static function of(Staged $staged, Panels $panels): self
    {
        $config = Config::of($staged);
        $categories = PlanTerms::categories($staged->all('category'), static function (array $row): array {
            $position = Cell::whole($row['position'] ?? null);

            return [$position === 0, $position, Cell::whole($row['id'] ?? null)];
        });
        $ids = [];
        foreach ($staged->all('category') as $row) {
            $id = Cell::text($row['id'] ?? null);
            $name = Cell::text($row['remark'] ?? null);
            if ($id !== null && $name !== null) {
                $ids[$id] ??= $categories[PlanTerms::fold($name)]['name'] ?? $name;
            }
        }
        /** @var array<int, array{row: array<string, ?string>, key: string, panels: list<string>|null, listed: list<string>|null, forCustomers: bool, tier: ?string, twin: string, category: ?string, categories: list<string>, price: string}> $products */
        $products = [];
        $keys = [];
        foreach ($staged->rows('product') as $seq => $row) {
            $seen = array_map(strtolower(...), Cell::list($row['agent'] ?? null));
            $listed = self::panelKeys($row, $panels);
            $panelKeys = self::unhidden($row, $listed, $panels);
            $soldOn = $panelKeys ?? [self::EVERY_PANEL];
            sort($soldOn);
            // Faoxima's codes are four random hex digits: one that repeats is the product's id instead.
            $code = Cell::text($row['code_product'] ?? null);
            $key = $code !== null && !isset($keys[$code]) ? $code : '#' . (Cell::text($row['id'] ?? null) ?? $seq);
            $keys[$key] = true;
            // Each category as Faoxima names it, by its name whatever the case or by its id (Categories::nmSellableCategoryRows()).
            $named = array_values(array_unique(array_map(static fn(string $token): string => $categories[PlanTerms::fold($token)]['name'] ?? $ids[$token] ?? $token, Cell::list($row['category'] ?? null))));
            $products[$seq] = [
                'row' => $row,
                'key' => $key,
                'panels' => $panelKeys,
                'listed' => $listed,
                'forCustomers' => $seen === [] || array_intersect($seen, self::FOR_CUSTOMERS) !== [],
                'tier' => array_values(array_intersect(Twins::TIERS, $seen))[0] ?? null,
                'twin' => PlanTerms::readable($row) ? implode('|', [Cell::number($row['Volume_constraint'] ?? null) ?? '0', Cell::whole($row['Service_time'] ?? null), implode(',', $soldOn)]) : "#{$seq}",
                'category' => $named[0] ?? null,
                'categories' => $named,
                'price' => Cell::amount($row['price_product'] ?? null),
            ];
        }
        [$twinOf, $agentPrices] = Twins::pair($products);

        $plans = [];
        $byCategory = [];
        $sold = [];
        $seniorPrices = false;
        $withOptions = 0;
        $shown = false;
        // The customers' products first: a name both carry is the customers' plan.
        uasort($products, static fn(array $a, array $b): int => $b['forCustomers'] <=> $a['forCustomers']);
        foreach ($products as $seq => $product) {
            $row = $product['row'];
            $name = Cell::text($row['name_product'] ?? null);
            $traffic = Cell::number($row['Volume_constraint'] ?? null) ?? '0';
            $days = Cell::whole($row['Service_time'] ?? null);
            $planKey = isset($twinOf[$seq]) ? $products[$twinOf[$seq]]['key'] : $product['key'];
            $onPanels = array_values(array_filter($product['panels'] ?? $panels->panels(), $panels->hasConnector(...)));
            $drivers = array_map(static fn(string $panel): string => (string) $panels->driver($panel), $onPanels);
            $ip = Cell::whole($row['ip_limit'] ?? null);
            $hwid = Cell::whole($row['hwid_limit'] ?? null);
            $devices = PlanTerms::devices($drivers, static fn(string $driver): int => match (true) {
                in_array($driver, self::BY_ADDRESSES, true) => $ip,
                in_array($driver, self::BY_DEVICES, true) => $hwid,
                default => 0,
            });
            if (!isset($twinOf[$seq])) {
                $asked = $product['category'] !== null && array_filter($onPanels === [] ? $panels->panels() : $onPanels, static fn(string $panel): bool => $panels->asksCategory($panel, $config)) !== [];
                $shown = $shown || $asked;
                $plans[$seq] = new ImportedPlan(
                    key: $product['key'],
                    name: $name ?? 'پلن ' . $product['key'],
                    category: $product['category'],
                    price: $product['price'],
                    agentPrice: $agentPrices[$seq]['n'] ?? $agentPrices[$seq]['n2'] ?? null,
                    trafficGb: $traffic,
                    durationDays: max(0, $days),
                    ipLimit: $devices ?? 0,
                    note: Cell::text($row['note'] ?? null),
                    panelKeys: $product['panels'],
                    agentsOnly: !$product['forCustomers'],
                    categoryShown: $asked,
                    readable: PlanTerms::readable($row),
                );
            }
            foreach (array_slice($product['categories'], 1) as $category) {
                $byCategory[$category][] = $planKey;
            }
            // Bought before it was hidden from a panel, a service there still renews from it.
            $sold[] = ['key' => $product['key'], 'name' => $name, 'volume' => PlanTerms::readable($row) ? $traffic : '', 'days' => $days, 'panels' => $product['listed'], 'plan' => $planKey];
            $seniorPrices = $seniorPrices || (!$product['forCustomers'] && $product['tier'] === 'n2');
            $reset = Cell::text($row['data_limit_reset'] ?? null);
            $devicesLost = $devices === null || ($hwid > 0 && array_intersect($drivers, self::DEVICES_LOST) !== []);
            $withOptions += $devicesLost || trim((string) ($row['one_buy_status'] ?? '')) === '1' || ($reset !== null && $reset !== self::NO_RESET) ? 1 : 0;
        }
        // In Faoxima's own order: by position, those without one (0) last, then by id — within their categories' while it asked for one.
        $order = static function (int $seq) use ($products, $plans, $categories, $shown): array {
            $position = Cell::whole($products[$seq]['row']['position'] ?? null);
            $category = $shown ? $categories[PlanTerms::fold((string) $plans[$seq]->category)]['place'] ?? PHP_INT_MAX : 0;

            return [$category, $position === 0, $position, Cell::whole($products[$seq]['row']['id'] ?? null), $seq];
        };
        uksort($plans, static fn(int $a, int $b): int => $order($a) <=> $order($b));
        $plans = $plans === [] ? [] : array_combine(range(1, count($plans)), array_values($plans));

        return new self($plans, new Sold($sold), array_map(static fn(array $keys): array => array_values(array_unique($keys)), $byCategory), $seniorPrices, $withOptions, count($panels->extrasLeft($config)), $categories);
    }

    /**
     * The plans in Faoxima's own order (of()), each keyed by its place in it (1, 2, …) — not its product's seq, which
     * follows the order the rows were staged in —, after the `$after`th. The staged copy never changes, so a place stays
     * the plan's whenever the import goes on.
     *
     * @return iterable<int, ImportedPlan>
     */
    public function plans(int $after = 0): iterable
    {
        foreach ($this->plans as $place => $plan) {
            if ($place > $after) {
                yield $place => $plan;
            }
        }
    }

    /** How many plans the products make. */
    public function count(): int
    {
        return count($this->plans);
    }

    /**
     * The categories as a discount code names them (`code_category`: Faoxima's names, matched whatever their case), as
     * the plans file under them.
     *
     * @param list<string> $names
     * @return list<string>
     */
    public function categoriesNamed(array $names): array
    {
        return array_values(array_unique(array_map(fn(string $name): string => $this->categories[PlanTerms::fold($name)]['name'] ?? $name, $names)));
    }

    /**
     * The plans listed under the categories named beside the first category they are filed under here (a plan keeps one).
     *
     * @param list<string> $categories As categoriesNamed() gives them
     * @return list<string>
     */
    public function alsoIn(array $categories): array
    {
        return array_values(array_unique(array_merge(...array_map(fn(string $category): array => $this->byCategory[$category] ?? [], $categories))));
    }

    /**
     * The panels a product is listed on (`Location`: names, or «/all»); null for every one. A panel Faoxima no longer has,
     * or a «فروش دستی» one, is none.
     *
     * @param array<string, ?string> $row
     * @return list<string>|null
     */
    private static function panelKeys(array $row, Panels $panels): ?array
    {
        $names = Cell::list($row['Location'] ?? null);
        if ($names === [] || in_array(self::EVERY_PANEL, $names, true)) {
            return null;
        }

        return array_values(array_filter($names, $panels->isPanel(...)));
    }

    /**
     * The panels a product is sold on: those it is listed on (`$listed`, null for every one) but the ones it is hidden from
     * (`hide_panel`, their names: Faoxima keeps it from a purchase there — CatalogKeyboard::products() —, not a renewal).
     *
     * @param array<string, ?string> $row
     * @param list<string>|null $listed
     * @return list<string>|null
     */
    private static function unhidden(array $row, ?array $listed, Panels $panels): ?array
    {
        $hidden = array_map(strval(...), array_filter(Cell::json($row['hide_panel'] ?? null), 'is_scalar'));

        return $hidden === [] ? $listed : array_values(array_diff($listed ?? $panels->panels(), $hidden));
    }
}
