<?php

declare(strict_types=1);

namespace Tests\Unit\Subscriptions;

use App\Core\Scheduling\Budget;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\PanelRound;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Monolog\Handler\TestHandler;
use Tests\TestCase;

/**
 * A scheduled job's round over services: each visited in order until the time is up; a panel that fell silent asked no
 * more in the round, one in backoff not at all — but what is gone from its panel visited all the same —; and one service
 * that fails stops no other.
 */
final class PanelRoundTest extends TestCase
{
    private TestHandler $told;

    /** @var list<int> The services visited, by id */
    private array $visited = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->told = $this->logs();
        Budget::setTestNow(1000.0);
    }

    public function testAPanelThatFellSilentIsAskedNoMoreInTheRoundAndTheOthersAre(): void
    {
        [$silent, $well] = [self::server(1), self::server(2)];
        $services = [self::on(1, $silent), self::on(2, $silent), self::on(3, $well), self::on(4, $silent, SubscriptionStatus::Deleted)];

        $this->round($services, [1 => new ConnectionException(ConnectionFailure::Timeout, 'Operation timed out')]);

        self::assertSame([1, 3, 4], $this->visited, 'the one gone from the silent panel is the shop\'s alone to work on');
        self::assertTrue($this->told->hasWarningThatContains('The removal of service 1 waits'));
    }

    public function testAPanelInBackoffIsNotAsked(): void
    {
        $down = self::server(1, ['last_error' => 'timeout', 'last_checked_at' => now()]);

        $this->round([self::on(1, $down), self::on(2, $down, SubscriptionStatus::Deleted)]);

        self::assertSame([2], $this->visited);
    }

    public function testOneThatFailsStopsNoOtherOnItsPanel(): void
    {
        $server = self::server(1);
        $services = array_map(static fn(int $id): Subscription => self::on($id, $server), range(1, 5));

        $this->round($services, [
            1 => new NotFoundException('no such client'),
            2 => new ServiceBusyException(),
            3 => new ModelNotFoundException(),
            4 => new \RuntimeException('a bug'),
        ]);

        self::assertSame([1, 2, 3, 4, 5], $this->visited);
        self::assertTrue($this->told->hasErrorThatContains('The removal of service 4 broke: a bug'));
        self::assertCount(3, $this->told->getRecords(), 'one deleted meanwhile is nothing to tell');
    }

    public function testItStopsOnceItsTimeIsUp(): void
    {
        $server = self::server(1);

        $this->round([self::on(1, $server), self::on(2, $server), self::on(3, $server)], seconds: 4.0);

        self::assertSame([1, 2], $this->visited, 'each visit takes two of the four seconds');
    }

    /**
     * @param list<Subscription> $services
     * @param array<int, \Throwable> $failures By the service's id
     */
    private function round(array $services, array $failures = [], float $seconds = 60.0): void
    {
        $this->service(PanelRound::class)->each($services, Budget::now() + $seconds, 'removal', function (Subscription $service) use ($failures): void {
            $this->visited[] = $service->id;
            Budget::setTestNow(Budget::now() + 2.0);
            if (isset($failures[$service->id])) {
                throw $failures[$service->id];
            }
        });
    }

    /** @param array<string, mixed> $values */
    private static function server(int $id, array $values = []): Server
    {
        return (new Server())->forceFill(['id' => $id, 'name' => "S{$id}"] + $values);
    }

    private static function on(int $id, Server $server, SubscriptionStatus $status = SubscriptionStatus::Active): Subscription
    {
        return (new Subscription())->forceFill(['id' => $id, 'status' => $status])->setRelation('server', $server);
    }
}
