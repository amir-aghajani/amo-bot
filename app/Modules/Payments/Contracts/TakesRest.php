<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/**
 * An online gateway whose page takes a sum in parts: a customer who paid a part pays the rest on the same page, as long
 * as it is open — AbanGateway's `partially_paid`, AtlasPay's `underpaid_awaiting_remainder`, CoinPayments' invoice that
 * stays unpaid with money on it. Such a payment is shown its page again while money is in on it, with words about the
 * rest (Services\OnlinePayments::takesRest()). Every other gateway's money in is a whole sum on its way, or is held at
 * once when it came short: no surface asks for more on it, though a checkout paid again shows the same page
 * (Services\PaymentService::withMoneyIn()) — a new one beside it would be paid twice —, but where it opens once
 * (SingleUsePage).
 */
interface TakesRest extends OnlineGateway {}
