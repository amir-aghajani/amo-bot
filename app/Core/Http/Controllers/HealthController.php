<?php

declare(strict_types=1);

namespace App\Core\Http\Controllers;

use App\Core\Application;
use App\Core\Database\DatabaseManager;
use App\Core\Http\ApiController;
use App\Core\Installation;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * GET /health — the liveness probe for uptime monitors: 200, or 503 while the database is not set, does not answer, or waits
 * for its upgrades (the shop is held then: Installation::isBehind()). Public, so it names nothing about the server — no PHP version, and not why the database failed (that names the host; the log has it).
 */
final class HealthController extends ApiController
{
    public function __construct(
        private readonly Installation $installation,
        private readonly DatabaseManager $database,
    ) {}

    public function __invoke(Request $request, Response $response): Response
    {
        $database = $this->database->answers();
        $status = match (true) {
            !$database => 'degraded',
            $this->installation->isBehind() => 'updating',
            default => 'ok',
        };

        return $this->json($response, [
            'status' => $status,
            'version' => Application::VERSION,
            'installed' => $this->installation->isInstalled(),
            'database' => match (true) {
                $database => 'ok',
                $this->database->isChosen() => 'unavailable',
                default => 'not_set',
            },
        ], $status === 'ok' ? 200 : 503);
    }
}
