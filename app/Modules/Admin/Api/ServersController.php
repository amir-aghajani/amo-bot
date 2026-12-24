<?php

declare(strict_types=1);

namespace App\Modules\Admin\Api;

use App\Core\Http\ApiController;
use App\Core\Http\LongRunning;
use App\Modules\Auth\Principal;
use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Drivers\Custom\CustomWaiver;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\ServerService;
use App\Support\Input;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The servers (panel connections, the owner's): added and changed by their connector's form (ServerService). Credentials
 * are stored encrypted and never sent back — a server's form says only whether one is kept. A «پنل سفارشی» saved to sell
 * without a full test run (`sell_untried`) is checked on its panel first (CustomWaiver).
 */
final class ServersController extends ApiController
{
    /** The time limit a save that checks the panel is given (LongRunning): the checks, the first check of a new server, and some to answer in. */
    private const CHECKED_LIMIT = CustomWaiver::SECONDS + 90;

    /**
     * The longest adding a server takes, a «پنل سفارشی»'s checks (CustomWaiver::SECONDS) and its first check together —
     * as a test run, under the cut of about 100 seconds a proxy in front of the shop may make: its answer reaches the
     * owner, who never adds it twice for a lost one.
     */
    private const ADD_SECONDS = 85;

    public function __construct(
        private readonly ServerService $servers,
    ) {}

    /** GET /servers/drivers — the connector picker, each connector with a server's form on it. */
    public function drivers(Request $request, Response $response): Response
    {
        return $this->json($response, ['drivers' => $this->servers->drivers()]);
    }

    /** GET /servers */
    public function index(Request $request, Response $response): Response
    {
        return $this->json($response, ['servers' => $this->servers->all()]);
    }

    /**
     * GET /servers/{id}
     *
     * @param array<string, string> $args
     */
    public function show(Request $request, Response $response, array $args): Response
    {
        return $this->detail($response, $this->load(Server::class, $args));
    }

    /** POST /servers — check its connector's form, store, then run a first check within what is left of ADD_SECONDS. */
    public function store(Request $request, Response $response): Response
    {
        $started = now()->getTimestamp();
        $input = $this->checking($this->input($request));
        $server = $this->servers->create($input, Principal::of($request)->name);
        $probe = $this->servers->check($server, self::ADD_SECONDS - (now()->getTimestamp() - $started));

        return $this->json($response, ['server' => $this->servers->present($server), 'probe' => $probe], 201);
    }

    /**
     * PUT /servers/{id} — a blank secret keeps the stored one while the address stays on its host.
     *
     * @param array<string, string> $args
     */
    public function update(Request $request, Response $response, array $args): Response
    {
        $server = $this->load(Server::class, $args);
        $server = $this->servers->update($server, $this->checking($this->input($request)), Principal::of($request)->name);

        return $this->json($response, ['server' => $this->servers->present($server)]);
    }

    /**
     * `$input` as it is — a «پنل سفارشی» save that may wait on the panel (`sell_untried` on: CustomWaiver::check()) going
     * on when the caller hangs up.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function checking(array $input): array
    {
        if (($input['driver'] ?? null) === CustomDriver::KEY && Input::truthy($input['sell_untried'] ?? null)) {
            LongRunning::keepGoing(self::CHECKED_LIMIT);
        }

        return $input;
    }

    /**
     * DELETE /servers/{id} — refused (409) while any service is on it.
     *
     * @param array<string, string> $args
     */
    public function destroy(Request $request, Response $response, array $args): Response
    {
        $this->servers->delete($this->load(Server::class, $args));

        return $this->noContent($response);
    }

    /** POST /servers/test — probe the form's input without saving anything. */
    public function test(Request $request, Response $response): Response
    {
        return $this->json($response, ['probe' => $this->servers->probeInput($this->input($request))]);
    }

    /**
     * POST /servers/{id}/test — probe a stored server and keep what it found.
     *
     * @param array<string, string> $args
     */
    public function check(Request $request, Response $response, array $args): Response
    {
        $server = $this->load(Server::class, $args);
        $probe = $this->servers->check($server);

        return $this->json($response, ['server' => $this->servers->present($server), 'probe' => $probe, 'inbounds' => $this->servers->presentInbounds($server)]);
    }

    /**
     * POST /servers/{id}/inbounds/sync — 502 when the panel cannot list them.
     *
     * @param array<string, string> $args
     */
    public function syncInbounds(Request $request, Response $response, array $args): Response
    {
        $server = $this->load(Server::class, $args);
        $this->servers->syncInbounds($server);

        return $this->detail($response, $server);
    }

    /**
     * PATCH /servers/{id}/inbounds/{inbound} — {is_selectable: bool}.
     *
     * @param array<string, string> $args
     */
    public function updateInbound(Request $request, Response $response, array $args): Response
    {
        $server = $this->load(Server::class, $args);
        $inbound = $server->inbounds()->findOrFail($this->routeId($args, 'inbound'));
        $this->servers->setSelectable($inbound, $this->switch($request, 'is_selectable'));

        return $this->json($response, ['inbounds' => $this->servers->presentInbounds($server)]);
    }

    private function detail(Response $response, Server $server): Response
    {
        return $this->json($response, ['server' => $this->servers->present($server), 'inbounds' => $this->servers->presentInbounds($server)]);
    }
}
