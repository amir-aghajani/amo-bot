<?php

declare(strict_types=1);

namespace App\Modules\Admin\Api;

use App\Core\Http\ApiController;
use App\Core\Http\LongRunning;
use App\Modules\Auth\Principal;
use App\Modules\Providers\Drivers\Custom\Detect\CustomDetect;
use App\Modules\Providers\Drivers\Custom\Trial\CustomTrial;
use App\Modules\Providers\Drivers\Custom\Trial\CustomTry;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * «پنل سفارشی»'s tries on its panel before a server is saved (the owner's): the full test run whose pass lets the server
 * sell, one read-only request the recipe editor maps fields from, and «ساخت خودکار» — a recipe built from the panel's API
 * description, its reads tried. Nothing is saved; secrets never come back.
 */
final class CustomPanelsController extends ApiController
{
    /** The time limit a try's request is given (LongRunning): its own time and some to answer in. */
    private const TRY_LIMIT = CustomTry::SECONDS + 30;

    public function __construct(
        private readonly CustomTrial $trial,
        private readonly CustomTry $try,
        private readonly CustomDetect $detect,
    ) {}

    /**
     * POST /servers/custom/trial — the draft run step by step (a package panel's buying the package picked once and
     * renewing it once, its cost confirmed); every step passed: its `pass`. It keeps going when the caller hangs up, so
     * the test user is always deleted.
     */
    public function trial(Request $request, Response $response): Response
    {
        LongRunning::keepGoing(CustomTrial::TIME_LIMIT);

        return $this->json($response, $this->trial->run($this->input($request), Principal::of($request)->name));
    }

    /** POST /servers/custom/try — one read-only request of the draft (a package panel's catalogue and credit too), answered as a step. */
    public function try(Request $request, Response $response): Response
    {
        LongRunning::keepGoing(self::TRY_LIMIT);

        return $this->json($response, $this->try->run($this->input($request), Principal::of($request)->name));
    }

    /**
     * POST /servers/custom/detect — a recipe built from the panel's API description (uploaded, or found at its address),
     * its reads tried on the panel when the form has the credentials.
     */
    public function detect(Request $request, Response $response): Response
    {
        LongRunning::keepGoing(CustomDetect::TIME_LIMIT);

        return $this->json($response, $this->detect->run($this->input($request), Principal::of($request)->name));
    }
}
