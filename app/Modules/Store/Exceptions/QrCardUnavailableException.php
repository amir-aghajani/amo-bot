<?php

declare(strict_types=1);

namespace App\Modules\Store\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * A service's QR card the server cannot draw now (Telegram\Qr\QrCard::render() gave none: no GD, a background it cannot
 * read, a link no code holds): a 503, the link itself still the customer's to copy. A config's card is refused so too:
 * one not drawn (config()), the config to copy instead — and one the service has no config for at that place now
 * (configGone(): its configs read again meanwhile, a new link), said under `config` so a client tells the two apart and
 * reads the configs again rather than offer a config that may no longer work.
 */
final class QrCardUnavailableException extends DomainRuleException
{
    public const MESSAGE = 'تصویر QR این سرویس الان ساخته نشد؛ لینک اشتراک را کپی کنید.';
    public const CONFIG = 'تصویر QR این کانفیگ ساخته نشد؛ خود کانفیگ را کپی کنید.';
    public const FILE = 'تصویر QR این فایل کانفیگ ساخته نشد؛ به جای آن از خود فایل یا متن آن استفاده کنید.';
    public const CONFIG_GONE = 'این کانفیگ در کانفیگ‌های فعلی سرویس نیست؛ کانفیگ‌ها را دوباره بگیرید.';

    public function __construct(string $message = self::MESSAGE, private readonly ?string $on = null)
    {
        parent::__construct($message);
    }

    /** A config's card not drawn: too long for a code. */
    public static function config(): self
    {
        return new self(self::CONFIG);
    }

    /**
     * A file config's card not drawn: its text too long for a code a phone reads, or no whole file. Its line is never
     * one to copy; its text is, wherever the customer reads this, also where their phone cannot save the file.
     */
    public static function file(): self
    {
        return new self(self::FILE);
    }

    /** No config at the place asked among the service's configs now (or no place: the index is no whole number). */
    public static function configGone(): self
    {
        return new self(self::CONFIG_GONE, 'config');
    }

    public function status(): int
    {
        return 503;
    }

    protected function field(): ?string
    {
        return $this->on;
    }
}
