<?php

declare(strict_types=1);

namespace App\Modules\Store\Http;

use App\Core\Exceptions\DomainRuleException;
use App\Core\Http\Json;
use App\Modules\Accounts\Http\Customer;
use App\Modules\Accounts\Http\RecentSignInMiddleware;
use App\Modules\Accounts\Http\StaffSignInMiddleware;
use App\Modules\Accounts\Models\CustomerSession;
use App\Modules\Accounts\Services\CustomerSessions;
use App\Modules\Auth\CurrentPrincipal;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Auth\Principal;
use App\Modules\Auth\PrincipalKind;
use App\Modules\Auth\Services\Reviewers;
use App\Modules\Auth\StaffGrant;
use App\Support\Prices\CustomerPriceStyle;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Slim\Interfaces\RouteInterface;
use Slim\Routing\RouteContext;

/**
 * The door of the website's admin API (`/api/store/v1/{store}/admin/*`): the panels' daily-work operations, used by one
 * of the shop's admins signed in on its website (CustomerAuthMiddleware ran first). Shut by default; each check is a 403,
 * asked in this order:
 * 1. the customer is an admin of the shop (anyone else learns nothing more);
 * 2. the website lets its admins in (`staff_enabled`);
 * 3. the session is not the mini app's (CustomerSessions::isMiniApp(): signed in by its launch data, for its life) —
 *    the mini app is the customer side alone, and its sessions are bound to the shop, not to a door —, nor a panel's
 *    preview of it (which opens nothing under a website's key before this is asked: CustomerAuthMiddleware);
 * 4. while it asks a strong sign-in, the session was signed in strongly (Telegram, Google, or a password or a code to the mobile with
 *    its second step — a code by SMS alone is none: a SIM swapped, or a number given to someone else, reads it);
 * 5. a way in was proven on the session within SIGN_IN_HOURS — a working day, so a leaked admin token works for hours,
 *    not for the months a customer's session lasts;
 * 6. an operation that needs a grant (StaffGrant::ARGUMENT on its route) is granted, and then asks a recent sign-in too,
 *    as does one marked RECENT_SIGN_IN (approving a payment, which delivers a service by the admin's word alone).
 * The request then carries the staff Principal — with the grants it may use, a service's own rule asking one by what the
 * request holds (putting a customer in a «همکار» group) and refused the same two ways —, and every change it asks is
 * logged with them on the line. It is admin work, so its amounts are full Toman, not the customers' web style the door
 * set (CustomerPriceStyle).
 */
final class StaffMiddleware implements MiddlewareInterface
{
    /** The refusal anyone but the shop's admins gets, worded for a customer (they may be one). */
    public const NOT_STAFF = 'این بخش فقط برای پشتیبانی فروشگاه است.';
    public const STAFF_OFF = 'این وب‌سایت فعلا مدیران فروشگاه را راه نمی‌دهد.';
    public const MINI_APP_SESSION = 'کار مدیریت با ورود مینی‌اپ ممکن نیست؛ در خود وب‌سایت وارد شوید.';
    public const SIGN_IN_STRONGLY = 'برای کار مدیریت، با تلگرام یا گوگل وارد شوید، یا با رمز عبور یا کد پیامکی همراه کد ورود دو مرحله‌ای.';
    public const NOT_GRANTED = 'فروشگاه این کار را به مدیران وب‌سایت نسپرده است.';

    /**
     * What a session signed in with a password or a code by SMS alone is asked (RFC 9470): a new sign-in by a strong way.
     * One proven on this session (POST /me/reauthenticate) makes it recent, never strong: CustomerSessions::reauthenticated().
     */
    public const STRONG_CHALLENGE = StaffSignInMiddleware::CHALLENGE;

    /** How long a way in proven on an admin's session lets it work the admin API: a working day. */
    public const SIGN_IN_HOURS = 12;

    /** The route argument of an operation that asks a recent sign-in without needing a grant: approving a payment. */
    public const RECENT_SIGN_IN = 'staff_recent_sign_in';

    /** The methods that change nothing, left out of the log. */
    private const READS = ['GET', 'HEAD'];

    public function __construct(
        private readonly ResponseFactoryInterface $responses,
        private readonly LoggerInterface $logger,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $customer = Customer::of($request);
        $website = StoreMiddleware::website($request);
        if (!$customer->user->isAdmin()) {
            return $this->refuse(self::NOT_STAFF);
        }
        if (!$website->staff_enabled) {
            return $this->refuse(self::STAFF_OFF);
        }
        if (CustomerSessions::isMiniApp($customer->session) || CustomerSessions::isPreview($customer->session)) {
            return $this->refuse(self::MINI_APP_SESSION);
        }
        if ($website->staff_strong_sign_in && !CustomerSessions::isStrong($customer->session)) {
            return $this->refuse(self::SIGN_IN_STRONGLY)->withHeader('WWW-Authenticate', self::STRONG_CHALLENGE);
        }
        if (self::signedInUntil($customer->session) === null) {
            return $this->signInAgain();
        }
        $route = RouteContext::fromRequest($request)->getRoute();
        $grant = self::grantOf($route);
        $granted = $website->staffGrants();
        if ($grant !== null && !in_array($grant->value, $granted, true)) {
            return $this->refuse(self::NOT_GRANTED);
        }
        if (($grant !== null || $route?->getArgument(self::RECENT_SIGN_IN) !== null) && !CustomerSessions::isRecent($customer->session)) {
            return $this->signInAgain();
        }

        $principal = new Principal(PrincipalKind::Staff, Reviewers::forAdmin($customer->user), $website->shop(), $customer->user, CustomerSessions::isRecent($customer->session) ? $granted : []);

        return CurrentPrincipal::run($principal, function () use ($request, $handler, $principal, $granted): ResponseInterface {
            try {
                $response = CustomerPriceStyle::without(static fn(): ResponseInterface => $handler->handle($request->withAttribute(Principal::ATTRIBUTE, $principal)));
            } catch (DomainRuleException $refused) {
                $this->changed($request, $refused->status());
                // A grant a service asks of the operation (Actor::holds()) that the website gives: the sign-in is not recent.
                if ($refused instanceof ActorRefusedException && $refused->grant !== null && in_array($refused->grant->value, $granted, true)) {
                    return $this->signInAgain();
                }

                throw $refused;
            } catch (ModelNotFoundException $missing) {
                // A row that is not there — or another shop's — refuses the change as surely.
                $this->changed($request, 404);

                throw $missing;
            }
            $this->changed($request, $response->getStatusCode());

            return $response;
        });
    }

    /** Until when the session may use the admin API: SIGN_IN_HOURS after a way in was last proven on it; null once past. */
    public static function signedInUntil(CustomerSession $session): ?Carbon
    {
        return CustomerSessions::provenUntil($session, self::SIGN_IN_HOURS * 3600);
    }

    /**
     * Log a change the admin asked for and its status (the log line names them); reads are not logged. A server failure
     * is the error handler's own line.
     */
    private function changed(ServerRequestInterface $request, int $status): void
    {
        if (!in_array($request->getMethod(), self::READS, true)) {
            $this->logger->info('A shop admin on the website asked {method} {path}: {status}', ['method' => $request->getMethod(), 'path' => $request->getUri()->getPath(), 'status' => $status]);
        }
    }

    /** The grant the route's operation asks (StaffGrant::ARGUMENT); null for the shop's daily work. */
    private static function grantOf(?RouteInterface $route): ?StaffGrant
    {
        $named = $route?->getArgument(StaffGrant::ARGUMENT);

        return $named === null ? null : StaffGrant::tryFrom($named) ?? throw new \LogicException("The route names no grant there is: {$named}.");
    }

    private function refuse(string $message): ResponseInterface
    {
        return Json::error($this->responses->createResponse(), $message, 403);
    }

    /** The customers' own "sign in again" refusal, asking for POST /me/reauthenticate. */
    private function signInAgain(): ResponseInterface
    {
        return $this->refuse(RecentSignInMiddleware::SIGN_IN_AGAIN)->withHeader('WWW-Authenticate', RecentSignInMiddleware::CHALLENGE);
    }
}
