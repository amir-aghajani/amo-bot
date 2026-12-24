<?php

declare(strict_types=1);

namespace App\Modules\Updates\Http;

use App\Core\Http\Json;
use App\Core\Installation;
use App\Core\Scheduling\HeldTime;
use App\Modules\Updates\HeldRequests;
use App\Modules\Updates\Maintenance;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Routing\RouteContext;

/**
 * Around every route: while the database is behind the app's files (Installation::isBehind(): put in place by hand, or an
 * upgrade under way or cut short), the shop answers that it is updating, as public/index.php does while the files are
 * swapped — whatever the route, so a new one is held too; a browser gets a page that asks again by itself (UpdatingPage).
 * Only what the owner needs to finish the update says it answers meanwhile (ANSWERS_BEHIND): their sign-in and the update
 * screen. What a payment gateway sends is kept, to be heard once the shop is open (HeldRequests).
 */
final class UpdatingMiddleware implements MiddlewareInterface
{
    /** The route argument of a route that answers while the database is behind: it reads nothing an upgrade may not have made yet. */
    public const ANSWERS_BEHIND = 'answers_behind';

    /** The owner's panel's own routes, by their pattern: told what to press, not to wait. */
    private const OWNERS_PANEL = '/api/admin/';

    public function __construct(
        private readonly Installation $installation,
        private readonly ResponseFactoryInterface $responses,
        /** The bot's management: no door from outside, held or not (its own guard's 404), and the bot in front of it is held. */
        private readonly string $inside,
        private readonly HeldRequests $requests,
        private readonly HeldTime $held,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $route = RouteContext::fromRequest($request)->getRoute();
        $pattern = $route?->getPattern() ?? '';
        if ($route?->getArgument(self::ANSWERS_BEHIND) !== null || str_starts_with($pattern, $this->inside) || !$this->installation->isBehind()) {
            return $handler->handle($request);
        }
        $this->held->begin();
        $owners = str_starts_with($pattern, self::OWNERS_PANEL);
        $kept = $this->requests->keepRequest($request);
        if (UpdatingPage::isFor($request->getHeaderLine('Accept'))) {
            $response = $this->responses->createResponse(503);
            $response->getBody()->write(UpdatingPage::html(match (true) {
                $owners => Maintenance::UNFINISHED,
                HeldRequests::isReturn($request->getUri()->getPath()) => UpdatingPage::PAYMENT,
                default => UpdatingPage::ANY,
            }));
            foreach (UpdatingPage::HEADERS as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
        } elseif ($kept !== null) {
            return Json::respond($this->responses->createResponse(), HeldRequests::answer($kept));
        } else {
            $response = Json::error($this->responses->createResponse(), $owners ? Maintenance::UNFINISHED : Maintenance::MESSAGE, 503);
        }

        return $response->withHeader('Retry-After', (string) Maintenance::RETRY_SECONDS);
    }
}
