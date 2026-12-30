<?php

declare(strict_types=1);

namespace App\Modules\Payments\Enums;

use App\Modules\Payments\Drivers\Stars\StarsGateway;
use App\Modules\Payments\GatewayRegistry;

/**
 * Where support sees the money of an online payment with their own eyes, and who answers about it: what its notes
 * (Services\PaymentService::noteWords()), its reports (Telegram\Reports\ShopReports), its refusals and its row on the
 * staff's screens (`money_place`, `money_teller`) say. Not every gateway is a company with a panel.
 */
enum MoneyPlace
{
    /** The gateway's own panel. */
    case Panel;
    /** Made straight on a blockchain (Contracts\NamingByPayer): its network, and the shop's wallet there. */
    case Network;
    /** Telegram Stars: the bot's own balance and transactions, in Telegram. */
    case Telegram;

    /** The place of a payment made with `$driver`; the panel for a driver no longer installed. */
    public static function of(string $driver, GatewayRegistry $gateways): self
    {
        return match (true) {
            $driver === StarsGateway::key() => self::Telegram,
            $gateways->namedByPayer($driver) => self::Network,
            default => self::Panel,
        };
    }

    /** Its name after «در». */
    public function name(): string
    {
        return match ($this) {
            self::Panel => 'پنل درگاه',
            self::Network => 'شبکه',
            self::Telegram => 'تراکنش‌های ستاره ربات در تلگرام',
        };
    }

    /** Who is asked, and says what came of such a payment: after «از» too, on the staff's «استعلام از …». */
    public function teller(): string
    {
        return match ($this) {
            self::Panel => 'درگاه',
            self::Network => 'شبکه',
            self::Telegram => 'تلگرام',
        };
    }
}
