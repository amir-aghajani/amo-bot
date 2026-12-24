<?php

declare(strict_types=1);

namespace App\Modules\Telegram;

/**
 * A handler that answers whoever manages the shop from the bot — its management, /broadcast, /emoji —, never a customer:
 * the Dispatcher runs it outside the customer's price style (CustomerPriceStyle), so what it says shows full Toman.
 */
interface ForAdmins extends Handler {}
