<?php

declare(strict_types=1);

namespace App\Modules\Payments;

use App\Core\Drivers\Registry;
use App\Core\Drivers\UnknownDriverException;
use App\Core\Forms\Fields\Field;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Contracts\GatewayInterface;
use App\Modules\Payments\Contracts\OnlineGateway;
use App\Modules\Payments\Contracts\RegistersWebhook;
use App\Modules\Payments\Contracts\TelegramPayer;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;

/**
 * The gateway drivers (`payment.drivers` in bootstrap/container.php) and what the shop reads of a method row through
 * its driver: its kind, its one-line summary and its gateway, built from the row's config as the driver's form reads it.
 */
final class GatewayRegistry
{
    /** @param Registry<GatewayDriver> $drivers */
    public function __construct(
        private readonly Registry $drivers,
        private readonly MethodSettings $kept,
    ) {}

    /** @return list<GatewayDriver> Every driver, in the order they are registered: the "add method" picker's. */
    public function all(): array
    {
        return $this->drivers->all();
    }

    /** The driver of that key; null for one no longer installed — a row of it can only be switched off or deleted. */
    public function find(string $driver): ?GatewayDriver
    {
        return $this->drivers->find($driver);
    }

    /** How the driver settles, as its `kind` trait says; null for a driver no longer installed. */
    public function kind(string $driver): ?GatewayKind
    {
        $kind = $this->find($driver)?->describe()->traits[GatewayDriver::KIND] ?? null;

        return is_string($kind) ? GatewayKind::tryFrom($kind) : null;
    }

    /** Whether the driver is part of the shop itself, as its `builtin` trait says: the wallet, one row in every shop. */
    public function builtin(string $driver): bool
    {
        return ($this->find($driver)?->describe()->traits[GatewayDriver::BUILTIN] ?? false) === true;
    }

    /**
     * Whether the method is a card transfer (GatewayKind::Manual): paid outside the shop, its receipt what a person — or
     * its review window — accepts. Not the wallet, which settles at once, nor a driver no longer installed.
     */
    public function isManual(PaymentMethod $method): bool
    {
        return $this->kind($method->driver) === GatewayKind::Manual;
    }

    /**
     * Whether the payment was made on an online gateway (GatewayKind::Online): its driver's kind — or, its driver no longer
     * installed, a page opened on it (`link`): still asked about on demand (OnlinePayments::check()), which hands it to
     * support.
     */
    public function isOnline(Payment $payment): bool
    {
        $kind = $this->kind($payment->method->driver);

        return $kind === GatewayKind::Online || ($kind === null && $payment->link !== null);
    }

    /** Whether the shop sets the driver's webhook address at its gateway itself (Contracts\RegistersWebhook: Rialit). */
    public function registersWebhook(string $driver): bool
    {
        return $this->onlineGatewayIs($driver, RegistersWebhook::class);
    }

    /** Whether the driver's gateway takes only a payer with a Telegram account (Contracts\TelegramPayer: Rialit). */
    public function paidByTelegram(string $driver): bool
    {
        return $this->onlineGatewayIs($driver, TelegramPayer::class);
    }

    /**
     * The driver's one line about the method from its settings; null for none (the wallet; a card method, whose cards are
     * rows of their own), or no driver installed.
     */
    public function summary(PaymentMethod $method): ?string
    {
        $driver = $this->find($method->driver);

        return $driver === null ? null : $driver->summary($this->settings($driver, $method));
    }

    /** @throws UnknownDriverException for a row whose driver is no longer installed */
    public function forMethod(PaymentMethod $method): GatewayInterface
    {
        $driver = $this->drivers->get($method->driver);

        return $driver->gateway($this->settings($driver, $method));
    }

    /** The gateway a payment was started on: its method's (a method that has payments is never deleted). */
    public function forPayment(Payment $payment): GatewayInterface
    {
        return $this->forMethod($payment->method);
    }

    /**
     * Whether the driver's gateway is an online one of `$contract`. A driver's gateway is of one type whatever its
     * settings, so one made of none says it — nothing decrypted, nothing called. False for a driver no longer installed.
     *
     * @param class-string<OnlineGateway> $contract
     */
    private function onlineGatewayIs(string $driver, string $contract): bool
    {
        return $this->kind($driver) === GatewayKind::Online && $this->drivers->get($driver)->gateway([]) instanceof $contract;
    }

    /**
     * The method's settings as its driver reads them: each field of its form from the row's config, its secrets readable
     * (MethodSettings).
     *
     * @return array<string, mixed> By field name
     */
    private function settings(GatewayDriver $driver, PaymentMethod $method): array
    {
        $config = $this->kept->read($driver, $method->config);

        return $driver->describe()->form->values(static fn(Field $field): mixed => $config[$field->key] ?? null);
    }
}
