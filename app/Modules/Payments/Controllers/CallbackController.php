<?php

declare(strict_types=1);

namespace App\Modules\Payments\Controllers;

use App\Core\Http\ApiController;
use App\Core\Http\Json;
use App\Core\Http\LongRunning;
use App\Core\Security\RateLimiter;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Services\Bots;
use App\Modules\Payments\Contracts\NamingReturn;
use App\Modules\Payments\Contracts\SingleUsePage;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\OnlineInvoices;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * GET or POST /payments/callback/{payment}/{secret} — an online gateway's word that something happened to a payment:
 * CubePay, AtlasPay and Aban call it from their servers (each only given an https address); Zarinpal, AqayePardakht,
 * Variza, Bluepal, Zibal, NextPay, BitPay.ir, Vandar and PayPing — and Aban, NOWPayments and Rikhtam (crypto), from
 * their pages, on an https shop — send the customer's browser back to it, paid or not (BitPay.ir's return names the
 * transaction the shop then asks about, Contracts\NamingReturn; Variza's word itself is its signed webhook, and
 * NOWPayments' signed notice says which of its payments to ask about, GatewayWebhookController's; Rikhtam's server
 * tells the shop at its own address, RikhtamWebhookController's). Rialit takes no address of the payment's and sends
 * nobody back: its webhook only names a payment for the shop to ask about (GatewayWebhookController), and the shop asks
 * by itself meanwhile (Tasks\OnlinePaymentsTask). What it says is never believed: with the payment's own secret in the
 * address (OnlineInvoices), it only makes the shop ask the gateway itself (OnlinePayments::check()), in the payment's
 * shop — CALLBACK_ASKS times a minute a payment at most, any call past that answered from the payment as it stands
 * (what a return names kept all the same: OnlinePayments::keepReturn()). A gateway is answered whether the payment is
 * paid now — a 503 while the gateway cannot be asked, so it calls again, but never for one held for support (it is not
 * asked again); a 404 for an address that names no payment —, a browser the same as a page (ReturnPage), with the way
 * back to the bot for a customer with a Telegram account — told to write to support whenever its gateway had nothing to
 * ask with, or what the return named was not kept (ReturnPage::UNNAMED), and that support checks one opened under a
 * credential its method no longer has (ReturnPage::MOVED: its gateway is not asked). A browser sent to it with `?go=1`
 * (OnlineRequest::viaShop()) while the payment's page takes money is shown the page that leads on to the gateway's own
 * (ReturnPage::go()), for a gateway that takes customers only from the shop's address — or, the page opening once and
 * replaced by the order's next checkout, a page saying so (ReturnPage::REPLACED).
 */
final class CallbackController extends ApiController
{
    /** Asks of a payment's gateway per ASK_WINDOW from its callback: a gateway or a browser calling more is answered as it stands. */
    public const CALLBACK_ASKS = 6;
    private const ASK_WINDOW = 60;

    /** Seconds the work may take once the gateway hung up: a delivery talks to a panel. */
    private const TIME_LIMIT = 120;

    /** What an address that names no payment gets. */
    public const UNKNOWN = 'این آدرس پرداختی را نشان نمی‌دهد.';

    public function __construct(
        private readonly OnlineInvoices $invoices,
        private readonly OnlinePayments $payments,
        private readonly GatewayRegistry $gateways,
        private readonly Bots $bots,
        private readonly RateLimiter $limiter,
        private readonly LoggerInterface $logger,
    ) {}

    /** @param array{payment: string, secret: string} $args */
    public function __invoke(Request $request, Response $response, array $args): Response
    {
        $browser = self::isBrowser($request);
        $id = (int) $args['payment'];
        $payment = $this->invoices->isCallbackSecret($id, $args['secret'])
            ? CurrentBot::everywhere(static fn(): ?Payment => Payment::query()->with('method')->find($id))
            : null;
        if ($payment === null) {
            return $browser ? ReturnPage::respond($response, ReturnPage::UNKNOWN, null, '', null, 404) : Json::error($response, self::UNKNOWN, 404);
        }

        LongRunning::keepGoing(self::TIME_LIMIT);

        $viaShop = $browser && ($request->getQueryParams()[OnlineRequest::VIA_SHOP] ?? null) === '1';
        $onward = $viaShop ? $this->gatewayPage($payment) : null;

        return CurrentBot::run($payment->shop(), function () use ($payment, $request, $response, $browser, $viaShop, $onward): Response {
            if ($onward !== null) {
                return ReturnPage::go($response, $payment, $this->bots->name($payment->shop()), $onward);
            }
            // An old «پرداخت» link to a page that opens once, replaced since: nothing to lead on to — the bank's own return
            // (no `go`) still asks and settles.
            if ($viaShop && $payment->status === PaymentStatus::Failed && $payment->note === PaymentService::NOTE_REPLACED) {
                return $this->page($response, $payment, ReturnPage::REPLACED);
            }
            $word = $this->named($payment, $request);
            if ($this->limiter->attempt([['online-callback|' . $payment->id, self::CALLBACK_ASKS, self::ASK_WINDOW]]) > 0) {
                // The asking throttled, never what the return names: it is its only copy (BitPay.ir's transaction id).
                $kept = $word === null || $this->payments->keepReturn($payment, $word);
                if (!$browser) {
                    return $this->json($response, ['paid' => $payment->status->isSettled()]);
                }

                return $this->page($response, $payment, $kept ? $this->stored($payment) : ReturnPage::UNNAMED);
            }

            try {
                // What the return names kept on the payment first, so the shop's later asks have it too.
                [$state, $asked] = $word === null ? $this->payments->checkAsked($payment) : [$this->payments->heardReturn($payment, $word), true];
            } catch (GatewayUnavailableException $e) {
                if ($e->held) {
                    // Support's now: its gateway is told nothing will come of calling again, the customer to wait for support.
                    return $browser ? $this->page($response, $payment, ReturnPage::HELD) : $this->json($response, ['paid' => false]);
                }
                $this->logger->warning('Payment {id}\'s callback came, but its gateway could not be asked: {detail}', ['id' => $payment->id, 'detail' => $e->detail]);
                if (!$browser) {
                    return Json::error($response, $e->getMessage(), 503);
                }

                return $this->page($response, $payment, match (true) {
                    // What it named not kept either: nothing will ask about it again — support checks.
                    $e->lost => ReturnPage::UNNAMED,
                    // Not asked under its method's other credential: held for support when its asks end — support checks.
                    $this->gateways->credentialMoved($payment) => ReturnPage::MOVED,
                    default => ReturnPage::UNANSWERED,
                }, 503);
            }

            if (!$browser) {
                return $this->json($response, ['paid' => $state === OnlineState::Paid]);
            }

            return $this->page($response, $payment, match (true) {
                $state === OnlineState::Paid && $payment->wentToWallet() => ReturnPage::WALLET,
                // Its gateway had nothing to ask with — no return named anything on it (OnlineVerdict::$unasked) —, its
                // page open or closed: nothing will tell the shop of a payment made, support checks.
                $state !== OnlineState::Paid && !$asked => ReturnPage::UNNAMED,
                default => $state->value,
            });
        });
    }

    /**
     * The word this return names for the payment, for a gateway whose question needs it (Contracts\NamingReturn;
     * OnlinePayments::heardReturn() keeps it, each one apart): null for none, or another gateway's payment.
     *
     * @return array<string, string>|null
     */
    private function named(Payment $payment, Request $request): ?array
    {
        $gateway = $this->gateways->find($payment->method->driver) === null ? null : $this->gateways->forPayment($payment);
        if (!$gateway instanceof NamingReturn) {
            return null;
        }
        $form = $request->getParsedBody();

        return $gateway->named($payment, $request->getQueryParams() + (is_array($form) ? $form : []));
    }

    /**
     * The return page about the payment's order, under its shop's name, with «بازگشت به ربات» for a customer with a
     * Telegram account when the bot has a username.
     */
    private function page(Response $response, Payment $payment, string $found, int $status = 200): Response
    {
        $username = $this->bots->username($payment->shop());

        return ReturnPage::respond($response, $found, $payment, $this->bots->name($payment->shop()), $username === '' ? null : 'https://t.me/' . $username, $status);
    }

    /**
     * What the payment came to as the shop last heard, for a call past CALLBACK_ASKS: ReturnPage's word for it — UNNAMED
     * for one its gateway would not be asked about either (OnlinePayments::unaskedNow()), MOVED for one opened under a
     * credential its method no longer has (GatewayRegistry::credentialMoved()).
     */
    private function stored(Payment $payment): string
    {
        return match (true) {
            OnlinePayments::isHeld($payment) => ReturnPage::HELD,
            $payment->wentToWallet() => ReturnPage::WALLET,
            $payment->status->isSettled() => OnlineState::Paid->value,
            $this->payments->unaskedNow($payment) => ReturnPage::UNNAMED,
            $this->gateways->credentialMoved($payment) => ReturnPage::MOVED,
            in_array($payment->status, [PaymentStatus::Failed, PaymentStatus::Cancelled], true) => OnlineState::Closed->value,
            default => OnlineState::Waiting->value,
        };
    }

    /**
     * The gateway's own page the shop leads its customer on to — kept by a gateway that takes them only from the shop's
     * address (OnlineRequest::viaShop()) — while the payment's page takes money; null otherwise (then the address shows
     * what came of it), and for a payment whose gateway's driver is no longer installed: nothing could ask that gateway
     * what came of it, so no customer is led on to pay there. A gateway whose page opens once (Contracts\SingleUsePage) has
     * the payment marked `led` as it is served — one write to its invoice's key alone, while it is pending —, so the
     * order's next payment opens a new page (PaymentService::openOnline(), which closes this one NOTE_REPLACED).
     */
    private function gatewayPage(Payment $payment): ?string
    {
        $page = $payment->invoice['page'] ?? null;
        if (!$payment->hasOpenPage() || OnlinePayments::isHeld($payment) || !is_string($page) || !str_starts_with($page, 'https://')
            || $this->gateways->find($payment->method->driver) === null) {
            return null;
        }
        if ($this->gateways->forPayment($payment) instanceof SingleUsePage) {
            // Never the whole invoice written over: a hold or a mark another call writes at this moment stays.
            CurrentBot::everywhere(static fn(): int => Payment::query()->whereKey($payment->id)
                ->where('status', PaymentStatus::Pending->value)
                ->whereNull('invoice->led')
                ->toBase()
                ->update(['invoice->led' => true]));
        }

        return $page;
    }

    /**
     * A customer's browser sent back by the gateway — a page it asks for, by a link or by a form the bank's page posts
     * (as many do) —, not the gateway's own server calling.
     */
    private static function isBrowser(Request $request): bool
    {
        return str_contains($request->getHeaderLine('Accept'), 'text/html');
    }
}
