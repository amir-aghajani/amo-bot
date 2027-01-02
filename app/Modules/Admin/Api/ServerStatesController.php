<?php

declare(strict_types=1);

namespace App\Modules\Admin\Api;

use App\Core\Http\ApiController;
use App\Core\Scheduling\Budget;
use App\Modules\Auth\Principal;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\ServerService;
use App\Modules\Subscriptions\Services\ServerFreezes;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * «فروش و توقف سرویس‌ها» on a server's page, beside its form: its new purchases and its renewals closed or opened
 * (ServerService::close()), and its services frozen and let run again (ServerFreezes). While the page is open it works
 * the freeze a few seconds per request; the scheduler carries on without it.
 */
final class ServerStatesController extends ApiController
{
    public function __construct(
        private readonly ServerService $servers,
        private readonly ServerFreezes $freezes,
    ) {}

    /**
     * GET /servers/{id}/freeze — whether its services are frozen, and how far that is
     *
     * @param array<string, string> $args
     */
    public function show(Request $request, Response $response, array $args): Response
    {
        return $this->json($response, ['freeze' => $this->freezes->present($this->load(Server::class, $args))]);
    }

    /**
     * POST /servers/{id}/freeze — {reason?, notify?}: its services stand still from now on
     *
     * @param array<string, string> $args
     */
    public function freeze(Request $request, Response $response, array $args): Response
    {
        $server = $this->load(Server::class, $args);
        $this->freezes->freeze($server, $this->input($request), Principal::of($request)->actor());

        return $this->state($response, $server);
    }

    /**
     * PATCH /servers/{id}/freeze — {reason?, notify?}: what the customers of a frozen server are told
     *
     * @param array<string, string> $args
     */
    public function retell(Request $request, Response $response, array $args): Response
    {
        $server = $this->load(Server::class, $args);
        $this->freezes->retell($server, $this->input($request));

        return $this->json($response, ['freeze' => $this->freezes->present($server)]);
    }

    /**
     * POST /servers/{id}/unfreeze — its services run again, each with what it had
     *
     * @param array<string, string> $args
     */
    public function unfreeze(Request $request, Response $response, array $args): Response
    {
        $server = $this->load(Server::class, $args);
        $this->freezes->unfreeze($server, Principal::of($request)->actor());

        return $this->state($response, $server);
    }

    /**
     * POST /servers/{id}/freeze/run — a few seconds' work on it: services switched off, or on again
     *
     * @param array<string, string> $args
     */
    public function run(Request $request, Response $response, array $args): Response
    {
        $server = $this->load(Server::class, $args);
        $this->freezes->run(Budget::screen(), $server);

        return $this->json($response, ['freeze' => $this->freezes->present($server->refresh())]);
    }

    /**
     * PATCH /servers/{id}/closed — {sales_closed?: bool, renewals_closed?: bool}; what is not sent stays
     *
     * @param array<string, string> $args
     */
    public function close(Request $request, Response $response, array $args): Response
    {
        return $this->json($response, ['server' => $this->servers->present($this->servers->close($this->load(Server::class, $args), $this->input($request)))]);
    }

    private function state(Response $response, Server $server): Response
    {
        return $this->json($response, ['server' => $this->servers->present($server), 'freeze' => $this->freezes->present($server)]);
    }
}
