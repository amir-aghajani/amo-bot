<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Subscriptions\Exceptions\ChangeUnsureException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use GuzzleHttp\HandlerStack;
use Tests\HttpTestCase;
use Tests\Support\PanelFailures;
use Tests\Unit\Providers\NxPanel\KeepingPanel;

/**
 * «تغییر لینک» of a service on NX-Panel, whose change is two writes: what the shop says of one whose answer was lost —
 * changed only when the old configs stopped too.
 */
final class NxPanelNewLinkTest extends HttpTestCase
{
    private const OLD = 'https://sub.example.com/sub/a1b2c3d4e5f60718';

    private KeepingPanel $panel;

    private Subscription $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->panel = new KeepingPanel();
        $this->panelHttp();
        $transport = $this->app()->container()->get('http.transport');
        self::assertInstanceOf(HandlerStack::class, $transport);
        $transport->setHandler($this->panel);
        $server = $this->panelServer('NX', ['driver' => 'nxpanel', 'base_url' => 'https://nx.example:28431/k3Yp9', 'api_token' => 'nxt_4f9a1c7e2b8d6a3f5e0c9b7a1d2e4f6a8c0b3d5e', 'serves_subscriptions' => true]);
        $this->service = $this->subscription($this->customer(['username' => 'amir']), $this->plan([], $server), $server, 'amir_1', ['subscription_url' => self::OLD]);
    }

    /** The new link is in and nobody knows of the credentials: the old configs may work on, so it is never "changed". */
    public function testALinkChangedWithoutItsCredentialsKnownToBeIsAnUnsureChange(): void
    {
        [$timeout] = PanelFailures::all()['timed out once sent'];
        foreach ([1, 2] as $write) {
            $this->panel->patches = [];
            $this->panel->losses = [$write => [$write === 1, $timeout]];
            $this->panel->silent = 1;

            try {
                $this->rotate();
                self::fail("write {$write}: the old configs work on");
            } catch (ChangeUnsureException) {
                self::assertSame($this->panel->link(), $this->service->refresh()->subscription_url, "write {$write}: the link the panel has now is kept");
                self::assertSame('b1c0e3f4-1234-4abc-8def-0123456789ab', $this->panel->user['config']['uuid']);
            }
        }

        // Asked again, it is changed whole.
        $this->panel->losses = [];
        $this->rotate();
        self::assertSame($this->panel->link(), $this->service->refresh()->subscription_url);
        self::assertNotSame('b1c0e3f4-1234-4abc-8def-0123456789ab', $this->panel->user['config']['uuid']);
    }

    public function testCredentialsThePanelNeverTookLeaveTheOldLinkAndSaySo(): void
    {
        [$timeout] = PanelFailures::all()['timed out once sent'];
        $this->panel->losses = [2 => [false, $timeout]];

        try {
            $this->rotate();
            self::fail('nothing changed');
        } catch (ProviderException $e) {
            self::assertNotInstanceOf(ChangeUnsureException::class, $e);
            self::assertSame([self::OLD, self::OLD], [$this->service->refresh()->subscription_url, $this->panel->link()]);
        }
    }

    private function rotate(): void
    {
        $this->service(ProvisioningService::class)->rotateLink($this->service->refresh());
    }
}
