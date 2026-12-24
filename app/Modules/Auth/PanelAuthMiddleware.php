<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Http\Json;
use App\Core\Session\Session;
use App\Modules\Bots\CurrentBot;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Routing\RouteContext;

/**
 * Guards one panel's API (`panel.admin` for /api/admin, `panel.agent` for /api/agent): a 401 without a signed-in
 * principal — asked before any shop is looked at — else the request runs in the principal's shop (CurrentBot), read by
 * them (CurrentPrincipal), with the principal on the request (Principal::of()).
 *
 * Who is signed in read, the session is let go: PHP locks it for a request, and one that waits on a VPN panel, Telegram
 * or a gateway would hold up every other request of the same browser. A route that changes the session itself (a
 * sign-out, a new login) says so with HOLDS_SESSION; one that forgets to fails, as Session::set() does once let go.
 */
final class PanelAuthMiddleware implements MiddlewareInterface
{
    /** The route argument of a route that writes the session. */
    public const HOLDS_SESSION = 'holds_session';

    public const SIGNED_OUT = 'برای دسترسی باید وارد شوید.';

    public function __construct(
        private readonly PanelAuth $auth,
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly Session $session,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $principal = $this->auth->principal($request);
        if ($principal === null) {
            return Json::error($this->responseFactory->createResponse(), self::SIGNED_OUT, 401);
        }
        if (RouteContext::fromRequest($request)->getRoute()?->getArgument(self::HOLDS_SESSION) === null) {
            $this->session->release();
        }

        return CurrentBot::run($principal->shop, static fn(): ResponseInterface => CurrentPrincipal::run(
            $principal,
            static fn(): ResponseInterface => $handler->handle($request->withAttribute(Principal::ATTRIBUTE, $principal)),
        ));
    }
}
