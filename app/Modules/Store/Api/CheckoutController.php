<?php

declare(strict_types=1);

namespace App\Modules\Store\Api;

use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\ApiController;
use App\Core\Http\IdempotencyKey;
use App\Modules\Accounts\Http\Customer;
use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Exceptions\RenewalUnderWayException;
use App\Modules\Orders\Exceptions\RequestKeyReusedException;
use App\Modules\Payments\DTO\CheckoutResult;
use App\Modules\Payments\Exceptions\PaymentHeldException;
use App\Modules\Rewards\Exceptions\GiftsChangedException;
use App\Modules\Store\Exceptions\CheckoutRefusedException;
use App\Modules\Store\Http\StoreMiddleware;
use App\Modules\Store\Presenters\OrderPresenter;
use App\Modules\Store\Presenters\SubscriptionPresenter;
use App\Modules\Store\Services\CheckoutTurns;
use App\Modules\Store\Services\CustomerCheckout;
use App\Modules\Store\Services\CustomerOnlinePayments;
use App\Modules\Store\Services\CustomerReceipts;
use App\Modules\Store\Services\CustomerSubscriptions;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Models\Subscription;
use App\Support\Input;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * A signed-in customer's checkout (Store\Services\CustomerCheckout): the ways to pay, a purchase, a renewal, its
 * preview and the plans it may be on, a service's extras, their gift codes, a discount code checked, a wallet top-up —
 * each ordering request with its Idempotency-Key, read before anything else, in its turn and through the mini app held to
 * the bot's gates (ordering()) —, a card transfer's receipt (Store\Services\CustomerReceipts) and an online payment asked
 * about (Store\Services\CustomerOnlinePayments).
 */
final class CheckoutController extends ApiController
{
    public function __construct(
        private readonly CustomerCheckout $checkout,
        private readonly CustomerReceipts $receipts,
        private readonly CustomerOnlinePayments $online,
        private readonly CustomerSubscriptions $subscriptions,
        private readonly CheckoutTurns $turns,
        private readonly OrderPresenter $orders,
    ) {}

    /**
     * GET /payment-methods — ?for=purchase|renewal|wallet_topup|extra_traffic|extra_time|extra_devices: the ways to pay
     * that kind of order; with ?amount=, those that take it.
     *
     * @throws ValidationException 422 on `for` or `amount`
     */
    public function methods(Request $request, Response $response): Response
    {
        return $this->json($response, ['methods' => $this->checkout->methods(Customer::of($request)->user, $request->getQueryParams())]);
    }

    /**
     * POST /orders — {plan_id, server_id, method_id, discount_code?, gift_picks?, expected_amount?, expected_gifts?,
     * expected_gb_price? (a usage plan's: required)}: a purchase, paid.
     *
     * @throws ValidationException 422
     * @throws NoServerAvailableException 422 on `server_id`
     * @throws RequestKeyReusedException 422 on `idempotency_key`
     * @throws CheckoutRefusedException 422 / 409; 503 the shop takes no orders while its bot is switched off
     * @throws GiftsChangedException 409 on `expected_gifts`: other gifts than the page showed
     */
    public function purchase(Request $request, Response $response): Response
    {
        return $this->ordering($request, $response, OrderType::Purchase, fn(string $key): CheckoutResult => $this->checkout->purchase(StoreMiddleware::door($request), Customer::of($request)->user, $this->input($request), $key));
    }

    /**
     * GET /subscriptions/{id}/renewal — ?plan_id= (or ?gb=&days=, a package built) for a service without a plan, or
     * another plan of its server it may change to, ?method= the renewal method, ?gift_picks= the gifts picked (their ids,
     * comma-separated): the renewal before it is paid, with what it replaces and the gifts that come with it.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404
     * @throws ValidationException 422 on `method`, `status`, `plan_id`, `gb`, `days` or `gift_picks`
     * @throws RenewalUnderWayException 422 on `status`
     */
    public function renewal(Request $request, Response $response, array $args): Response
    {
        $query = $request->getQueryParams();
        $picks = $query['gift_picks'] ?? '';
        $query['gift_picks'] = is_string($picks) ? array_values(array_filter(explode(',', $picks), static fn(string $pick): bool => trim($pick) !== '')) : $picks;
        $subscription = $this->own($request, $args);
        $preview = $this->checkout->renewal($subscription, $query);

        return $this->json($response, ['renewal' => SubscriptionPresenter::renewal($subscription, $preview)]);
    }

    /**
     * GET /subscriptions/{id}/renewal-plans — the plans the service may be renewed on now, at the customer's prices, and
     * whether a package the customer builds may renew it instead.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404
     */
    public function renewalPlans(Request $request, Response $response, array $args): Response
    {
        return $this->json($response, $this->checkout->renewalChoices(Customer::of($request)->user, $this->own($request, $args)));
    }

    /**
     * POST /subscriptions/{id}/renewal — {method_id, plan_id? | gb? + days?, method?, discount_code?, gift_picks?,
     * expected_amount?, expected_replaces?, expected_gifts?}: the service renewed, paid.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404
     * @throws ValidationException 422
     * @throws RenewalUnderWayException 422 on `status`
     * @throws RequestKeyReusedException 422 on `idempotency_key`
     * @throws CheckoutRefusedException 422 / 409 (on `expected_replaces`: other renewals ahead than the preview shown); 503
     *                                  the shop takes no orders while its bot is switched off
     * @throws GiftsChangedException 409 on `expected_gifts`: other gifts than the preview shown
     */
    public function renew(Request $request, Response $response, array $args): Response
    {
        return $this->ordering($request, $response, OrderType::Renewal, fn(string $key): CheckoutResult => $this->checkout->renew(StoreMiddleware::door($request), Customer::of($request)->user, $this->own($request, $args), $this->input($request), $key));
    }

    /**
     * GET /subscriptions/{id}/extras — the extra traffic, time and devices the service may buy now, at its prices and at
     * what the customer's order is charged; and why those it could take are not offered, when it is their currency.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404
     */
    public function extras(Request $request, Response $response, array $args): Response
    {
        $subscription = $this->own($request, $args);

        return $this->json($response, ['extras' => $this->checkout->extras(Customer::of($request)->user, $subscription), 'paused' => $this->checkout->extrasPaused($subscription)]);
    }

    /**
     * POST /subscriptions/{id}/extra-traffic — {gb, method_id, discount_code?, expected_amount?}: extra traffic, paid.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404
     * @throws ValidationException 422
     * @throws RequestKeyReusedException 422 on `idempotency_key`
     * @throws CheckoutRefusedException 422 / 409; 503 the shop takes no orders while its bot is switched off
     */
    public function extraTraffic(Request $request, Response $response, array $args): Response
    {
        return $this->extra($request, $response, $args, ExtraKind::Traffic);
    }

    /**
     * POST /subscriptions/{id}/extra-time — {days, method_id, discount_code?, expected_amount?}: extra time, paid.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404
     * @throws ValidationException 422
     * @throws RequestKeyReusedException 422 on `idempotency_key`
     * @throws CheckoutRefusedException 422 / 409; 503 the shop takes no orders while its bot is switched off
     */
    public function extraTime(Request $request, Response $response, array $args): Response
    {
        return $this->extra($request, $response, $args, ExtraKind::Time);
    }

    /**
     * POST /subscriptions/{id}/extra-devices — {devices, method_id, discount_code?, expected_amount?}: extra devices, paid
     * at their price prorated to what the service has left.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404
     * @throws ValidationException 422
     * @throws RequestKeyReusedException 422 on `idempotency_key`
     * @throws CheckoutRefusedException 422 / 409; 503 the shop takes no orders while its bot is switched off
     */
    public function extraDevices(Request $request, Response $response, array $args): Response
    {
        return $this->extra($request, $response, $args, ExtraKind::Devices);
    }

    /**
     * GET /discount-codes — the customer's own gift codes that still hold: what their orders' gifts gave them, for their
     * next order or for a friend.
     */
    public function ownCodes(Request $request, Response $response): Response
    {
        return $this->json($response, ['codes' => $this->checkout->ownCodes(Customer::of($request)->user)]);
    }

    /**
     * POST /discount-codes/check — {code, for, plan_id?, server_id?, subscription_id?, gb?, days?, devices?}: what the
     * code takes off and the gifts that come with it then, nothing ordered (a renewal of a service without a plan names
     * the plan picked in `plan_id`, or the package built in `gb` and `days`, and a renewal its `method`).
     *
     * @throws ValidationException 422 on `code` and the rest
     * @throws ModelNotFoundException 404: no service of theirs
     * @throws TooManyAttemptsException 429: too many codes that did not hold
     */
    public function checkCode(Request $request, Response $response): Response
    {
        return $this->json($response, ['quote' => $this->checkout->checkCode(Customer::of($request)->user, $this->input($request))]);
    }

    /**
     * POST /wallet/top-up — {amount, method_id}: the wallet charged.
     *
     * @throws ValidationException 422
     * @throws RequestKeyReusedException 422 on `idempotency_key`
     * @throws CheckoutRefusedException 422 / 409; 503 the shop takes no orders while its bot is switched off
     */
    public function topUp(Request $request, Response $response): Response
    {
        return $this->ordering($request, $response, OrderType::WalletTopUp, fn(string $key): CheckoutResult => $this->checkout->topUp(StoreMiddleware::door($request), Customer::of($request)->user, $this->input($request), $key));
    }

    /**
     * POST /payments/{id}/receipt — multipart `file` and `note`: a card transfer's receipt; answers its order.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404: no payment of theirs
     * @throws ValidationException 422 on `status`, `note` or `file`
     * @throws CheckoutRefusedException 503 the shop takes no orders while its bot is switched off
     */
    public function receipt(Request $request, Response $response, array $args): Response
    {
        $order = $this->receipts->upload(Customer::of($request)->user, $this->routeId($args), $this->uploadedFile($request), $this->input($request));

        return $this->json($response, ['order' => $this->orders->present($order)]);
    }

    /**
     * POST /payments/{id}/check — an online payment asked of its gateway now: paid, waiting or closed, with its order.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404: no payment of theirs
     * @throws ValidationException 422 on `status`: not an online payment
     * @throws PaymentHeldException 422 on `status`: held for support
     * @throws TooManyAttemptsException 429
     * @throws CheckoutRefusedException 503: its gateway could not be asked
     */
    public function check(Request $request, Response $response, array $args): Response
    {
        return $this->json($response, ['check' => $this->online->check(Customer::of($request)->user, $this->routeId($args))]);
    }

    /**
     * POST /payments/{id}/transaction — {transaction}: the hash of the transfer the customer made for a payment made
     * straight on a blockchain, kept on it and asked about now; answered as check() is.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404: no payment of theirs
     * @throws ValidationException 422 on `transaction`: not a hash; on `status`: the payment takes none
     * @throws PaymentHeldException 422 on `status`: held for support
     * @throws TooManyAttemptsException 429
     * @throws CheckoutRefusedException 503: its network could not be asked
     */
    public function transaction(Request $request, Response $response, array $args): Response
    {
        $typed = Input::text($this->input($request), 'transaction');

        return $this->json($response, ['check' => $this->online->transaction(Customer::of($request)->user, $this->routeId($args), $typed)]);
    }

    /**
     * `$kind` bought for the service the route names; the key is read first.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404
     * @throws ValidationException 422
     * @throws RequestKeyReusedException 422 on `idempotency_key`
     * @throws CheckoutRefusedException
     */
    private function extra(Request $request, Response $response, array $args, ExtraKind $kind): Response
    {
        return $this->ordering($request, $response, $kind->orderType(), fn(string $key): CheckoutResult => $this->checkout->extra(StoreMiddleware::door($request), Customer::of($request)->user, $this->own($request, $args), $kind, $this->input($request), $key));
    }

    /**
     * An order of `$type` made and paid by `$order`, given the request's Idempotency-Key — read before anything else —, in
     * the key's turn and, through the mini app, once the bot's gates let the customer order (CheckoutTurns; how it is paid
     * is asked once it is priced, CustomerCheckout).
     *
     * @param \Closure(string): CheckoutResult $order
     * @throws RequestKeyReusedException 422 on `idempotency_key`
     * @throws ValidationException 422 on `status`
     * @throws TooManyAttemptsException 429: the same request is still under way
     * @throws CheckoutRefusedException
     * @throws ModelNotFoundException 404: `$order`'s, as the three below
     * @throws NoServerAvailableException
     * @throws RenewalUnderWayException
     * @throws GiftsChangedException
     */
    private function ordering(Request $request, Response $response, OrderType $type, \Closure $order): Response
    {
        $key = IdempotencyKey::of($request);
        $customer = Customer::of($request)->user;
        $result = $this->turns->take(StoreMiddleware::door($request), $customer, $type, $key, static fn(): CheckoutResult => $order($key));

        return $this->json($response, ['checkout' => $this->checkout->answer($customer, $result)]);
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
}
