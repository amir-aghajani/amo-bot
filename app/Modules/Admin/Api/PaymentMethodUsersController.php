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
 * A payment method's allow list («لیست سفید») and block list («لیست سیاه»), from its dialog in the panels
 * (PaymentMethodRules): listed, a customer put on one or moved to the other with why, taken off — a change drawn from a
 * screen saying what it showed, refused when that no longer holds (422). The wallet and the outside row take none
 * (404); nobody allows or blocks their own account (403).
 */
final class PaymentMethodUsersController extends ApiController
{
    public function __construct(private readonly PaymentMethodRules $rules) {}

    /**
     * GET /payment-methods/{id}/users — ?rule=allow|block, ?search=, ?page=
     *
     * @param array<string, string> $args
     */
    public function index(Request $request, Response $response, array $args): Response
    {
        return $this->json($response, $this->rules->search($this->rules->method($this->routeId($args)), $this->pageRequest($request))->toArray('users'));
    }

    /**
     * POST /payment-methods/{id}/users — {user_id, rule, note?, expected_rule?}
     *
     * @param array<string, string> $args
     */
    public function store(Request $request, Response $response, array $args): Response
    {
        $row = $this->rules->add($this->rules->method($this->routeId($args)), Principal::of($request)->actor(), $this->input($request));

        return $this->json($response, ['user' => $this->rules->present($row)], 201);
    }

    /**
     * PUT /payment-methods/{id}/users/{user} — {rule, note?, expected_rule?}
     *
     * @param array<string, string> $args
     */
    public function update(Request $request, Response $response, array $args): Response
    {
        $method = $this->rules->method($this->routeId($args));
        $row = $this->rules->change($method, User::query()->findOrFail($this->routeId($args, 'user')), Principal::of($request)->actor(), $this->input($request));

        return $this->json($response, ['user' => $this->rules->present($row)]);
    }

    /**
     * DELETE /payment-methods/{id}/users/{user} — ?rule=allow|block: only off the list the screen showed them on
     *
     * @param array<string, string> $args
     */
    public function destroy(Request $request, Response $response, array $args): Response
    {
        $method = $this->rules->method($this->routeId($args));
        $this->rules->remove($method, User::query()->findOrFail($this->routeId($args, 'user')), Principal::of($request)->actor(), $request->getQueryParams());

        return $this->noContent($response);
    }
}
