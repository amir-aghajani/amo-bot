<?php

declare(strict_types=1);

namespace App\Modules\Store\Api;

use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\ApiController;
use App\Modules\Accounts\Http\Customer;
use App\Modules\Accounts\Services\CustomerSessions;
use App\Modules\Auth\Actor;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Exceptions\PanelFailedException;
use App\Modules\Store\Exceptions\ConfigsUnavailableException;
use App\Modules\Store\Exceptions\QrCardUnavailableException;
use App\Modules\Store\Http\StoreMiddleware;
use App\Modules\Store\Presenters\RecipientPresenter;
use App\Modules\Store\Services\CustomerGates;
use App\Modules\Store\Services\CustomerSubscriptions;
use App\Modules\Subscriptions\Exceptions\AutoRenewUnavailableException;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Exceptions\ServiceClaimRefusedException;
use App\Modules\Subscriptions\Exceptions\ServiceNotReadException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ServiceTransfers;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * A signed-in customer's services (Store\Services\CustomerSubscriptions): the list, one of them (another customer's is a
 * 404), read from its panel now, its «تمدید خودکار» and their own name for it, a new link, its configs one by one, its QR
 * card, handed to another customer (ServiceTransfers, as the bot does it), deleted — one the wallet pays as it is used —
 * and one added by its link.
 */
final class SubscriptionsController extends ApiController
{
    public function __construct(
        private readonly CustomerSubscriptions $subscriptions,
        private readonly ServiceTransfers $transfers,
        private readonly CustomerGates $gates,
    ) {}

    /** GET /subscriptions — ?status=&page=, newest first. */
    public function index(Request $request, Response $response): Response
    {
        $page = $this->subscriptions->page(Customer::of($request)->user, $this->pageRequest($request));

        return $this->json($response, $page->toArray('subscriptions'));
    }

    /**
     * GET /subscriptions/{id} — as the shop last saw it on its panel.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404
     */
    public function show(Request $request, Response $response, array $args): Response
    {
        return $this->answer($response, $this->own($request, $args));
    }

    /**
     * POST /subscriptions/claim — {link}: «افزودن سرویس با لینک», the service its link is for added to the customer's
     * account; a 201 with it. Through the mini app, once the bot's gates let them (CustomerGates::holdBack(); no moment
     * of the phone rule's, so their number only while the shop asks it before everything).
     *
     * @throws ValidationException 422 on `link`: too long; on `status`: the bot's gates hold them back
     * @throws ServiceClaimRefusedException 422 / 409 / 502 on `link`
     * @throws TooManyAttemptsException 429
     */
    public function claim(Request $request, Response $response): Response
    {
        $customer = Customer::of($request)->user;
        $this->gates->holdBack(StoreMiddleware::door($request), $customer);
        $subscription = $this->subscriptions->claim($customer, $this->input($request));

        return $this->json($response, ['subscription' => $this->subscriptions->present($subscription)], 201);
    }

    /**
     * POST /subscriptions/{id}/refresh — read from its panel now, with whether it is connected.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404
     * @throws ServiceNotReadException 502 the panel could not be read
     */
    public function refresh(Request $request, Response $response, array $args): Response
    {
        $subscription = $this->own($request, $args);

        return $this->answer($response, $subscription, $this->subscriptions->refresh($subscription));
    }

    /**
     * PATCH /subscriptions/{id} — {auto_renew?, label?}: its «تمدید خودکار», on or off, and the customer's name for it.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404
     * @throws ValidationException 422: nothing sent; on `auto_renew`: no switch; on `label`
     * @throws AutoRenewUnavailableException 422 on `auto_renew`: switched on while not offered
     */
    public function update(Request $request, Response $response, array $args): Response
    {
        $subscription = $this->own($request, $args);
        $this->subscriptions->update($subscription, $this->input($request));

        return $this->answer($response, $subscription);
    }

    /**
     * GET /subscriptions/{id}/configs — its configs, each to take on its own with its QR card (`qr?config=N`): those its
     * server hands over, or the ones inside its link read from its panel now (as kept, for a panel's preview).
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404: another's, gone from its panel
     * @throws ValidationException 422 on `status`: its configs are not offered
     * @throws TooManyAttemptsException 429
     * @throws ConfigsUnavailableException 503: none to be had now
     */
    public function configs(Request $request, Response $response, array $args): Response
    {
        $preview = CustomerSessions::isPreview(Customer::of($request)->session);

        return $this->json($response, $this->subscriptions->configs($this->own($request, $args), $preview));
    }

    /**
     * GET /subscriptions/{id}/qr?config= — its QR card, as the bot sends it with a delivery, or (`config`, a 0-based
     * index into the configs it opened) one of its configs'; never cached, as its link and configs may change.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404: another's, gone from its panel, or the link's card of one without a link
     * @throws TooManyAttemptsException 429
     * @throws QrCardUnavailableException 503: not drawn; no such config (under `config`)
     */
    public function qr(Request $request, Response $response, array $args): Response
    {
        $preview = CustomerSessions::isPreview(Customer::of($request)->session);
        $card = $this->subscriptions->qrCard($this->own($request, $args), $request->getQueryParams()['config'] ?? null, $preview);

        return $this->bytes($response, $card, 'image/jpeg', 'private, no-cache');
    }

    /**
     * POST /subscriptions/{id}/rotate-link — a new link, every device on the old one dropped.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404
     * @throws ValidationException 422 on `status`
     * @throws PanelFailedException 502
     * @throws ServiceBusyException 409
     */
    public function rotateLink(Request $request, Response $response, array $args): Response
    {
        $subscription = $this->own($request, $args);
        $this->subscriptions->rotateLink($subscription);

        return $this->answer($response, $subscription);
    }

    /**
     * GET /subscriptions/{id}/transfer?telegram_id= — «انتقال سرویس», before it is done: who the shop's customer with that
     * Telegram id is, so the website asks the customer to confirm them (ServiceTransfers::recipient()).
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404
     * @throws ValidationException 422 on `status` or `telegram_id`
     * @throws TooManyAttemptsException 429
     */
    public function transferRecipient(Request $request, Response $response, array $args): Response
    {
        $customer = Customer::of($request)->user;
        $recipient = $this->transfers->recipient($this->own($request, $args), $request->getQueryParams()['telegram_id'] ?? null, Actor::customer($customer));

        return $this->json($response, ['recipient' => RecipientPresenter::present($recipient)]);
    }

    /**
     * POST /subscriptions/{id}/transfer — {telegram_id}: «انتقال سرویس», the service handed to the shop's customer with
     * that Telegram id (ServiceTransfers::transferById()); it is theirs from now on, so the answer is who received it.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404
     * @throws ValidationException 422 on `status` or `telegram_id`
     * @throws TooManyAttemptsException 429
     */
    public function transfer(Request $request, Response $response, array $args): Response
    {
        $customer = Customer::of($request)->user;
        $recipient = $this->transfers->transferById($this->own($request, $args), $this->input($request)['telegram_id'] ?? null, Actor::customer($customer));

        return $this->json($response, ['recipient' => RecipientPresenter::present($recipient)]);
    }

    /**
     * POST /subscriptions/{id}/delete — «🗑 حذف سرویس»: the service deleted by its customer, only one the wallet pays as it
     * is used (CustomerSubscriptions::delete()); a 204. The website and the mini app alike; a recent sign-in asked
     * (RecentSignInMiddleware): a bearer token alone deletes no service.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404
     * @throws ValidationException 422 on `status`
     * @throws PanelFailedException 502
     * @throws ServiceBusyException 409
     * @throws TooManyAttemptsException 429
     */
    public function delete(Request $request, Response $response, array $args): Response
    {
        $this->subscriptions->delete($this->own($request, $args));

        return $this->noContent($response);
    }

    /**
     * The customer's own service the route names.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404
     */
    private function own(Request $request, array $args): Subscription
    {
        return $this->subscriptions->find(Customer::of($request)->user, $this->routeId($args));
    }

    private function answer(Response $response, Subscription $subscription, ?ClientInfo $client = null): Response
    {
        return $this->json($response, ['subscription' => $this->subscriptions->present($subscription, $client)]);
    }
}
