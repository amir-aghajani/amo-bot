<?php

declare(strict_types=1);

namespace App\Modules\Providers\Enums;

/**
 * What a server's customers get for a service («تحویل سرویس», the server form's `delivery`): its subscription link — one
 * link that carries every config and follows the panel's changes —, its config links each on its own (vless://, vmess://
 * … as the panel gives them, ProviderInterface::configsOf()), or both.
 */
enum Delivery: string
{
    case Subscription = 'subscription';
    case Configs = 'configs';
    case Both = 'both';

    /** What a server keeps when it says nothing, or something no case is: the subscription link, as before. */
    public static function of(mixed $value): self
    {
        return is_string($value) ? self::tryFrom($value) ?? self::Subscription : self::Subscription;
    }

    /** Whether the customer gets the subscription link. */
    public function link(): bool
    {
        return $this !== self::Configs;
    }

    /** Whether the customer gets the config links. */
    public function configs(): bool
    {
        return $this !== self::Subscription;
    }

    public function label(): string
    {
        return match ($this) {
            self::Subscription => 'لینک اشتراک',
            self::Configs => 'کانفیگ',
            self::Both => 'لینک اشتراک و کانفیگ',
        };
    }
}
