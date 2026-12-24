<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Enums;

/**
 * How a plan is paid for (`plans.billing`), chosen when it is made and never changed once an order or a service points
 * at it: by the term — its price buys a period and a quota («زمانی») —, or by usage («پرداخت به ازای مصرف»): its price
 * is a one-time creation fee, and the wallet pays each GB its service uses at the plan's price per GB, the service
 * switched off on its panel while the wallet cannot pay (Metering).
 */
enum PlanBilling: string
{
    case Term = 'term';
    case Usage = 'usage';
}
