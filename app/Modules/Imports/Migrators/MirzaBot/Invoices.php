<?php

declare(strict_types=1);

namespace App\Modules\Imports\Migrators\MirzaBot;

use App\Modules\Imports\Migrators\Faoxima\Panels as FaoximaPanels;
use App\Modules\Imports\Records\ImportedService;
use App\Modules\Imports\Records\ImportedTest;
use App\Modules\Imports\Staging\Staged;

/**
 * The invoices (`invoice`) of a bot of MirzaBot's line, as the services and free tests they are here: those live on a
 * panel, those the bot believed gone from it (MAYBE_GONE), and the tests each customer took. What each bot keeps its own
 * way it says: the states it calls live, and the names it gives a test and a service of the customer's own making.
 */
final class Invoices
{
    /**
     * A service the bot marked gone from its panel when the panel said «User not found» — on a lookup that sent the
     * client's name unencoded, so wrongly at times (MirzaBot: index.php L881, restore_disabledn.php; Faoxima:
     * ServiceDetail.php L249, Drivers/Marzban.php L250): looked for, and gone only when not there.
     */
    private const MAYBE_GONE = 'disabledn';

    /** A test account whose time is up: the bot's test cron took its client off the panel (cronbot/configtest.php). */
    private const ENDED_TEST = 'disabled';

    /** An invoice the bot never delivered — a test among them, its quota given back. */
    private const UNDELIVERED = ['unpaid', 'unsuccessful'];

    /** A stock config of Faoxima's whose customer asked for their money back, the request still waiting. */
    private const REFUND_PENDING = 'nm_refund_pending';

    /** Where a live service stands (standing()). */
    private const ON_PANEL = 'panel';
    private const STOCK = 'stock';
    private const GONE = 'gone';

    /** A test's traffic as the line keeps it (`Volume`, MB) in bytes. */
    private const MEGABYTE = 1048576;

    /** The most a test is read as having given, whatever its row says: Faoxima's own bounds, 10 TB and ten years. */
    private const TEST_MB_MAX = 10485760;
    private const TEST_HOURS_MAX = 87600;

    /**
     * @param list<string> $live The states of a service whose client is on its panel (`Status`, in lower case)
     * @param list<string> $tests The product names the bot gives a free test account
     * @param list<string> $custom The product names of a service its customer built, which no plan is
     */
    public function __construct(
        private readonly Staged $staged,
        private readonly Panels|FaoximaPanels $panels,
        private readonly array $live,
        private readonly array $tests,
        private readonly array $custom = [],
    ) {}

    /**
     * Whether the bot delivered what an invoice was for (any state but unpaid and unsuccessful), and it was no free test
     * (`$tests`, their product names).
     *
     * @param array<string, ?string> $row
     * @param list<string> $tests
     */
    public static function bought(array $row, array $tests): bool
    {
        return !in_array(self::status($row), ['', ...self::UNDELIVERED], true) && !in_array(Cell::text($row['name_product'] ?? null), $tests, true);
    }

    /**
     * Live services whose clients are on a panel — a config from stock or sold by hand is none —, and those the bot
     * believed gone from it (MAYBE_GONE), looked for there unless a live one has their client's name — of several of one
     * name, the newest: the client of that name on the panel now is the last one the bot made.
     *
     * @return iterable<int, ImportedService>
     */
    public function services(Sold $sold, People $people, int $after = 0): iterable
    {
        $clients = null;
        foreach ($this->staged->rows('invoice', $after) as $seq => $row) {
            if ($this->standing($row) === self::ON_PANEL) {
                yield $seq => $this->service($row, $sold, $people);
            } elseif ($this->believedGone($row)) {
                $clients ??= $this->clients();
                $client = self::client($row);
                if (!isset($clients['live'][$client]) && $clients['newest'][$client][1] === $seq) {
                    yield $seq => $this->service($row, $sold, $people, maybeGone: true);
                }
            }
        }
    }

    /**
     * How many services and tests come (services()), and on which panels; of the live ones, how many are on a panel no
     * connector here speaks to (`stranded`) and how many no plan is found for (`planless`); and the live services that
     * stay: configs from stock or sold by hand (`stock`), and those on a panel the bot no longer has (`gone`). Beside
     * them, the stock configs whose refund still waits (`refunds`).
     *
     * @return array{services: int, tests: int, panels: array<string, int>, stranded: int, planless: int, stock: int, gone: int, refunds: int}
     */
    public function census(Sold $sold, People $people): array
    {
        $census = ['services' => 0, 'tests' => 0, 'panels' => [], 'stranded' => 0, 'planless' => 0, 'stock' => 0, 'gone' => 0, 'refunds' => 0];
        foreach ($this->services($sold, $people) as $service) {
            $census[$service->test ? 'tests' : 'services']++;
            $census['panels'][$service->panelKey] = ($census['panels'][$service->panelKey] ?? 0) + 1;
            if (!$service->maybeGone) {
                $census['stranded'] += $this->panels->hasConnector($service->panelKey) ? 0 : 1;
                $census['planless'] += !$service->test && $service->planKey === null ? 1 : 0;
            }
        }
        foreach ($this->staged->rows('invoice') as $row) {
            $standing = $this->standing($row);
            $census['stock'] += $standing === self::STOCK ? 1 : 0;
            $census['gone'] += $standing === self::GONE ? 1 : 0;
            $census['refunds'] += self::status($row) === self::REFUND_PENDING ? 1 : 0;
        }

        return $census;
    }

    /**
     * The free tests the bot made of each customer, by their key, the newest first — one still live before any ended,
     * then by `time_sell`, else the order they were kept in —: each on its panel with the terms it got there (`Volume`
     * MB, `Service_time` hours) and, while it lives, its service — not one whose making failed, its quota given back.
     *
     * @return array<string, list<ImportedTest>>
     */
    public function testsTaken(): array
    {
        $taken = [];
        foreach ($this->staged->rows('invoice') as $seq => $row) {
            $key = trim((string) ($row['id_user'] ?? ''));
            if ($key === '' || !$this->isTest($row) || in_array(self::status($row), self::UNDELIVERED, true)) {
                continue;
            }
            $panel = Cell::text($row['Service_location'] ?? null);
            $at = Cell::moment($row['time_sell'] ?? null);
            $taken[$key][] = [$this->standing($row) === self::ON_PANEL, $at?->getTimestamp() ?? 0, $seq, new ImportedTest(
                takenAt: $at,
                panelKey: $this->panels->isPanel($panel) ? $panel : null,
                serviceKey: trim((string) ($row['id_invoice'] ?? '')),
                trafficBytes: max(0, min(self::TEST_MB_MAX, Cell::whole($row['Volume'] ?? null))) * self::MEGABYTE,
                durationHours: max(0, min(self::TEST_HOURS_MAX, Cell::whole($row['Service_time'] ?? null))),
                onHold: $this->panels->testsOnHold((string) $panel),
            )];
        }

        return array_map(static function (array $tests): array {
            usort($tests, static fn(array $a, array $b): int => [$b[0], $b[1], $b[2]] <=> [$a[0], $a[1], $a[2]]);

            return array_column($tests, 3);
        }, $taken);
    }

    /**
     * An invoice's state (`Status`), in lower case.
     *
     * @param array<string, ?string> $row
     */
    private static function status(array $row): string
    {
        return strtolower(trim((string) ($row['Status'] ?? '')));
    }

    /** @param array<string, ?string> $row */
    private function isTest(array $row): bool
    {
        return in_array(Cell::text($row['name_product'] ?? null), $this->tests, true);
    }

    /**
     * Where a live service stands: a client on a panel (ON_PANEL), a config from stock (Faoxima's «شبکه ملی»:
     * `source_panel_code`) or sold by hand (STOCK), on a panel the bot no longer has (GONE); null for one not live — a
     * test whose time is up among them. One with no client name to find it by stands there too: its customer paid for it,
     * so the import's report names it as unreadable.
     *
     * @param array<string, ?string> $row
     */
    private function standing(array $row): ?string
    {
        $status = self::status($row);
        if (!in_array($status, $this->live, true) || ($status === self::ENDED_TEST && $this->isTest($row))) {
            return null;
        }
        $panel = Cell::text($row['Service_location'] ?? null);

        return match (true) {
            self::fromStock($row), $this->panels->isManual($panel) => self::STOCK,
            $this->panels->isPanel($panel) => self::ON_PANEL,
            default => self::GONE,
        };
    }

    /**
     * Whether an invoice is a client the bot believed gone (MAYBE_GONE) from a panel it has.
     *
     * @param array<string, ?string> $row
     */
    private function believedGone(array $row): bool
    {
        return self::status($row) === self::MAYBE_GONE && Cell::text($row['username'] ?? null) !== null && !self::fromStock($row)
            && $this->panels->isPanel(Cell::text($row['Service_location'] ?? null));
    }

    /** @param array<string, ?string> $row */
    private static function fromStock(array $row): bool
    {
        return Cell::text($row['source_panel_code'] ?? null) !== null;
    }

    /**
     * An invoice's client: its panel and its name there.
     *
     * @param array<string, ?string> $row
     */
    private static function client(array $row): string
    {
        return Cell::text($row['Service_location'] ?? null) . "\0" . Cell::text($row['username'] ?? null);
    }

    /**
     * The clients of the live services on a panel (`live`), and of those believed gone the newest invoice of each — by
     * `time_sell`, then the order they were kept in — as its moment and row (`newest`).
     *
     * @return array{live: array<string, true>, newest: array<string, array{int, int}>}
     */
    private function clients(): array
    {
        $live = [];
        $newest = [];
        foreach ($this->staged->rows('invoice') as $seq => $row) {
            $client = self::client($row);
            if ($this->standing($row) === self::ON_PANEL) {
                $live[$client] = true;
            } elseif ($this->believedGone($row)) {
                $newest[$client] = max($newest[$client] ?? [PHP_INT_MIN, PHP_INT_MIN], [Cell::moment($row['time_sell'] ?? null)?->getTimestamp() ?? 0, $seq]);
            }
        }

        return ['live' => $live, 'newest' => $newest];
    }

    /**
     * An invoice as a service: its client's name on the panel is the invoice's `username` (3x-ui's client email), its
     * plan the one it was sold under (Sold::planOf()) — none for a test, nor for a service its customer built, renewed at
     * its own prices —, its label the customer's own note, the reminders the bot sent for its term (Line::reminded()).
     *
     * @param array<string, ?string> $row
     */
    private function service(array $row, Sold $sold, People $people, bool $maybeGone = false): ImportedService
    {
        $product = Cell::text($row['name_product'] ?? null);
        $test = $this->isTest($row);
        $panel = (string) Cell::text($row['Service_location'] ?? null);
        $reminded = Line::reminded($row['notifctions'] ?? null);

        return new ImportedService(
            key: trim((string) ($row['id_invoice'] ?? '')),
            customerKey: trim((string) ($row['id_user'] ?? '')),
            panelKey: $panel,
            remoteName: (string) Cell::text($row['username'] ?? null),
            planKey: $test || in_array($product, $this->custom, true) ? null : $sold->planOf($product, $row['Volume'] ?? null, $row['Service_time'] ?? null, $panel),
            label: Cell::text($row['note'] ?? null),
            test: $test,
            reseller: $people->reseller($row['bottype'] ?? null),
            maybeGone: $maybeGone,
            expiryReminded: $reminded['time'],
            trafficReminded: $reminded['volume'],
        );
    }
}
