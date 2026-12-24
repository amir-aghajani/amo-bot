<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Api;

/**
 * Telegram refused a Bot API call, or could not be reached (error code 0): its description, its parameters
 * (`retry_after`), and what kind of refusal it is (refusal(), is()).
 */
final class TelegramApiException extends \RuntimeException
{
    private ?Refusal $refusal = null;

    /**
     * @param array<string, mixed> $parameters The "parameters" object Telegram may attach (e.g. retry_after).
     * @param bool $undone With no error code: the call certainly did nothing — it never reached the Bot API, or its server failed
     */
    public function __construct(
        string $message,
        public readonly int $errorCode = 0,
        public readonly array $parameters = [],
        ?\Throwable $previous = null,
        private readonly bool $undone = false,
    ) {
        parent::__construct($message, $errorCode, $previous);
    }

    public function refusal(): Refusal
    {
        return $this->refusal ??= Refusal::of($this->errorCode, $this->getMessage());
    }

    /** Whether the refusal is one of these. */
    public function is(Refusal ...$refusals): bool
    {
        return in_array($this->refusal(), $refusals, true);
    }

    /**
     * Whether a call whoever it was for would have failed so, and certainly did nothing: the connection was never made,
     * Telegram's servers failed (5xx), it asked for patience, or it refused the token. The same message may be sent again.
     * Not a call that timed out or was cut off once on its way, nor a gateway's 504: it may have been carried out.
     */
    public function didNothing(): bool
    {
        return $this->undone || $this->is(Refusal::FloodWait, Refusal::TokenRejected) || self::serverFailed($this->errorCode);
    }

    /** Whether an HTTP status or an error code says the server failed the call rather than gave up waiting for its answer. */
    public static function serverFailed(int $code): bool
    {
        return $code >= 500 && $code !== 504;
    }

    /** The seconds a flood limit asks to wait, when Telegram said. */
    public function retryAfter(): ?int
    {
        return isset($this->parameters['retry_after']) ? (int) $this->parameters['retry_after'] : null;
    }
}
