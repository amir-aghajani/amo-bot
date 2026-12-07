<?php

declare(strict_types=1);

namespace App\Modules\Store\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * A service's QR card the server cannot draw now (Telegram\Qr\QrCard::render() gave none: no GD, a background it cannot
 * read, a link no code holds): a 503, the link itself still the customer's to copy. A config's card (config()) is also
 * refused so when the service has no such config now — its configs read again meanwhile —, the config to copy instead.
 */
final class QrCardUnavailableException extends DomainRuleException
{
    public const MESSAGE = 'تصویر QR این سرویس الان ساخته نشد؛ لینک اشتراک را کپی کنید.';

    public const CONFIG = 'تصویر QR این کانفیگ ساخته نشد؛ خود کانفیگ را کپی کنید.';

    public function __construct(string $message = self::MESSAGE)
    {
        parent::__construct($message);
    }

    /** A config's card: none drawn (too long for a code), or no such config. */
    public static function config(): self
    {
        return new self(self::CONFIG);
    }

    public function status(): int
    {
        return 503;
    }
}
