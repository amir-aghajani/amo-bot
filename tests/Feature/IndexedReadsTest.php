<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Http\Urls;
use App\Modules\Bots\Models\Bot;
use App\Modules\Payments\Drivers\Rialit\RialitGateway;
use App\Modules\Telegram\Reports\DailyReport;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\HttpTestCase;

/**
 * What a shop's screens and its daily report add up over every payment or order comes off an index alone, and a
 * gateway's webhook finds its payment by one (the indexes of `payments` and `orders`, database/schema.php): a column such
 * a sum begins to read joins its index. Asked of SQLite's planner, on the queries as the shop sends them.
 */
final class IndexedReadsTest extends HttpTestCase
{
    public function testTheTakingsAreAddedUpFromTheIndexAlone(): void
    {
        $this->loginAsAdmin();
        $this->cardMethod();

        // The dashboard's period and its days; the report's two days — one query, asked twice — and its methods; the
        // payments screen's total.
        $this->assertCovered('payments_worth_index', 2, $this->plans('payments', 'SUM(', fn() => $this->get('/api/admin/dashboard')));
        $this->assertCovered('payments_worth_index', 2, $this->plans('payments', '"worth"', fn() => $this->service(DailyReport::class)->figures(Carbon::now())));
        $this->assertCovered('payments_worth_index', 1, $this->plans('payments', 'tally_amount', fn() => $this->get('/api/admin/payments')));
    }

    public function testThePaymentsOfSomeDaysAreAddedUpFromTheIndexAlone(): void
    {
        $this->loginAsAdmin();

        $this->assertCovered('payments_day_index', 1, $this->plans('payments', 'tally_amount', fn() => $this->get('/api/admin/payments?from=2026-12-01&to=2026-12-02')));
    }

    public function testTheOrdersOfSomeDaysAreCountedAndAddedUpFromTheIndexAlone(): void
    {
        $this->loginAsAdmin();

        // The dashboard's period and its days; the orders screen's total between two dates.
        $this->assertCovered('orders_day_index', 2, $this->plans('orders', ' AS day', fn() => $this->get('/api/admin/dashboard')) + $this->plans('orders', 'this_period', fn() => $this->get('/api/admin/dashboard')));
        $this->assertCovered('orders_day_index', 1, $this->plans('orders', 'tally_amount', fn() => $this->get('/api/admin/orders?from=2026-12-01&to=2026-12-02')));
    }

    public function testTheOrdersSoldAreAddedUpFromTheIndexAlone(): void
    {
        $this->loginAsAdmin();

        $this->assertCovered('orders_tally_index', 1, $this->plans('orders', 'tally_amount', fn() => $this->get('/api/admin/orders')));
        $this->assertCovered('orders_tally_index', 1, $this->plans('orders', 'tally_amount', fn() => $this->get('/api/admin/orders?type=purchase')));
    }

    public function testAGatewaysWebhookFindsItsPaymentByItsReference(): void
    {
        $this->config(['app.url' => 'https://shop.example']);
        $rialit = $this->rialit();
        $rikhtam = $this->rikhtam();
        $this->rialitMethod();
        $this->rikhtamMethod();
        $named = $rialit->webhook('payment.paid', 'aToken');

        $plans = $this->plans('payments', '"reference"', function () use ($named, $rikhtam): void {
            $this->webhook(str_replace('{driver:[a-z0-9]+}', RialitGateway::key(), Urls::PAYMENT_WEBHOOK), $named['body'], $named['headers']);
            $this->webhook(str_replace('{bot:[0-9]+}', (string) Bot::MAIN, Urls::RIKHTAM_WEBHOOK), http_build_query($rikhtam->cryptoPaid('inv_unknown')), ['Content-Type' => 'application/x-www-form-urlencoded']);
        });

        self::assertCount(2, $plans, implode("\n", array_keys($plans)));
        foreach ($plans as $sql => $plan) {
            self::assertStringContainsString('(payment_method_id=? AND reference=?)', $plan, $sql);
        }
    }

    /**
     * The queries `$work` asks of `$table` whose words hold `$holding`, each with its plan as SQLite tells it.
     *
     * @param \Closure(): mixed $work
     * @return array<string, string>
     */
    private function plans(string $table, string $holding, \Closure $work): array
    {
        $asked = [];
        $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$asked, $table, $holding): void {
            // The table a query is of comes after its first `from`; another's may be asked in a subquery of it.
            $of = explode(' from ', $query->sql, 2)[1] ?? '';
            if (str_starts_with($of, self::sqlTable($table) . ' where ') && str_contains($query->sql, $holding)) {
                $asked[$query->sql] = $query->connection->prepareBindings($query->bindings);
            }
        }, $work);

        $plans = [];
        foreach ($asked as $sql => $bindings) {
            $plans[$sql] = implode("\n", array_column($this->db()->select('EXPLAIN QUERY PLAN ' . $sql, $bindings), 'detail'));
        }

        return $plans;
    }

    /** @param array<string, string> $plans */
    private function assertCovered(string $index, int $queries, array $plans): void
    {
        self::assertCount($queries, $plans, implode("\n", array_keys($plans)));
        foreach ($plans as $sql => $plan) {
            self::assertStringContainsString("USING COVERING INDEX {$index} ", $plan, $sql);
        }
    }

    /** @param array<string, string> $headers */
    private function webhook(string $path, string $body, array $headers): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'https://shop.example' . $path)->withBody((new StreamFactory())->createStream($body));
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        self::assertSame(200, $this->app()->http()->handle($request)->getStatusCode(), $path);
    }
}
