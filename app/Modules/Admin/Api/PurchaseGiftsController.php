<?php

declare(strict_types=1);

namespace App\Modules\Admin\Api;

use App\Core\Exceptions\ValidationException;
use App\Core\Http\ApiController;
use App\Core\Http\IdempotencyKey;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderDirectory;
use App\Modules\Rewards\Exceptions\GiftNotGivenException;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Rewards\Services\GiftGiving;
use App\Modules\Rewards\Services\GiftOffers;
use App\Modules\Rewards\Services\GiftReport;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * «هدیه همراه خرید»: the shop's gift offers (Rewards\Services\GiftOffers) — listed, made, edited whole, switched, deleted
 * —, what they came to and the gifts given (GiftReport), and an order's gift given again by support (GiftGiving::again()).
 */
final class PurchaseGiftsController extends ApiController
{
    public function __construct(
        private readonly GiftOffers $offers,
        private readonly GiftReport $report,
        private readonly GiftGiving $giving,
        private readonly OrderDirectory $orders,
    ) {}

    /** GET /purchase-gifts?search=&state= — the shop's offers, the newest first. */
    public function index(Request $request, Response $response): Response
    {
        return $this->json($response, ['offers' => $this->offers->list($this->pageRequest($request))]);
    }

    /**
     * POST /purchase-gifts — the offer's form with its gifts; with an Idempotency-Key if the caller sends one: the same
     * offer again is answered by the one the key made.
     *
     * @throws ValidationException 422, every refusal at once
     */
    public function store(Request $request, Response $response): Response
    {
        return $this->json($response, ['offer' => $this->offers->present($this->offers->create($this->input($request), IdempotencyKey::optional($request)))], 201);
    }

    /**
     * PUT /purchase-gifts/{id} — the offer's form, whole: a gift it keeps with its id, one left out is removed.
     *
     * @param array<string, string> $args
     * @throws ValidationException 422, every refusal at once
     */
    public function update(Request $request, Response $response, array $args): Response
    {
        $offer = $this->offers->update($this->load(GiftOffer::class, $args), $this->input($request));

        return $this->json($response, ['offer' => $this->offers->present($offer)]);
    }

    /**
     * PATCH /purchase-gifts/{id} — {enabled}
     *
     * @param array<string, string> $args
     * @throws ValidationException 422 on `enabled`
     */
    public function patch(Request $request, Response $response, array $args): Response
    {
        $offer = $this->offers->setEnabled($this->load(GiftOffer::class, $args), $this->switch($request, 'enabled'));

        return $this->json($response, ['offer' => $this->offers->present($offer)]);
    }

    /**
     * DELETE /purchase-gifts/{id} — answers how many orders took it: they keep their gifts.
     *
     * @param array<string, string> $args
     */
    public function destroy(Request $request, Response $response, array $args): Response
    {
        return $this->json($response, ['orders' => $this->offers->delete($this->load(GiftOffer::class, $args))]);
    }

    /** GET /purchase-gifts/report?range=7|30|90|all */
    public function report(Request $request, Response $response): Response
    {
        return $this->json($response, ['report' => $this->report->summary($this->pageRequest($request)->text('range'))]);
    }

    /** GET /purchase-gifts/given?offer=&kind=&status=&user=&search=&page= */
    public function given(Request $request, Response $response): Response
    {
        return $this->json($response, $this->report->given($this->pageRequest($request))->toArray('gifts'));
    }

    /**
     * POST /orders/{id}/gifts/{gift}/give — «دوباره بده»: a gift still waiting, or one days of trying gave up on. Answers
     * the order's row as it stands after it.
     *
     * @param array<string, string> $args
     * @throws ModelNotFoundException 404 a gift that is not the order's
     * @throws GiftNotGivenException 422 it is not one to give, or could not be given now
     */
    public function give(Request $request, Response $response, array $args): Response
    {
        $order = $this->load(Order::class, $args);
        $this->giving->again(OrderGift::query()->where('order_id', $order->id)->findOrFail($this->routeId($args, 'gift')));

        return $this->json($response, ['order' => $this->orders->present($order->refresh()->load(OrderDirectory::RELATIONS))]);
    }
}
