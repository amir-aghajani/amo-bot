<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Custom;

use App\Core\Exceptions\ValidationException;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Drivers\Custom\CustomPass;
use App\Modules\Providers\Drivers\Custom\CustomWaiver;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Services\ServerReadiness;
use App\Support\Validation;
use Illuminate\Support\Carbon;
use Tests\Support\FakeCustomPanel;
use Tests\TestCase;

/**
 * The owner's choice to sell a «پنل سفارشی» server without a full test run (CustomWaiver), as a save keeps it beside the
 * form (CustomDriver::besideForm()): asked for, it is kept once the read-only checks pass — the panel reached only then,
 * never for one kept of what is saved, nor for a server a pass sells —; left out, the one kept stays while it is of what
 * is saved; false drops it. Kept, it sells the server (problemOf()) while it is of the recipe, address and delivery the
 * server holds, and says who chose it while no pass stands in its place.
 */
final class CustomWaiverTest extends TestCase
{
    private const URL = 'https://panel.example';

    private FakeCustomPanel $panel;

    /** @var list<Server> The drafts the panel was reached for */
    private array $reached = [];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(new Carbon('2026-12-12 09:30:00', 'UTC'));
        $this->app();
        $this->panel = $this->outgoingFake(FakeCustomPanel::class);
    }

    public function testItIsKeptOnlyOfWhatItWasChosenForAndAPassStandsInItsPlace(): void
    {
        $server = self::server();
        $fingerprint = (string) CustomPass::of($server);
        self::assertSame(['fingerprint' => $fingerprint, 'by' => 'owner', 'at' => '2026-12-12T09:30:00+00:00'], CustomWaiver::of($fingerprint, 'owner'));

        self::assertNull(CustomWaiver::kept($server->meta[CustomWaiver::META] ?? null, $fingerprint));
        self::assertNull(CustomWaiver::standing($server));
        self::assertSame(CustomDriver::UNTRIED, $this->driver()->problemOf($server));

        $server->meta = [...$server->meta ?? [], CustomWaiver::META => CustomWaiver::of($fingerprint, 'owner')];
        self::assertNotNull(CustomWaiver::kept($server->meta[CustomWaiver::META] ?? null, $fingerprint));
        self::assertSame(['by' => 'owner', 'at' => '2026-12-12T09:30:00+00:00'], CustomWaiver::standing($server));
        self::assertNull($this->driver()->problemOf($server), 'it sells');
        self::assertNull($this->service(ServerReadiness::class)->problem(self::with($server, ['serves_subscriptions' => true, 'is_active' => true])), 'nothing else in its way');

        foreach (['another address' => ['base_url' => 'https://other.example'], 'another delivery' => ['meta' => [...$server->meta, 'delivery' => 'configs']]] as $case => $change) {
            self::assertSame(CustomDriver::UNTRIED, $this->driver()->problemOf(self::with($server, $change)), $case);
        }
        $changed = RecipeTest::marzban();
        $changed['names']['max'] = 30;
        self::assertSame(CustomDriver::UNTRIED, $this->driver()->problemOf(self::with($server, ['meta' => ['recipe' => Recipe::parse($changed)->toArray()] + $server->meta])), 'another recipe');

        foreach (['no moment' => ['fingerprint' => $fingerprint, 'by' => 'owner'], 'no fingerprint' => ['by' => 'owner', 'at' => 'x'], 'not a record' => 'yes'] as $case => $kept) {
            self::assertNull(CustomWaiver::kept($kept, $fingerprint), $case);
        }

        $server->meta = [...$server->meta, CustomPass::META => $fingerprint];
        self::assertNotNull(CustomWaiver::kept($server->meta[CustomWaiver::META] ?? null, $fingerprint));
        self::assertNull(CustomWaiver::standing($server), 'a pass sells it: no choice is what does');
    }

    public function testASaveAskedToSellUntriedChecksThePanelOnceThenKeepsWhoChoseIt(): void
    {
        [$columns, $fingerprint] = self::columns();

        $kept = $this->driver()->besideForm(['sell_untried' => true], $columns, null, $this->reach(...), 'owner');
        self::assertSame([CustomWaiver::META => ['fingerprint' => $fingerprint, 'by' => 'owner', 'at' => '2026-12-12T09:30:00+00:00']], $kept);
        self::assertCount(1, $this->reached, 'the panel reached for the draft the save describes');
        self::assertSame([self::URL, FakeCustomPanel::PASSWORD], [$this->reached[0]->base_url, $this->reached[0]->password], 'on the form\'s credentials');
        self::assertFalse($this->reached[0]->exists);
        self::assertSame(['POST /api/admin/token'], array_values(array_filter($this->panel->calls, static fn(string $call): bool => !str_starts_with($call, 'GET '))), 'reads alone');

        // Saved with it: asked again, or left out, it stays — the panel not reached again.
        $saved = self::server($kept);
        $this->panel->calls = [];
        Carbon::setTestNow(now()->addDay());
        self::assertSame($kept, $this->driver()->besideForm(['sell_untried' => true], $columns, $saved, $this->reach(...), 'someone else'));
        self::assertSame($kept, $this->driver()->besideForm([], $columns, $saved, $this->reach(...)));
        self::assertSame([[], []], [$this->driver()->besideForm(['sell_untried' => false], $columns, $saved, $this->reach(...)), $this->driver()->besideForm(['sell_untried' => '0'], $columns, $saved, $this->reach(...))], 'false drops it');
        self::assertCount(1, $this->reached);
        self::assertSame([], $this->panel->calls);

        // Of another delivery: dropped, left out; asked for, the panel checked again and it is chosen anew.
        $both = $columns;
        $both['meta']['delivery'] = 'both';
        self::assertSame([], $this->driver()->besideForm([], $both, $saved, $this->reach(...)));
        $anew = $this->driver()->besideForm(['sell_untried' => 'true'], $both, $saved, $this->reach(...), 'someone else');
        self::assertSame(CustomPass::fingerprint(Recipe::parse(RecipeTest::marzban()), self::URL, Delivery::Both), $anew[CustomWaiver::META]['fingerprint'] ?? null);
        self::assertSame('someone else', $anew[CustomWaiver::META]['by'] ?? null);
        self::assertCount(2, $this->reached);

        // Of what is saved, but asked for on another way to the panel or other credentials: checked again.
        $tls = $columns;
        $tls['meta']['verify_tls'] = false;
        $other = $columns;
        $other['username'] = 'another-admin';
        $this->panel->calls = [];
        self::assertSame($kept, $this->driver()->besideForm([], $other, $saved, $this->reach(...)), 'left out: kept, nothing asked');
        $this->driver()->besideForm(['sell_untried' => true], $tls, $saved, $this->reach(...), 'owner');
        self::assertCount(3, $this->reached, 'another TLS check');
        $refused = self::refused(fn() => $this->driver()->besideForm(['sell_untried' => true], $other, $saved, $this->reach(...)));
        self::assertStringStartsWith(sprintf(CustomWaiver::FAILED['test'], ''), $refused['sell_untried'][0], 'another username: checked, and the panel refuses it');
        self::assertTrue(CustomWaiver::sameWay(self::server(), self::server()));
        self::assertFalse(CustomWaiver::sameWay(self::with(self::server(), ['password' => 'other']), self::server()));
    }

    public function testAPassSellsTheServerAndTakesNoChoiceBesideIt(): void
    {
        [$columns, $fingerprint] = self::columns();
        $token = $this->service(CustomPass::class)->token($fingerprint);

        self::assertSame([CustomPass::META => $fingerprint], $this->driver()->besideForm(['recipe_pass' => $token, 'sell_untried' => true], $columns, null, $this->reach(...)));
        $passed = self::server([CustomPass::META => $fingerprint, CustomWaiver::META => CustomWaiver::of($fingerprint, 'owner')]);
        self::assertSame([CustomPass::META => $fingerprint], $this->driver()->besideForm(['sell_untried' => true], $columns, $passed, $this->reach(...)), 'the one kept sells it: the choice dropped');
        self::assertSame([], $this->reached, 'nothing asked');

        // A pass kept of something else stays as it was (it counts again if they come back), and the choice is asked.
        $stale = self::server([CustomPass::META => 'of-something-else']);
        $both = $columns;
        $both['meta']['delivery'] = 'both';
        $kept = $this->driver()->besideForm(['sell_untried' => true], $both, $stale, $this->reach(...), 'owner');
        self::assertSame('of-something-else', $kept[CustomPass::META] ?? null);
        self::assertIsArray($kept[CustomWaiver::META] ?? null);
        self::assertCount(1, $this->reached);
    }

    public function testAFailedCheckOrAnythingButASwitchIsRefusedAndNothingIsKeptWithoutAWayToThePanel(): void
    {
        [$columns] = self::columns();
        $this->panel->refuses = 'GET /api/user/';
        $refused = self::refused(fn() => $this->driver()->besideForm(['sell_untried' => true], $columns, null, $this->reach(...)));
        self::assertStringStartsWith(sprintf(CustomWaiver::FAILED['test'], ''), $refused['sell_untried'][0]);

        self::assertSame([Validation::NOT_A_SWITCH], self::refused(fn() => $this->driver()->besideForm(['sell_untried' => 'maybe'], $columns, null, $this->reach(...)))['sell_untried']);

        $this->expectException(\LogicException::class);
        $this->driver()->besideForm(['sell_untried' => true], $columns, null);
    }

    /** The provider of `$draft`, as the save reaches it — and noted. */
    private function reach(Server $draft): ProviderInterface
    {
        $this->reached[] = $draft;

        return $this->service(ProviderRegistry::class)->forServer($draft);
    }

    private function driver(): CustomDriver
    {
        return $this->service(CustomDriver::class);
    }

    /**
     * The columns a save of the fixture's recipe on the fake panel keeps (as ServerService writes them), and the
     * fingerprint of what they hold.
     *
     * @return array{array<string, mixed>, string}
     */
    private static function columns(): array
    {
        $recipe = Recipe::parse(RecipeTest::marzban());

        return [
            ['base_url' => self::URL, 'api_token' => null, 'username' => FakeCustomPanel::USERNAME, 'password' => FakeCustomPanel::PASSWORD, 'meta' => ['recipe' => $recipe->toArray(), 'delivery' => 'subscription', 'verify_tls' => true, 'timeout' => 30]],
            CustomPass::fingerprint($recipe, self::URL, Delivery::Subscription),
        ];
    }

    /**
     * An unsaved custom server of the fixture's recipe on the fake panel (`$meta` beside it).
     *
     * @param array<string, mixed> $meta
     */
    private static function server(array $meta = []): Server
    {
        return new Server(['name' => 'CP', 'driver' => 'custom', 'base_url' => self::URL, 'username' => FakeCustomPanel::USERNAME, 'password' => FakeCustomPanel::PASSWORD, 'meta' => ['recipe' => Recipe::parse(RecipeTest::marzban())->toArray()] + $meta]);
    }

    /** @param array<string, mixed> $changes */
    private static function with(Server $server, array $changes): Server
    {
        $copy = $server->replicate();
        $copy->forceFill($changes);

        return $copy;
    }

    /**
     * @param \Closure(): mixed $call
     * @return array<string, list<string>>
     */
    private static function refused(\Closure $call): array
    {
        try {
            $call();
        } catch (ValidationException $e) {
            return $e->errors();
        }

        self::fail('nothing refused');
    }
}
