<?php

declare(strict_types=1);

namespace App\Modules\Admin\Api;

use App\Core\Exceptions\KeyReusedException;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\ApiController;
use App\Core\Http\IdempotencyKey;
use App\Modules\Accounts\Exceptions\AccountRefusedException;
use App\Modules\Admin\Services\CustomerProfile;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Auth\Principal;
use App\Modules\Users\Exceptions\BalanceChangedException;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserActions;
use App\Modules\Users\Services\UserDirectory;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The users table and a customer's page: status, role, groups, wallet, and their website account (two-factor sign-in
 * turned off, every device signed out). Decisions are UserActions', by the request's principal; the role is the panels'
 * alone.
 */
final class UsersController extends ApiController
{
    public function __construct(
        private readonly UserDirectory $users,
        private readonly UserActions $actions,
        private readonly CustomerProfile $profile,
    ) {}

    /** GET /users?search=&status=&role=&group=&loyalty=&sort=&dir=&page= */
    public function index(Request $request, Response $response): Response
    {
        return $this->json($response, $this->users->search($this->pageRequest($request))->toArray('users'));
    }

    /**
     * GET /users/{id} — the customer's page: their row, their referral facts and an agent's agency (CustomerProfile), and
     * whether the one asking may change their wallet (`wallet_adjustable`, UserActions::mayAdjustWallet())
     *
     * @param array<string, string> $args
     */
    public function show(Request $request, Response $response, array $args): Response
    {
        $user = $this->load(User::class, $args);

        return $this->json($response, $this->profile->present($user) + ['wallet_adjustable' => $this->actions->mayAdjustWallet($user, Principal::of($request)->actor())]);
    }

    /**
     * PATCH /users/{id} — {status}: banned, or not any more
     *
     * @param array<string, string> $args
     * @throws ActorRefusedException 403 from the website, an admin's account or an agent's
     */
    public function patch(Request $request, Response $response, array $args): Response
    {
        $user = $this->actions->setStatus($this->load(User::class, $args), Principal::of($request)->actor(), $this->input($request));

        return $this->json($response, ['user' => $this->users->presentWithCounts($user)]);
    }

    /**
     * POST /users/{id}/message — {text}: a message from support, sent to the customer; what came of it. With an
     * Idempotency-Key if the caller sends one: the same message again is answered by what came of the first.
     *
     * @param array<string, string> $args
     * @throws ActorRefusedException 403 from the website, an admin's account or an agent's
     * @throws KeyReusedException 422 on `idempotency_key`: the key was another request's
     */
    public function message(Request $request, Response $response, array $args): Response
    {
        $delivery = $this->actions->message($this->load(User::class, $args), Principal::of($request)->actor(), $this->input($request), IdempotencyKey::optional($request));

        return $this->json($response, ['delivery' => $delivery->value]);
    }

    /**
     * PUT /users/{id}/phone-exempt — {phone_exempt}: excused from the shop's phone rule, or held to it again
     *
     * @param array<string, string> $args
     * @throws ActorRefusedException 403 from the website, an admin's account or an agent's
     */
    public function phoneExempt(Request $request, Response $response, array $args): Response
    {
        $user = $this->actions->setPhoneExempt($this->load(User::class, $args), Principal::of($request)->actor(), $this->input($request));

        return $this->json($response, ['user' => $this->users->presentWithCounts($user)]);
    }

    /**
     * PUT /users/{id}/role — {role}: the bot's admin, or a customer again
     *
     * @param array<string, string> $args
     */
    public function role(Request $request, Response $response, array $args): Response
    {
        $user = $this->actions->setRole($this->load(User::class, $args), Principal::of($request)->actor(), $this->input($request));

        return $this->json($response, ['user' => $this->users->presentWithCounts($user)]);
    }

    /**
     * PUT /users/{id}/groups — {group_ids: [..]}: the admin's groups the customer is in, every one listed and no other
     *
     * @param array<string, string> $args
     * @throws ActorRefusedException 403 from the website, an admin's account or an agent's
     */
    public function groups(Request $request, Response $response, array $args): Response
    {
        $user = $this->load(User::class, $args);
        $this->actions->assignGroups($user, Principal::of($request)->actor(), $this->input($request)['group_ids'] ?? null);

        return $this->json($response, ['user' => $this->users->presentWithCounts($user)]);
    }

    /**
     * POST /users/{id}/two-factor/disable — support turns the customer's two-factor sign-in on the website off (the
     * phone it was on lost): the website account as it stands now.
     *
     * @param array<string, string> $args
     * @throws ActorRefusedException 403 from the website, an admin's account or an agent's
     * @throws AccountRefusedException 422 it is not on
     */
    public function disableTwoFactor(Request $request, Response $response, array $args): Response
    {
        $user = $this->load(User::class, $args);
        $this->actions->disableTwoFactor($user, Principal::of($request)->actor());

        return $this->json($response, ['account' => $this->profile->account($user)]);
    }

    /**
     * POST /users/{id}/sessions/end — support signs the customer out of the website on every device.
     *
     * @param array<string, string> $args
     * @throws ActorRefusedException 403 from the website, an admin's account or an agent's
     */
    public function endSessions(Request $request, Response $response, array $args): Response
    {
        $this->actions->endSessions($this->load(User::class, $args), Principal::of($request)->actor());

        return $this->noContent($response);
    }

    /**
     * GET /users/{id}/wallet — the row and its ledger
     *
     * @param array<string, string> $args
     */
    public function wallet(Request $request, Response $response, array $args): Response
    {
        $user = $this->load(User::class, $args);

        return $this->json($response, ['user' => $this->users->presentWithCounts($user), 'transactions' => $this->users->ledger($user)]);
    }

    /**
     * POST /users/{id}/wallet — {type: credit|debit, amount, description?, expected_balance?}, with an Idempotency-Key if the caller sends
     * one: the line written (201), or the key's line written before (200), and the wallet as it is now.
     *
     * @param array<string, string> $args
     * @throws ActorRefusedException 403 one of the shop's admins' own wallet; from the website, an agent's
     * @throws ValidationException 422 under the field refused, or on `idempotency_key` (malformed)
     * @throws BalanceChangedException 409 on `expected_balance`: the balance is no longer the one the page showed
     * @throws KeyReusedException 422 on `idempotency_key`: the key wrote another line
     */
    public function adjustWallet(Request $request, Response $response, array $args): Response
    {
        $user = $this->load(User::class, $args);
        $transaction = $this->actions->adjustWallet($user, Principal::of($request)->actor(), $this->input($request), IdempotencyKey::optional($request));

        return $this->json($response, [
            'user' => $this->users->presentWithCounts($user),
            'transaction' => $this->users->presentTransaction($transaction),
            'transactions' => $this->users->ledger($user),
        ], $transaction->wasRecentlyCreated ? 201 : 200);
    }
}
