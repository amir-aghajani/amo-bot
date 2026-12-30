<?php

declare(strict_types=1);

namespace App\Modules\Payments\Controllers;

use App\Core\Http\ApiController;
use App\Core\Http\Json;
use App\Core\Http\LongRunning;
use App\Core\Security\RateLimiter;
use App\Core\Security\ThrottleUnavailableException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Services\Bots;
use App\Modules\Payments\Contracts\NamingReturn;
use App\Modules\Payments\Contracts\SingleUsePage;
use App\Modules\Payments\DTO\CoinTransfer;
use App\Modules\Payments\DTO\OnlineRequest;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\CoinTransfers;
use App\Modules\Payments\Services\OnlineInvoices;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * GET or POST /payments/callback/{payment}/{secret} — an online gateway calling about a payment, or sending its customer's
 * browser back. Nothing it says is believed: with the payment's own secret in the address (OnlineInvoices) it only makes
 * the shop ask the gateway (OnlinePayments), CALLBACK_ASKS times a minute at most, and past that answers from the payment
 * as it stands — what a return names is kept all the same (Contracts\NamingReturn). A gateway hears whether it is paid (a
 * 503 to call again), a browser gets a ReturnPage — or, with `?go=1`, the page leading on to the gateway's own, or the one
 * a payment made straight on a blockchain is paid from.
 */
final class CallbackController extends ApiController
{
    /** Asks of a payment's gateway per ASK_WINDOW from its callback: a gateway or a browser calling more is answered as it stands. */
    public const CALLBACK_ASKS = 6;
    private const ASK_WINDOW = 60;

    /** Seconds the work may take once the gateway hung up: a delivery talks to a panel. */
    private const TIME_LIMIT = 120;

    /** What an address that names no payment gets. */
    public const UNKNOWN = 'پرداختی با این آدرس پیدا نشد.';

    public function __construct(
        private readonly OnlineInvoices $invoices,
        private readonly OnlinePayments $payments,
        private readonly GatewayRegistry $gateways,
        private readonly CoinTransfers $coins,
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
                $sum = $this->gateways->forPayment($payment)->initiate($payment)->link->amount ?? $payment->amount;

                return ReturnPage::go($response, $payment, $this->bots->name($payment->shop()), $onward, $sum, $this->gateways->namedByReturn($payment->method->driver));
            }
            // Its page not led on to for another of the order's, held for support or with money in (gatewayPage()): what
            // became of that one.
            $awaited = $viaShop && $payment->hasOpenPage() && !OnlinePayments::isHeld($payment) ? $this->payments->awaitedBeside($payment) : null;
            if ($awaited !== null) {
                return $this->page($response, $awaited, $this->stored($awaited));
            }
            $coin = $viaShop ? $this->coinToSend($payment) : null;
            if ($coin !== null) {
                return ReturnPage::coin($response, $payment, $coin, $this->bots->name($payment->shop()), $this->botAddress($payment), $this->invoices->callbackUrl($payment), $this->coins->takesHash($payment), OnlinePayments::sendsWhole($payment));
            }
            // An old «پرداخت» link to a page that opens once, replaced since: nothing to lead on to — the bank's own return
            // (no `go`) still asks and settles. Never once money is in on it: that invites its customer to pay again.
            if ($viaShop && $payment->status === PaymentStatus::Failed && $payment->note === PaymentService::NOTE_REPLACED && !OnlinePayments::hasMoneyIn($payment)) {
                return $this->page($response, $payment, ReturnPage::REPLACED);
            }
            $word = $this->named($payment, $request);
            if (!$this->mayAsk($payment)) {
                // The asking throttled, never what the return names: it is its only copy (BitPay.ir's transaction id).
                $kept = $word === null || $this->payments->keepReturn($payment, $word);
                if (!$browser) {
                    return $this->json($response, ['paid' => $payment->status->isSettled()]);
                }

                return $this->page($response, $payment, $kept ? $this->stored($payment) : ReturnPage::UNNAMED);
            }

            try {
                // What the return names kept on the payment first, so the shop's later asks have it too. A gateway's server
                // that calls is not the customer, a word named or not: what its call brings is told to them.
                [$state, $asked] = match (true) {
                    $word !== null => [$this->payments->heardReturn($payment, $word, there: $browser), true],
                    $browser => $this->payments->checkAsked($payment),
                    default => [$this->payments->check($payment), true],
                };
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
                    // Less than the sum came before: whether the whole has since, its network does not say now.
                    OnlinePayments::sendsWhole($payment) => ReturnPage::MONEY_SHORT_UNREAD,
                    // Its money is there, as this ask or an earlier one said.
                    OnlinePayments::hasMoneyIn($payment) => ReturnPage::MONEY_IN,
                    default => ReturnPage::UNANSWERED,
                }, 503);
            }

            if (!$browser) {
                return $this->json($response, ['paid' => $state === OnlineState::Paid]);
            }

            return $this->page($response, $payment, match (true) {
                // Read again: the delivery may have landed the order's money in the wallet through another instance
                // (a renewal whose renewals ahead its customer was not shown, OrderService::notRenewed()).
                $state === OnlineState::Paid && $payment->refresh()->wentToWallet() => ReturnPage::WALLET,
                // Its gateway had nothing to ask with — no return named anything on it (OnlineVerdict::$unasked) —, its
                // page open or closed: nothing will tell the shop of a payment made, support checks.
                $state !== OnlineState::Paid && !$asked => ReturnPage::UNNAMED,
                $state === OnlineState::Waiting && OnlinePayments::hasMoneyIn($payment) => ReturnPage::MONEY_IN,
                default => $state->value,
            });
        });
    }

    /**
     * Whether this call may ask the payment's gateway: CALLBACK_ASKS a minute. Never while the throttle cannot count —
     * logged; the call is then answered as one past them, so what its return names is still kept, and the shop asks by
     * itself (Tasks\OnlinePaymentsTask).
     */
    private function mayAsk(Payment $payment): bool
    {
        try {
            return $this->limiter->attempt([['online-callback|' . $payment->id, self::CALLBACK_ASKS, self::ASK_WINDOW]]) === 0;
        } catch (ThrottleUnavailableException $e) {
            $this->logger->error('Payment {id}\'s callback came, but its gateway was not asked: {message}', ['id' => $payment->id, 'message' => $e->getMessage()]);

            return false;
        }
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
     * Telegram account when the bot has a username — and, for a payment made straight on a blockchain, in words of its own,
     * with the way back to the page it is paid from while nothing was found.
     */
    private function page(Response $response, Payment $payment, string $found, int $status = 200): Response
    {
        if ($found === ReturnPage::MONEY_IN && OnlinePayments::cameShort($payment)) {
            $found = ReturnPage::MONEY_SHORT;
        }

        return ReturnPage::respond(
            $response,
            $found,
            $payment,
            $this->bots->name($payment->shop()),
            $this->botAddress($payment),
            $status,
            coinPage: $this->coinToSend($payment) === null ? null : $payment->link,
            onChain: $this->coins->of($payment) !== null,
            byHash: $this->coins->takesHash($payment),
            rest: $this->payments->takesRest($payment),
            return: $this->gateways->namedByReturn($payment->method->driver) && OnlinePayments::named($payment) === [],
        );
    }

    /** The t.me address of the bot of the payment's shop; null while it has no username. */
    private function botAddress(Payment $payment): ?string
    {
        $username = $this->bots->username($payment->shop());

        return $username === '' ? null : 'https://t.me/' . $username;
    }

    /**
     * What the payment came to as the shop last heard, for a call past CALLBACK_ASKS: ReturnPage's word for it — UNNAMED
     * for one its gateway would not be asked about either (OnlinePayments::unaskedNow()), MOVED for one opened under a
     * credential its method no longer has (GatewayRegistry::credentialMoved()), MONEY_IN for one with money in, its page
     * open or closed.
     */
    private function stored(Payment $payment): string
    {
        return match (true) {
            OnlinePayments::isHeld($payment) => ReturnPage::HELD,
            $payment->wentToWallet() => ReturnPage::WALLET,
            $payment->status->isSettled() => OnlineState::Paid->value,
            $this->payments->unaskedNow($payment) => ReturnPage::UNNAMED,
            $this->gateways->credentialMoved($payment) => ReturnPage::MOVED,
            OnlinePayments::hasMoneyIn($payment) => ReturnPage::MONEY_IN,
            in_array($payment->status, [PaymentStatus::Failed, PaymentStatus::Cancelled], true) => OnlineState::Closed->value,
            default => OnlineState::Waiting->value,
        };
    }

    /**
     * What the customer of a payment made straight on a blockchain is to send (ReturnPage::coin()), while its page takes
     * money and nothing came of it — or a transfer of less, the whole sum to be sent anew (OnlinePayments::sendsWhole()):
     * null once its transfer was found, though not final yet — it must not be sent twice —, for one held for support, while
     * its order waits for another of its payments (OnlinePayments::awaitedBeside()), and for any other payment.
     */
    private function coinToSend(Payment $payment): ?CoinTransfer
    {
        $coin = $payment->hasOpenPage() && !OnlinePayments::isHeld($payment) && (!OnlinePayments::hasMoneyIn($payment) || OnlinePayments::sendsWhole($payment))
            ? $this->coins->of($payment)
            : null;

        return $coin === null || $this->payments->awaitedBeside($payment) !== null ? null : $coin;
    }

    /**
     * The gateway's own page the shop leads its customer on to — kept by a gateway that takes them only from the shop's
     * address (OnlineRequest::viaShop()) — while the payment's page takes money; null otherwise (then the address shows
     * what came of it), for a payment whose gateway's driver is no longer installed, and for one opened under another
     * credential or in another mode than its method has now (GatewayRegistry::offersAgain(), as the website hides it):
     * nothing could ask that gateway what came of it, so no customer is led on to pay there. A gateway whose page opens once (Contracts\SingleUsePage) has
     * the payment marked `led` as it is served — one write to its invoice's key alone, while it is pending —, so the
     * order's next payment opens a new page (PaymentService::openOnline(), which closes this one NOTE_REPLACED). Once money
     * is in on such a page, or the order waits for another of its payments — held for support, or with money in on a page
     * this one took the place of (OnlinePayments::awaitedBeside()) —, nothing more is to be paid: nobody is led on.
     */
    private function gatewayPage(Payment $payment): ?string
    {
        $page = $payment->invoice['page'] ?? null;
        if (!$payment->hasOpenPage() || OnlinePayments::isHeld($payment) || !is_string($page) || !str_starts_with($page, 'https://')
            || $this->gateways->find($payment->method->driver) === null || !$this->gateways->offersAgain($payment)) {
            return null;
        }
        if ($this->gateways->forPayment($payment) instanceof SingleUsePage) {
            if (OnlinePayments::hasMoneyIn($payment) || CurrentBot::run($payment->shop(), fn(): bool => $this->payments->awaitedBeside($payment) !== null)) {
                return null;
            }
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
