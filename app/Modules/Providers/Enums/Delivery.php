<?php

declare(strict_types=1);

namespace App\Modules\Providers\Enums;

/**
 * What a server's customers get for a service («تحویل سرویس», the server form's `delivery`): its subscription link — one
 * link that carries every config and follows the panel's changes —, its config links each on its own (vless://, vmess://
 * … as the panel gives them, ProviderInterface::configsOf()), both, or the username and password they sign in with
 * (ClientInfo::$credentials: an SSH or OpenVPN account, an app login), alone or beside the link.
 */
enum Delivery: string
{
    case Subscription = 'subscription';
    case Configs = 'configs';
    case Both = 'both';
    case Credentials = 'credentials';
    case SubscriptionCredentials = 'subscription_credentials';

    /** What a server keeps when it says nothing, or something no case is: the subscription link. */
    public static function of(mixed $value): self
    {
        return is_string($value) ? self::tryFrom($value) ?? self::Subscription : self::Subscription;
    }

    /** Whether the customer gets the subscription link. */
    public function link(): bool
    {
        return match ($this) {
            self::Subscription, self::Both, self::SubscriptionCredentials => true,
            self::Configs, self::Credentials => false,
        };
    }

    /** Whether the customer gets the config links. */
    public function configs(): bool
    {
        return match ($this) {
            self::Configs, self::Both => true,
            self::Subscription, self::Credentials, self::SubscriptionCredentials => false,
        };
    }

    /** Whether the customer gets the username and password they sign in with. */
    public function credentials(): bool
    {
        return match ($this) {
            self::Credentials, self::SubscriptionCredentials => true,
            self::Subscription, self::Configs, self::Both => false,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Subscription => 'لینک اشتراک',
            self::Configs => 'کانفیگ',
            self::Both => 'لینک اشتراک و کانفیگ',
            self::Credentials => 'نام کاربری و رمز',
            self::SubscriptionCredentials => 'لینک اشتراک و نام کاربری و رمز',
        };
    }

    /** @return array<string, string> Every case's label by its value: the server form's choice. */
    public static function options(): array
    {
        return array_combine(array_column(self::cases(), 'value'), array_map(static fn(self $delivery): string => $delivery->label(), self::cases()));
    }
}
