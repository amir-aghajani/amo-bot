<?php

declare(strict_types=1);

namespace App\Modules\Admin\Api;

use App\Core\Http\ApiController;
use App\Modules\Admin\Services\ClientErrors;
use App\Modules\Auth\Principal;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** POST /client-errors (both panels): a failure in the panel's own code, reported by its page and logged (ClientErrors). */
final class ClientErrorsController extends ApiController
{
    public function __construct(private readonly ClientErrors $errors) {}

    public function __invoke(Request $request, Response $response): Response
    {
        $this->errors->report($request, Principal::of($request));

        return $this->noContent($response);
    }
}
