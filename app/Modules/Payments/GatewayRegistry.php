<?php

declare(strict_types=1);

namespace App\Modules\Payments;

use App\Core\Drivers\Registry;
use App\Core\Drivers\UnknownDriverException;
use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\Secret;
use App\Modules\Payments\Contracts\CredentialBound;
use App\Modules\Payments\Contracts\GatewayDriver;
use App\Modules\Payments\Contracts\GatewayInterface;
use App\Modules\Payments\Contracts\NamingByHand;
use App\Modules\Payments\Contracts\NamingByPayer;
use App\Modules\Payments\Contracts\NamingReturn;
use App\Modules\Payments\Contracts\OnlineGateway;
use App\Modules\Payments\Contracts\OwnRate;
use App\Modules\Payments\Contracts\RegistersWebhook;
use App\Modules\Payments\Contracts\TelegramPayer;
use App\Modules\Payments\Drivers\GatewayHttp;
use App\Modules\Payments\Enums\GatewayKind;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Users\Models\User;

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

    /**
     * Whether support may give the driver's gateway a return's word by hand (Contracts\NamingByHand: BitPay.ir's
     * transaction id, «ثبت شماره تراکنش»).
     */
    public function namedByHand(string $driver): bool
    {
        return $this->onlineGatewayIs($driver, NamingByHand::class);
    }

    /**
     * Whether the payer may give the driver's gateway that word too (Contracts\NamingByPayer: the hash of a transfer made
     * straight on a blockchain, «ثبت هش تراکنش»).
     */
    public function namedByPayer(string $driver): bool
    {
        return $this->onlineGatewayIs($driver, NamingByPayer::class);
    }

    /**
     * Whether the driver's gateway is asked about a payment with what its customer's return from the gateway's page names
     * (Contracts\NamingReturn): they are to come back once they paid, so it is confirmed at once. Some cannot confirm one
     * without it (PayStar, BitPay.ir), some only do so better with it (PayPing), so nobody is told that a payment without a
     * return is lost. Not one whose payer names the transfer by hand (namedByPayer()): it has no page to come back from.
     */
    public function namedByReturn(string $driver): bool
    {
        return $this->onlineGatewayIs($driver, NamingReturn::class) && !$this->namedByPayer($driver);
    }

    /**
     * Whether the driver's gateway can be asked about a payment only with a word named on it (BitPay.ir: its verify takes
     * the transaction's id, and it has no other question): one whose word support alone gives by hand (namedByHand()). One
     * whose payer may give it too (namedByPayer()) reads its network with none, and the word only helps it.
     */
    public function asksOnlyNamed(string $driver): bool
    {
        return $this->namedByHand($driver) && !$this->namedByPayer($driver);
    }

    /**
     * Whether the method's gateway takes only a payer with a Telegram account (Contracts\TelegramPayer: Rialit) and
     * `$customer` has none; never asked without one (null).
     */
    public function lacksPayer(PaymentMethod $method, ?User $customer): bool
    {
        return $customer !== null && $customer->telegram_id === null && $this->onlineGatewayIs($method->driver, TelegramPayer::class);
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

    /**
     * The currency the method's gateway is asked in (GatewayDriver::currency()); Toman for a driver no longer installed,
     * which is offered to nobody.
     */
    public function currency(PaymentMethod $method): Currency
    {
        $driver = $this->find($method->driver);

        return $driver === null ? Currency::IRT : $driver->currency($this->plain($driver, $method));
    }

    /**
     * The rate of its own a method in a foreign currency converts at (Contracts\OwnRate: NOWPayments' `usd_rate`), Toman
     * per unit; null for none — the shop's pricing rate is used —, a driver without one, or none installed.
     *
     * @return numeric-string|null
     */
    public function ownRate(PaymentMethod $method): ?string
    {
        $driver = $this->find($method->driver);

        return $driver instanceof OwnRate ? $driver->ownRate($this->plain($driver, $method)) : null;
    }

    /** Whether the method is in its gateway's test mode now, as its driver's summary says (GatewayDriver::TEST_MODE). */
    public function inTestMode(PaymentMethod $method): bool
    {
        return $this->summary($method) === GatewayDriver::TEST_MODE;
    }

    /**
     * Whether an online payment was opened in its gateway's test mode, as its gateway keeps it on the invoice: Zarinpal's,
     * AqayePardakht's, Zibal's (its test account), BitPay.ir's (its test key) and OxaPay's `sandbox`, AbanGateway's (a
     * test key's invoice) and Crypto Pay's (its test network) `test`. Null for a gateway that keeps no mode.
     */
    public static function openedInTest(Payment $payment): ?bool
    {
        $mode = $payment->invoice['sandbox'] ?? $payment->invoice['test'] ?? null;

        return is_bool($mode) ? $mode : null;
    }

    /**
     * Whether the payment was opened under another credential than its method has now (Contracts\CredentialBound): the
     * fingerprint its open() kept is not the one its gateway makes now (Drivers\GatewayHttp::otherCredential()). False for
     * a gateway that keeps none or is no longer installed, a payment kept without one, or none to make now.
     */
    public function credentialMoved(Payment $payment): bool
    {
        return GatewayHttp::otherCredential($payment, $this->credentialPrint($payment->method));
    }

    /**
     * The fingerprint of the credential the method has now (Contracts\CredentialBound::credentialPrint()): what a payment
     * opened now would keep. Null for a gateway that keeps none or is no longer installed, or none to make now.
     */
    public function credentialPrint(PaymentMethod $method): ?string
    {
        if (!$this->onlineGatewayIs($method->driver, CredentialBound::class)) {
            return null;
        }
        $gateway = $this->forMethod($method);

        return $gateway instanceof CredentialBound ? $gateway->credentialPrint() : null;
    }

    /**
     * Whether a checkout may show the payment's page again (Services\PaymentService::openOnline(), the website's order):
     * opened in the mode its method is in now, test or live (openedInTest(); a gateway that keeps no mode, as before),
     * and under the credential it has now (credentialMoved()).
     */
    public function offersAgain(Payment $payment): bool
    {
        $testing = $this->inTestMode($payment->method);

        return (self::openedInTest($payment) ?? $testing) === $testing && !$this->credentialMoved($payment);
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

    /**
     * The method's settings without its secrets — each read as none, nothing decrypted —: what its currency and its own
     * rate are asked of, for every method a checkout lists.
     *
     * @return array<string, mixed> By field name
     */
    private function plain(GatewayDriver $driver, PaymentMethod $method): array
    {
        $config = $method->config;

        return $driver->describe()->form->values(static fn(Field $field): mixed => $field instanceof Secret ? null : $config[$field->key] ?? null);
    }
}
