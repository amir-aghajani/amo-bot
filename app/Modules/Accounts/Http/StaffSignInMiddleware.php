<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http;

use App\Core\Http\Json;
use App\Modules\Accounts\Services\CustomerSessions;
use App\Modules\Users\Services\StaffAccounts;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Guards what changes how an account that holds a role is signed in to (Users\Services\StaffAccounts: an admin's, an
 * agent's, the owner's): only a session signed in strongly does it, or a stolen password or one SMS read would give
 * itself the strong way in the role asks. Otherwise a 403 whose `WWW-Authenticate` names the strong ways (RFC 9470). A
 * customer's own account is asked nothing here.
 */
final class StaffSignInMiddleware implements MiddlewareInterface
{
    public const SIGN_IN_STRONGLY = 'این حساب در مدیریت فروشگاه نقش دارد؛ برای تغییر روش‌های ورودش، با تلگرام یا گوگل وارد شوید، یا با رمز عبور یا کد پیامکی همراه کد ورود دو مرحله‌ای.';

    /** The strong ways, each a sign-in anew: nothing proven on a weak session makes it strong (CustomerSessions::reauthenticated()). */
    public const CHALLENGE = 'Bearer error="insufficient_user_authentication", acr_values="telegram google password_2fa phone_2fa"';

    public function __construct(
        private readonly StaffAccounts $staff,
        private readonly ResponseFactoryInterface $responses,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $customer = Customer::of($request);
        if (!CustomerSessions::isStrong($customer->session) && $this->staff->holds($customer->user)) {
            return Json::error($this->responses->createResponse(), self::SIGN_IN_STRONGLY, 403)->withHeader('WWW-Authenticate', self::CHALLENGE);
        }

        return $handler->handle($request);
    }
}
