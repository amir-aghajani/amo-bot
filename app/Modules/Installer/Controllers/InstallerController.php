<?php

declare(strict_types=1);

namespace App\Modules\Installer\Controllers;

use App\Core\Http\ApiController;
use App\Core\Http\LongRunning;
use App\Modules\Installer\Services\Installer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * /api/install: the web installer's steps. Open only until the shop is installed and only with the install key; each
 * step answers with the installation's status, or a 422 saying what to fix.
 */
final class InstallerController extends ApiController
{
    /** Seconds the tables' request may work: its own share of them, with one slow statement more. */
    private const TIME_LIMIT = 120;

    public function __construct(private readonly Installer $installer) {}

    /** GET /api/install */
    public function status(Request $request, Response $response): Response
    {
        return $this->json($response, $this->installer->status());
    }

    /** POST /api/install/database — {driver, …its form's fields}: a secret left blank is empty */
    public function database(Request $request, Response $response): Response
    {
        $this->installer->saveDatabase($this->input($request));

        return $this->status($request, $response);
    }

    /** POST /api/install/tables — the tables, on the database the previous step wrote; asked again until all are there */
    public function tables(Request $request, Response $response): Response
    {
        LongRunning::keepGoing(self::TIME_LIMIT);
        $this->installer->createTables();

        return $this->status($request, $response);
    }

    /** POST /api/install/admin — {username, password, password_confirmation} */
    public function admin(Request $request, Response $response): Response
    {
        $this->installer->saveAdmin($this->input($request));

        return $this->status($request, $response);
    }

    /** POST /api/install/site — {name, url, token?} */
    public function site(Request $request, Response $response): Response
    {
        $this->installer->saveSite($this->input($request));

        return $this->status($request, $response);
    }

    /** POST /api/install/finish */
    public function finish(Request $request, Response $response): Response
    {
        $this->installer->finish();

        return $this->json($response, ['installed' => true]);
    }
}
