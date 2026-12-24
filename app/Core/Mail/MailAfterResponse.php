<?php

declare(strict_types=1);

namespace App\Core\Mail;

use App\Core\Http\AfterResponse;
use App\Core\Http\AfterResponseJob;
use App\Support\Email;
use Psr\Log\LoggerInterface;

/**
 * An email sent once the request's answer is out (AfterResponse), where PHP closes a request early: how long the mail
 * server takes then shows in no answer's time — so the answer cannot tell whether one was sent at all (a forgotten
 * password's, EmailSignIn::forgot()). Elsewhere it goes at once, as any other.
 */
final class MailAfterResponse implements AfterResponseJob
{
    /** @var list<array{MailMessage, \Closure(): void}> */
    private array $pending = [];

    public function __construct(
        private readonly Mailer $mailer,
        private readonly AfterResponse $after,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Send `$message` after the answer where the request closes early (AfterResponse::closesEarly()), `$notSent` run if
     * it does not go then (Mailer logs why); at once elsewhere, its failure thrown.
     *
     * @param \Closure(): void $notSent
     * @throws MailFailedException sent at once, and not taken
     */
    public function send(MailMessage $message, \Closure $notSent): void
    {
        if (!$this->after->closesEarly()) {
            $this->mailer->send($message);

            return;
        }
        $this->pending[] = [$message, $notSent];
        $this->after->defer(self::class);
    }

    /** Each email queued in this request sent; one that fails — or whose `$notSent` fails in turn — stops no other. */
    public function afterResponse(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as [$message, $notSent]) {
            try {
                $this->mailer->send($message);
            } catch (\Throwable $e) {
                if (!$e instanceof MailFailedException) {
                    $this->logger->error('An email to {to} sent after the answer failed: {message}', ['to' => Email::masked($message->to), 'message' => $e->getMessage(), 'exception' => $e]);
                }
                try {
                    $notSent();
                } catch (\Throwable $failed) {
                    $this->logger->error('What an email to {to} not sent gives back failed: {message}', ['to' => Email::masked($message->to), 'message' => $failed->getMessage(), 'exception' => $failed]);
                }
            }
        }
    }
}
