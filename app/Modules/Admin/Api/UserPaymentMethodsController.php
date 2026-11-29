<?php

declare(strict_types=1);

namespace App\Modules\Admin\Api;

use App\Core\Http\ApiController;
use App\Modules\Auth\Principal;
use App\Modules\Payments\Services\PaymentMethodRules;
use App\Modules\Users\Models\User;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * «روش‌های پرداخت» on a customer's page (PaymentMethodRules): the shop's methods with this customer's rule on each and
 * whether it is offered to them now, and their rule on one set — the panels, and a website's admins holding the
 * `payments` grant. The wallet and the outside row take none (404); nobody allows or blocks their own account (403).
 */
final class UserPaymentMethodsController extends ApiController
{
    public function __construct(private readonly PaymentMethodRules $rules) {}

    /**
     * GET /users/{id}/payment-methods
     *
     * @param array<string, string> $args
     */
    public function index(Request $request, Response $response, array $args): Response
    {
        return $this->json($response, $this->rules->forCustomer($this->load(User::class, $args)));
    }

    /**
     * PUT /users/{id}/payment-methods/{method} — {rule: allow|block|null, note?, expected_rule?: allow|block|null}
     *
     * @param array<string, string> $args
     */
    public function update(Request $request, Response $response, array $args): Response
    {
        $user = $this->load(User::class, $args);
        $method = $this->rules->method($this->routeId($args, 'method'));

        return $this->json($response, $this->rules->setForCustomer($user, $method, Principal::of($request)->actor(), $this->input($request)));
    }
}
