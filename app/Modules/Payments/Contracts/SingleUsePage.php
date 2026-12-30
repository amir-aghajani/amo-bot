<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/**
 * An online gateway whose own page, the one the shop's page leads the customer on to (DTO\OnlineRequest::viaShop()),
 * opens once (Vandar and PayStar among them: Vandar's v3 docs say its bank's address is used once): once that page has
 * been served (Controllers\CallbackController, `?go=1`), the payment's invoice is marked `led`, and the order's next
 * payment with the method opens a new page rather than showing this one again — this one closed, still asked of its
 * gateway, which settles money paid on it (Services\PaymentService::openOnline()).
 */
interface SingleUsePage extends OnlineGateway {}
