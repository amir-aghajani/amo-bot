<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

use App\Modules\Payments\Drivers\GatewayHttp;
use App\Modules\Payments\Drivers\Stars\StarsGateway;
use App\Modules\Payments\Drivers\Stars\StarsLog;
use App\Modules\Payments\Drivers\Stars\StarsPayments;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\Update\PaymentHandler;
use App\Modules\Telegram\Update\Update;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * A payment in Telegram Stars: Telegram's question before it moves them (`pre_checkout_query`) is always answered, with a
 * yes or with words for the payer — silence would keep them waiting ten seconds and then fail —, and its word that they
 * moved (`successful_payment`) makes the shop look (StarsPayments). The chat is sent nothing here: the customer hears of
 * the order as of any other paid online, and the chat's step stays as it was.
 */
final class StarsHandler implements PaymentHandler
{
    /** What the payer reads when the shop cannot tell whether they may pay. */
    public const TROUBLE = 'فروشگاه الان نمی‌تواند این پرداخت را بپذیرد؛ کمی بعد دوباره امتحان کنید.';

    public function __construct(
        private readonly StarsPayments $payments,
        private readonly BotApi $api,
        private readonly StarsLog $log,
        private readonly LoggerInterface $logger,
    ) {}

    public function handle(Update $update): void
    {
        $question = $update->preCheckout();
        if ($question !== null) {
            $this->answer($question);

            return;
        }

        $paid = $update->successfulPayment() ?? [];
        $charge = StarsGateway::charge($paid['telegram_payment_charge_id'] ?? null);
        if ($charge !== null) {
            $this->payments->paid(self::text($paid['invoice_payload'] ?? null), $charge);
        }
    }

    /** @param array<string, mixed> $question */
    private function answer(array $question): void
    {
        $id = self::text($question['id'] ?? null);
        if ($id === '') {
            return;
        }
        $payload = self::text($question['invoice_payload'] ?? null);
        try {
            $refusal = $this->payments->refusal($payload, self::text($question['currency'] ?? null), GatewayHttp::whole($question['total_amount'] ?? null) ?? 0);
        } catch (\Throwable $e) {
            $this->logger->error('Whether a payment in Stars may be made could not be told: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
            $refusal = self::TROUBLE;
        }
        try {
            $this->api->answerPreCheckoutQuery($id, $refusal);
        } catch (TelegramApiException $e) {
            // Too late, or Telegram out of reach: most likely the payment was not made, and the payer may press again — at
            // once when Telegram certainly has no yes; one that may have arrived keeps its payer's turn.
            $this->log->write(LogLevel::WARNING, 'answer', 'Telegram did not take the answer to a payment\'s question: {message}', ['message' => $e->getMessage()]);
            if ($refusal === null && ($e->errorCode === 400 || $e->didNothing())) {
                $this->payments->giveBack($payload);
            }
        }
    }

    private static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : '';
    }
}
