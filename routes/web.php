<?php

declare(strict_types=1);

use App\Modules\Updates\Http\UpdatingMiddleware;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\App;
use Slim\Routing\RouteContext;

/*
 * The site itself has nothing to show: the panels and the mini app are static files under /admin/, /agent/ and /app/,
 * served by the web server, and PHP answers JSON (and the pictures it keeps, and an online gateway's return page). The
 * site's root opens the owner's panel.
 */
return static function (App $app): void {
    // Not static: Slim binds a route's closure to the container.
    $app->get('/', function (Request $request, Response $response): Response {
        return $response->withStatus(302)->withHeader('Location', RouteContext::fromRequest($request)->getBasePath() . '/admin/');
    })->setArgument(UpdatingMiddleware::ANSWERS_BEHIND, 'true');
};
