<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\NxPanel;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\NxPanel\NxPanelDriver;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\PanelFailures;
use Tests\TestCase;

/**
 * A new link on NX-Panel is two writes, the subscription id and then the credentials, and the answer of either may be
 * lost: the user is read, and what is there decides — the change goes on, is undone, or is said to be there in part.
 */
final class NxPanelLostRotationTest extends TestCase
{
    use CatchesPanelFailures;

    private KeepingPanel $panel;

    /** @return iterable<string, array{NetworkException|Response}> The answers that leave a write open on NX-Panel, a page of a success among them */
    public static function losses(): iterable
    {
        foreach (PanelFailures::all() as $case => [$failure, $mayHave]) {
            if ($mayHave || ($failure instanceof Response && $failure->getStatusCode() === 200)) {
                yield $case => [$failure];
            }
        }
    }

    #[DataProvider('losses')]
    public function testAWriteThePanelMadeWithoutAnAnswerIsGoneOnFrom(NetworkException|Response $lost): void
    {
        foreach ([1, 2] as $write) {
            $provider = $this->provider();
            $before = $this->panel->user;
            $this->panel->losses = [$write => [true, $lost]];

            $client = $provider->rotateClientCredentials('amir_1');

            self::assertSame(['subId', 'config'], $this->panel->patches, "write {$write}: each sent once");
            self::assertSame($this->panel->link(), $client->subscriptionUrl);
            self::assertNotSame($before['subId'], $this->panel->user['subId']);
            self::assertNotSame($before['config']['uuid'], $this->panel->user['config']['uuid'], "write {$write}: the old configs stopped too");
        }
    }

    #[DataProvider('losses')]
    public function testAWriteThePanelNeverMadeLeavesTheUserAsItWas(NetworkException|Response $lost): void
    {
        foreach ([1 => ['subId'], 2 => ['subId', 'config', 'subId']] as $write => $patches) {
            $provider = $this->provider();
            $before = $this->panel->user;
            $this->panel->losses = [$write => [false, $lost]];

            $e = self::failure(static fn() => $provider->rotateClientCredentials('amir_1'));

            self::assertFalse($e->mayHaveBeenDone(), "write {$write}: nothing changed");
            self::assertSame($patches, $this->panel->patches, "write {$write}: the old id put back once the new one was in");
            self::assertEquals($before, $this->panel->user);
        }
    }

    /** Its link new or not, nobody knows of the rest: whoever asks must not take the new link for the whole change. */
    public function testAWriteThePanelCannotBeAskedAboutIsAChangeMaybeThereInPart(): void
    {
        [$timeout] = PanelFailures::all()['timed out once sent'];
        foreach ([1, 2] as $write) {
            foreach ([true, false] as $done) {
                $provider = $this->provider();
                $this->panel->losses = [$write => [$done, $timeout]];
                $this->panel->silent = 1;

                $e = self::failure(static fn() => $provider->rotateClientCredentials('amir_1'));

                self::assertSame([true, true], [$e->mayHaveBeenDone(), $e->maybeInPart()], "write {$write}");
                self::assertCount($write, $this->panel->patches, "write {$write}: nothing more is sent");
            }
        }

        // New credentials refused, and the old id not taken back: a new link over the old configs.
        $provider = $this->provider();
        $this->panel->losses = [2 => [false, new Response(400, ['Content-Type' => 'application/json'], '{"error":"config.ss16 must be 16 bytes"}')], 3 => [false, $timeout]];
        $e = self::failure(static fn() => $provider->rotateClientCredentials('amir_1'));
        self::assertSame([true, true], [$e->mayHaveBeenDone(), $e->maybeInPart()]);
    }

    /** Both writes answered as done, the user's read after the second lost: the change is whole, its link says so. */
    public function testAReadLostAfterBothWritesIsNoChangeInPart(): void
    {
        $provider = $this->provider();
        $this->panel->losses = [2 => [true, new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}')]];
        $this->panel->silent = 1;

        $e = self::failure(static fn() => $provider->rotateClientCredentials('amir_1'));

        self::assertSame([true, false], [$e->mayHaveBeenDone(), $e->maybeInPart()]);
    }

    private function provider(): ProviderInterface
    {
        $this->app(); // the encrypter the Server's casts need
        $this->panel = new KeepingPanel();
        $server = new Server(['name' => 'NX', 'driver' => 'nxpanel', 'base_url' => 'https://nx.example:28431/k3Yp9', 'api_token' => 'nxt_4f9a1c7e2b8d6a3f5e0c9b7a1d2e4f6a8c0b3d5e']);

        return (new NxPanelDriver())->connect($server, new PanelHttp(new Client(['handler' => HandlerStack::create($this->panel)]), new NullLogger()));
    }
}
