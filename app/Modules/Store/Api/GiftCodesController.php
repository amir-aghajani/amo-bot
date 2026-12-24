<?php

declare(strict_types=1);

namespace App\Modules\Store\Api;

use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\ApiController;
use App\Modules\Accounts\Http\Customer;
use App\Modules\Rewards\Exceptions\GiftCodeRefusedException;
use App\Modules\Store\Http\StoreMiddleware;
use App\Modules\Store\Services\CustomerGates;
use App\Modules\Store\Services\CustomerGiftCodes;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * A signed-in customer redeems a gift code (Store\Services\CustomerGiftCodes) — through the mini app, once the bot's gates
 * let them (Store\Services\CustomerGates::holdBack(); no moment of the phone rule's, so their number only while the
 * shop asks it before everything).
 */
final class GiftCodesController extends ApiController
{
    public function __construct(
        private readonly CustomerGiftCodes $codes,
        private readonly CustomerGates $gates,
    ) {}

    /**
     * POST /gift-codes/redeem — {code}: what it gave.
     *
     * @throws ValidationException 422 on `status`: the bot's gates hold them back
     * @throws GiftCodeRefusedException 422 on `code`
     * @throws TooManyAttemptsException 429
     */
    public function redeem(Request $request, Response $response): Response
    {
        $customer = Customer::of($request)->user;
        $this->gates->holdBack(StoreMiddleware::door($request), $customer);

        return $this->json($response, ['gift' => $this->codes->redeem($customer, $this->input($request), $request)]);
    }
}
