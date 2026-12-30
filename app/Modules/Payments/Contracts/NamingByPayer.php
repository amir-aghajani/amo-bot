<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/**
 * A gateway whose return's word the payer may give too, not support alone (NamingByHand): the hash of the transfer they
 * made, for a payment made straight on a blockchain (Drivers\Chain) that the shop did not find by itself — sent from an
 * exchange that took its fee off the amount, say. A marker with no methods: typed() reads what the payer gave as it
 * reads support's, the word is kept and asked with as a return's is (Services\OnlinePayments::heardReturn()), and it is
 * believed no more than one — check() looks the transfer up on its network and decides. GatewayRegistry::namedByPayer()
 * tells such a driver; the bot, the Store API and the mini app offer the payer the field.
 */
interface NamingByPayer extends NamingByHand {}
