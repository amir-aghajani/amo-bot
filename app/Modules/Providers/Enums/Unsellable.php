<?php

declare(strict_types=1);

namespace App\Modules\Providers\Enums;

/**
 * What keeps a server from being sold on now, a case for each reason Services\ServerReadiness words: what a screen
 * tells the reasons apart by, never by their sentences (the API's `unsellable_code`).
 */
enum Unsellable: string
{
    /** This installation does not have its connector. */
    case NoConnector = 'no_connector';
    /** Its connector's own word (Contracts\ShapedPerServer::problemOf()): a «پنل سفارشی» without a full test run. */
    case Connector = 'connector';
    case SwitchedOff = 'switched_off';
    /** Never checked: whether its panel serves the links it hands over is unknown. */
    case Unchecked = 'unchecked';
    case NoLinks = 'no_links';
    case NoConfigs = 'no_configs';
    case NoCredentials = 'no_credentials';
    /** The panel blocks the shop's account (an unpaid invoice). */
    case Blocked = 'blocked';
    case Full = 'full';
    /** Its services are frozen («توقف سرویس‌ها»): it takes no client at all meanwhile. */
    case Frozen = 'frozen';
    /** The owner closed its new purchases («بستن خرید»): it still takes what was paid before, and moves. */
    case SalesClosed = 'sales_closed';
}
