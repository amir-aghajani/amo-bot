<?php

declare(strict_types=1);

namespace App\Modules\Admin\Api;

use App\Core\Database\Page;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\ApiController;
use App\Core\Http\IdempotencyKey;
use App\Modules\Auth\Principal;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\RefundQuotes;
use App\Modules\Subscriptions\Services\ServiceTransfers;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Subscriptions\Services\SubscriptionDirectory;
use App\Modules\Users\Services\UserDirectory;
use App\Support\Input;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The subscriptions screen (SubscriptionDirectory) and the modal's operations (SubscriptionActions, by the request's
 * principal): sync from the panel, extend, switch off or on, move to another server, hand to another customer
 * (ServiceTransfers), delete — with what it would give back to the wallet worked out first (RefundQuotes) —, and a
 * metered service's wallet charges. An operation answers the fresh row (a delete: 204), or a refusal: 422 the state or
 * a field, 403 a shop admin's own service, 409 another change in flight, 502 a panel (under `errors.panel`, or a move's
 * `errors.previous`/`errors.target`).
 */
final class SubscriptionsController extends ApiController
{
    private const RELATIONS = ['user', 'plan', 'server'];

    public function __construct(
        private readonly SubscriptionDirectory $subscriptions,
        private readonly SubscriptionActions $actions,
        private readonly ServiceTransfers $transfers,
        private readonly RefundQuotes $quotes,
    ) {}

    /** GET /subscriptions?search=&status=&server=&user=&sort=&dir=&page= */
    public function index(Request $request, Response $response): Response
    {
        return $this->json($response, $this->subscriptions->search($this->pageRequest($request))->toArray('subscriptions'));
    }

    /**
     * GET /subscriptions/{id} — one service as the list shows it: the modal keeps it fresh while it is open
     *
     * @param array<string, string> $args
     */
    public function show(Request $request, Response $response, array $args): Response
    {
        return $this->present($response, $this->load(Subscription::class, $args, self::RELATIONS));
    }

    /**
     * POST /subscriptions/{id}/sync — the panel's numbers again, and its configs on a server that delivers them
     *
     * @param array<string, string> $args
     */
    public function sync(Request $request, Response $response, array $args): Response
    {
        $subscription = $this->load(Subscription::class, $args, self::RELATIONS);
        $this->actions->sync($subscription, Principal::of($request)->actor());

        return $this->present($response, $subscription);
    }

    /**
     * POST /subscriptions/{id}/extend — {days, traffic_gb, note?, notify?}: days and traffic on top of what the service
     * has, under the name of whoever gave them; the note goes to the customer, who hears it unless `notify` is off. With an
     * Idempotency-Key if the caller sends one: the same extension again is answered by the service as it is, nothing added.
     *
     * @param array<string, string> $args
     */
    public function extend(Request $request, Response $response, array $args): Response
    {
        $subscription = $this->load(Subscription::class, $args, self::RELATIONS);
        $this->actions->extend($subscription, Principal::of($request)->actor(), $this->input($request), IdempotencyKey::optional($request));

        return $this->present($response, $subscription);
    }

    /**
     * POST /subscriptions/{id}/disable — {note?}: the note goes to the customer
     *
     * @param array<string, string> $args
     */
    public function disable(Request $request, Response $response, array $args): Response
    {
        $note = Input::note($this->input($request), 'note');
        $subscription = $this->load(Subscription::class, $args, self::RELATIONS);
        $this->actions->disable($subscription, Principal::of($request)->actor(), $note);

        return $this->present($response, $subscription);
    }

    /**
     * POST /subscriptions/{id}/enable
     *
     * @param array<string, string> $args
     */
    public function enable(Request $request, Response $response, array $args): Response
    {
        $subscription = $this->load(Subscription::class, $args, self::RELATIONS);
        $this->actions->enable($subscription, Principal::of($request)->actor());

        return $this->present($response, $subscription);
    }

    /**
     * POST /subscriptions/{id}/move — {server_id, leave_previous?}: the customer gets the new link. One service per
     * request: the screen moves a selection one by one and shows how each went.
     *
     * @param array<string, string> $args
     */
    public function move(Request $request, Response $response, array $args): Response
    {
        $leavePrevious = $this->switch($request, 'leave_previous', false);
        $subscription = $this->load(Subscription::class, $args, self::RELATIONS);
        $this->actions->move($subscription, Principal::of($request)->actor(), Input::integer($this->input($request), 'server_id'), $leavePrevious);

        return $this->present($response, $subscription);
    }

    /**
     * GET /subscriptions/{id}/transfer?telegram_id= — before a transfer: the shop's customer with that Telegram id who may
     * receive the service (ServiceTransfers::recipient()), or the transfer's refusal; nothing changed
     *
     * @param array<string, string> $args
     */
    public function transferRecipient(Request $request, Response $response, array $args): Response
    {
        $subscription = $this->load(Subscription::class, $args, self::RELATIONS);
        $recipient = $this->transfers->recipient($subscription, $request->getQueryParams()['telegram_id'] ?? null, Principal::of($request)->actor());

        return $this->json($response, ['recipient' => UserDirectory::presentRef($recipient)]);
    }

    /**
     * POST /subscriptions/{id}/transfer — {telegram_id}: the service handed to the shop's customer with that Telegram id
     * (ServiceTransfers), «تمدید خودکار» off; both customers hear of it. Answers the fresh row, its new customer on it.
     *
     * @param array<string, string> $args
     */
    public function transfer(Request $request, Response $response, array $args): Response
    {
        $input = $this->input($request);
        $subscription = $this->load(Subscription::class, $args, self::RELATIONS);
        $this->transfers->transferById($subscription, $input['telegram_id'] ?? null, Principal::of($request)->actor());

        return $this->present($response, $subscription);
    }

    /**
     * GET /subscriptions/{id}/usage-charges?page= — the charges of a service the wallet pays as it is used, newest first
     * (none for any other service): the wallet's and, in an agent's shop, those of the agent's traffic alone too (`bytes`
     * and `amount` 0, `pool_bytes` what it drew)
     *
     * @param array<string, string> $args
     */
    public function usageCharges(Request $request, Response $response, array $args): Response
    {
        $subscription = $this->load(Subscription::class, $args);
        $charges = UsageCharge::query()->where('subscription_id', $subscription->id)->orderByDesc('id');

        return $this->json($response, Page::fetch($charges, $this->pageRequest($request), self::presentCharge(...))->toArray('charges'));
    }

    /**
     * One charge as the service's dialog lists it.
     *
     * @return array{id: int, bytes: int, amount: string, gb_price: string, pool_bytes: int, order_id: int|null, created_at: string|null}
     */
    private static function presentCharge(UsageCharge $charge): array
    {
        return [
            'id' => $charge->id,
            'bytes' => $charge->bytes,
            'amount' => $charge->amount,
            'gb_price' => $charge->gb_price,
            'pool_bytes' => $charge->pool_bytes,
            'order_id' => $charge->order_id,
            'created_at' => $charge->created_at?->toIso8601String(),
        ];
    }

    /**
     * GET /subscriptions/{id}/refund-quote — what deleting the service would give back to its customer's wallet now
     * (RefundQuotes), nothing changed
     *
     * @param array<string, string> $args
     */
    public function refundQuote(Request $request, Response $response, array $args): Response
    {
        return $this->json($response, ['quote' => $this->quotes->quote($this->load(Subscription::class, $args, self::RELATIONS))->toArray()]);
    }

    /**
     * POST /subscriptions/{id}/delete — {note?, leave_panel?, refund_amount?, refund_fingerprint?}: the service is gone for
     * good (204); the note goes to the customer, when they hear at all; leave_panel deletes it without contacting its panel
     * (out of reach), whose client then stays there; refund_amount (whole Toman, up to what was paid for what it still has)
     * goes to the customer's wallet with it, sent with refund_fingerprint — that of the quote the amount was chosen from
     *
     * @param array<string, string> $args
     */
    public function delete(Request $request, Response $response, array $args): Response
    {
        $input = $this->input($request);
        $note = Input::note($input, 'note');
        $giveBack = self::refundAmount($input['refund_amount'] ?? null);
        $seen = $input['refund_fingerprint'] ?? null;
        $leavePanel = $this->switch($request, 'leave_panel', false);
        $subscription = $this->load(Subscription::class, $args, self::RELATIONS);
        $this->actions->delete($subscription, Principal::of($request)->actor(), $note, $leavePanel, giveBack: $giveBack, fingerprint: is_string($seen) ? trim($seen) : null);

        return $this->noContent($response);
    }

    /**
     * `refund_amount` as whole Toman; null when left out or blank. A whole number past what an amount reads as (twelve
     * digits) is kept as it is, for the delete to refuse as more than was paid.
     *
     * @return numeric-string|null
     * @throws ValidationException 422 on `refund_amount` for anything else
     */
    private static function refundAmount(mixed $value): ?string
    {
        $amount = Input::optionalAmountOf($value, 0, PHP_INT_MAX);
        if ($amount !== false) {
            return $amount;
        }
        $digits = str_replace([',', ' '], '', Input::numberOf($value));

        return preg_match('/^([0-9]{13,})(?:\.0{1,2})?\z/', $digits, $match) === 1 ? $match[1] : throw ValidationException::on('refund_amount', SubscriptionActions::REFUND_NOT_WHOLE);
    }

    private function present(Response $response, Subscription $subscription): Response
    {
        return $this->json($response, ['subscription' => $this->subscriptions->present($subscription)]);
    }
}
