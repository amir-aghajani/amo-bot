<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Zibal;

use App\Core\Security\Encrypter;
use App\Modules\Payments\Contracts\CredentialBound;
use App\Modules\Payments\Drivers\GatewayHttp;
use App\Modules\Payments\Drivers\OnlinePage;
use App\Modules\Payments\DTO\OnlineInvoice;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\DTO\OnlineVerdict;
use App\Modules\Payments\Enums\UnverifiedHold;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use GuzzleHttp\ClientInterface;

/**
 * A Zibal method's gateway, on its IPG API (the merchant code in each call's body): a payment is requested in Rial
 * (v1/request) and the customer sent to its page (start/<trackId>) — through a page on the shop's own address, since Zibal
 * opens it only for a referrer of the gateway's registered website (OnlineRequest::viaShop()) —, then back to the shop's
 * callback address in their browser (`trackId`, `success` and `status` in the query: only a reason to ask). What came of
 * it is asked of v1/inquiry — status 1 or 2 money in, -1 not paid yet while its page takes money, a cancel, a bank's
 * refusal, a refund or a reversal none — and money in is confirmed by v1/verify (100 now, 201 before: both paid), the
 * amount Zibal says it took held to what was asked by the shop itself (verify takes none): another is held for support,
 * never verified as this payment, and so is one verified for an amount Zibal names nowhere. Zibal's public test account —
 * the merchant `zibal`, the method's test switch or its code — moves no money; a payment opened on it is asked of it
 * while the method is on it, and closed unasked once the method is live (an old test link "paid" would deliver for
 * nothing; Services\OnlinePayments closes it before asking); one opened with the gateway's own code is asked only with
 * that code — told by a keyed fingerprint of it (Contracts\CredentialBound), since another code's Zibal would answer it
 * knows no such track id —, and held for support should the shop give up on it first. Not its lazy method (request/lazy,
 * verify), whose payments go back to the card unless verified within 20 minutes. Its details kept on the payment
 * (`payments.invoice`): the track id, the amount asked in Rial, the page the shop's page leads on to, whether it was
 * opened on the test account and, if not, the fingerprint of the code it was opened with (`credential_print`, never the
 * code). A verified payment's bank reference (`refNumber`) is its reference.
 */
final class ZibalGateway implements CredentialBound
{
    use OnlinePage;

    public const API = 'https://gateway.zibal.ir';
    public const REQUEST = '/v1/request';
    public const VERIFY = '/v1/verify';
    public const INQUIRY = '/v1/inquiry';
    public const START = 'https://gateway.zibal.ir/start/';

    /** The merchant of Zibal's public test account. */
    public const TEST_MERCHANT = 'zibal';

    /** Minutes the shop keeps a page: Zibal says nothing of its own limit. */
    public const PAGE_MINUTES = 15;

    /** Zibal's answer (`result`): done — a payment requested, a report made, a payment verified now. */
    private const DONE = 100;

    /** v1/verify: verified before. */
    private const VERIFIED_BEFORE = 201;

    /** v1/inquiry, v1/verify: a track id Zibal does not know. */
    private const UNKNOWN_TRACK = 203;

    /** A payment's status: paid and verified, paid and not verified yet. */
    private const PAID = [1, 2];

    /** A payment's status: not paid yet. */
    private const AWAITING = -1;

    /**
     * A payment's status that took no money: cancelled by the customer (3), refused by the bank — the card, its balance,
     * its password, its limits, the switch (4 to 12) —, refunded or being refunded (15, 16), reversed (18), or refused as
     * the merchant's (21).
     */
    private const NO_MONEY = [3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 15, 16, 18, 21];

    public function __construct(
        private readonly string $merchant,
        private readonly bool $testMode,
        private readonly ClientInterface $http,
        private readonly Encrypter $encrypter,
    ) {}

    /** The key a Zibal method's row is stored under (payment_methods.driver): its driver's. */
    public static function key(): string
    {
        return 'zibal';
    }

    /** Whether a method of this merchant code and test switch works on Zibal's test account. */
    public static function isTest(string $merchant, bool $testMode): bool
    {
        return $testMode || $merchant === self::TEST_MERCHANT;
    }

    public function open(Payment $payment, OnlineRequest $request): OnlineInvoice
    {
        $test = self::isTest($this->merchant, $this->testMode);
        $rial = $request->amount * 10;
        [$status, $answer] = $this->call($test ? self::TEST_MERCHANT : $this->merchant, self::REQUEST, [
            'amount' => $rial,
            'callbackUrl' => $request->callbackUrl,
            'description' => $request->description,
            'orderId' => $request->orderId,
        ]);
        $track = GatewayHttp::whole($answer['trackId'] ?? null);
        if (self::number($answer['result'] ?? null) !== self::DONE || $track === null || $track <= 0) {
            throw new GatewayUnavailableException(self::refusal('would not request a payment', $status, $answer));
        }

        $print = $test ? null : $this->credentialPrint();

        return new OnlineInvoice($request->viaShop(), OnlineInvoice::until(null, self::PAGE_MINUTES), (string) $track, [
            'track_id' => $track,
            'amount' => $rial,
            // Zibal's own page, which the shop's page leads on to.
            'page' => self::START . $track,
            'sandbox' => $test,
        ] + ($print === null ? [] : [self::PRINT => $print]));
    }

    /** The fingerprint of the merchant code the method has now (Contracts\CredentialBound). */
    public function credentialPrint(): ?string
    {
        return GatewayHttp::fingerprint($this->encrypter, $this->merchant);
    }

    public function check(Payment $payment): OnlineVerdict
    {
        $invoice = $payment->invoice ?? [];
        $track = $invoice['track_id'] ?? null;
        $rial = $invoice['amount'] ?? null;
        if (!is_int($track) || $track <= 0 || !is_int($rial)) {
            throw new GatewayUnavailableException("Payment #{$payment->id} keeps no Zibal track id and amount.");
        }
        $opened = $invoice['sandbox'] ?? null;
        // Opened on the test account, and the method live now: no money moved on it, and an old test link "paid" now
        // would deliver for nothing — closed, never asked.
        if ($opened === true && !self::isTest($this->merchant, $this->testMode)) {
            return OnlineVerdict::closed();
        }
        $merchant = $this->merchantOf($payment, $opened);
        if ($merchant !== self::TEST_MERCHANT) {
            $this->sameMerchant($payment);
        }

        [$status, $answer] = $this->call($merchant, self::INQUIRY, ['trackId' => $track]);
        $result = self::number($answer['result'] ?? null);
        if ($result === self::UNKNOWN_TRACK) {
            return OnlineVerdict::closed();
        }
        if ($result !== self::DONE) {
            throw new GatewayUnavailableException(self::refusal("did not say what came of track id {$track}", $status, $answer));
        }
        $state = self::number($answer['status'] ?? null);

        return match (true) {
            in_array($state, self::PAID, true) => $this->verify($payment, $merchant, $track, $rial, $answer),
            // Not paid: maybe not yet — the customer may still be on its page.
            $state === self::AWAITING => self::whilePageOpen($payment),
            in_array($state, self::NO_MONEY, true) => OnlineVerdict::closed(),
            default => throw new GatewayUnavailableException(self::refusal("did not say what came of track id {$track}", $status, $answer)),
        };
    }

    /**
     * Money in: the amount Zibal says it took held to the one asked first — another is never verified as this payment —,
     * then confirmed by v1/verify: paid now (100) or before (201), with its bank reference. Anything else (202: not paid
     * after all) is asked again later. Verified, its amount named nowhere — neither here nor in the inquiry —, it is held
     * for support: Zibal keeps the money, and asking again would only say "verified before" until the shop gave up on it.
     *
     * @param array<string, mixed> $inquiry
     */
    private function verify(Payment $payment, string $merchant, int $track, int $rial, array $inquiry): OnlineVerdict
    {
        $said = GatewayHttp::whole($inquiry['amount'] ?? null);
        if ($said !== null && $said !== $rial) {
            throw new GatewayUnavailableException("Zibal says track id {$track} was paid {$said} Rial, not payment #{$payment->id}'s {$rial}: it was not verified", held: true, unverified: UnverifiedHold::Unknown);
        }

        [$status, $answer] = $this->call($merchant, self::VERIFY, ['trackId' => $track]);
        if (!in_array(self::number($answer['result'] ?? null), [self::DONE, self::VERIFIED_BEFORE], true)) {
            throw new GatewayUnavailableException(self::refusal("would not verify track id {$track} it said was paid", $status, $answer));
        }
        $paid = GatewayHttp::whole($answer['amount'] ?? null) ?? $said;
        if ($paid === null) {
            throw new GatewayUnavailableException("Zibal verified track id {$track} without saying for how much, in its verify or its inquiry: support checks payment #{$payment->id}'s amount in Zibal's panel (HTTP {$status})", held: true);
        }
        if ($paid !== $rial) {
            throw new GatewayUnavailableException("Zibal verified track id {$track} for {$paid} Rial, not payment #{$payment->id}'s {$rial}", held: true);
        }

        return OnlineVerdict::paid(self::reference($answer['refNumber'] ?? null) ?? self::reference($inquiry['refNumber'] ?? null) ?? (string) $track);
    }

    /**
     * The merchant a payment is asked with: the test account's for one opened on it (asked only while the method is on
     * it: check()); the gateway's own code for one opened with it — never the test account, which knows nothing of it.
     *
     * @throws GatewayUnavailableException one opened with the gateway's code, and the method keeps the test account's instead
     *                                     (given up on first, held: Services\OnlinePayments::close())
     */
    private function merchantOf(Payment $payment, mixed $opened): string
    {
        if (is_bool($opened) ? $opened : self::isTest($this->merchant, $this->testMode)) {
            return self::TEST_MERCHANT;
        }
        if ($this->merchant === self::TEST_MERCHANT) {
            throw new GatewayUnavailableException("Payment #{$payment->id} was opened with the Zibal gateway's own merchant code, and its method now keeps the test account's (zibal): it is not asked with that; enter the gateway's code again, then ask the gateway again («استعلام از درگاه»)");
        }

        return $this->merchant;
    }

    /**
     * Refuses to ask about a payment opened with another merchant code than the method keeps now (its code's fingerprint
     * kept at open(), Contracts\CredentialBound): Zibal would answer that code knows no such track id (203), which is no
     * word that it was not paid. One kept without a fingerprint, or with no key to make one, is asked as before.
     *
     * @throws GatewayUnavailableException the codes differ: never held by an ask — the old code put back settles it; given
     *                                     up on first, it is held (Services\OnlinePayments::close())
     */
    private function sameMerchant(Payment $payment): void
    {
        if (GatewayHttp::otherCredential($payment, $this->credentialPrint())) {
            throw new GatewayUnavailableException("Payment #{$payment->id} was opened with another Zibal merchant code than its method keeps now: it is not asked with this one, which Zibal would answer knows no such track id; put the old code back in the payment method to settle it, then ask the gateway again («استعلام از درگاه»)");
        }
    }

    /**
     * One call to Zibal with the merchant in its body: its HTTP status and its JSON object (empty for anything else).
     *
     * @param array<string, mixed> $body
     * @return array{int, array<string, mixed>}
     * @throws GatewayUnavailableException out of reach, or no merchant code to call with
     */
    private function call(string $merchant, string $path, array $body): array
    {
        if ($merchant === '') {
            throw new GatewayUnavailableException('The Zibal method has no merchant code (or it no longer decrypts): enter it again in the payment method');
        }

        return GatewayHttp::call($this->http, 'Zibal', 'POST', self::API . $path, ['json' => ['merchant' => $merchant] + $body]);
    }

    /** A code or status as Zibal writes it — a number, or its digits —; null for anything else. */
    private static function number(mixed $value): ?int
    {
        return match (true) {
            is_int($value) => $value,
            is_string($value) && preg_match('/^-?\d{1,6}$/D', $value) === 1 => (int) $value,
            default => null,
        };
    }

    /** A bank reference as Zibal writes one — a number, or a short run of letters and digits —; null for none. */
    private static function reference(mixed $value): ?string
    {
        return match (true) {
            is_int($value) && $value > 0 => (string) $value,
            is_string($value) && preg_match('/^[A-Za-z0-9]{1,64}$/D', $value) === 1 => $value,
            default => null,
        };
    }

    /**
     * A log line of what Zibal said: the HTTP status, its result (and a payment's status, when it gave one), its message
     * cut short, and what they mean for the merchant.
     *
     * @param array<string, mixed> $answer
     */
    private static function refusal(string $what, int $status, array $answer): string
    {
        $result = self::number($answer['result'] ?? null);
        $state = $result === self::DONE ? self::number($answer['status'] ?? null) : null;
        $said = GatewayHttp::said($answer['message'] ?? null);
        $meaning = match (true) {
            $state === -2 => ' — an error inside Zibal: it is asked again',
            $state !== null => ' — a status Zibal\'s table does not have',
            default => match ($result) {
                102 => ' — Zibal knows no such merchant: set the merchant code its panel shows in the payment method',
                103 => ' — the gateway is not active at Zibal, or its contract is not signed: see its panel or its support',
                104 => ' — the merchant code is not valid: set the one Zibal\'s panel shows in the payment method',
                105 => ' — less than Zibal takes in one payment (1,000 Rial: 100 Toman)',
                106 => ' — the shop\'s address (APP_URL) is not on the website registered for the gateway at Zibal',
                140 => ' — no callback address reached Zibal: the shop\'s address (APP_URL) may not be set',
                112 => ' — the wallet Zibal takes its fee from has too little in it',
                113 => ' — more than Zibal takes in one payment (4,000,000,000 Rial: 400,000,000 Toman), or than the gateway\'s own limit there',
                115 => ' — the gateway is held to server IPs at Zibal that are not this one: add this server\'s IP in Zibal\'s panel',
                117 => ' — the shop\'s callback address is longer than Zibal takes',
                202 => ' — Zibal says it was not paid, or failed',
                203 => ' — Zibal knows no such track id',
                default => '',
            },
        };

        return "Zibal {$what} (HTTP {$status}" . ($result === null ? '' : ", result {$result}") . ($state === null ? '' : ", status {$state}") . ')' . ($said === '' ? '' : ": {$said}") . $meaning;
    }
}
