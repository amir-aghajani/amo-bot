<?php

declare(strict_types=1);

namespace App\Core\Mail;

use App\Core\Http\AnswerCap;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Email through Resend's API: each message posted as JSON with the API key as a bearer, through the shop's one outgoing
 * client, no redirect followed. A refusal carries Resend's own words and status, never the key.
 */
final class ResendTransport extends AbstractTransport
{
    public const ENDPOINT = 'https://api.resend.com/emails';

    /** How long Resend may take: a customer waits for their code's email (the SMTP driver's too). */
    private const TIMEOUT_SECONDS = 15;

    /** The most of Resend's own words a refusal carries. */
    private const REASON_MAX = 300;

    /** The most of an answer read, bytes: Resend's is an id, or a refusal's words. */
    private const ANSWER_MOST = 64 * 1024;

    public function __construct(
        private readonly ClientInterface $http,
        #[\SensitiveParameter]
        private readonly string $key,
    ) {
        parent::__construct();
    }

    public function __toString(): string
    {
        return 'resend+api://api.resend.com';
    }

    /** @throws TransportException when Resend could not be asked, or refused the email */
    protected function doSend(SentMessage $message): void
    {
        $email = $message->getOriginalMessage();
        if (!$email instanceof Email) {
            throw new TransportException('Resend sends whole emails only.');
        }

        try {
            $response = $this->http->request('POST', self::ENDPOINT, [
                'headers' => ['Authorization' => 'Bearer ' . $this->key, 'Accept' => 'application/json'],
                // The key goes to Resend's endpoint and nowhere else: an answer that sends it on is no answer.
                'allow_redirects' => false,
                // A refusal is read here, in Resend's words, whatever the client does with one by default.
                'http_errors' => false,
                'timeout' => self::TIMEOUT_SECONDS,
                'json' => self::payload($email),
            ] + AnswerCap::options(self::ANSWER_MOST, $stopped));
        } catch (GuzzleException $e) {
            throw new TransportException('Resend could not be reached: ' . $e->getMessage(), 0, $e);
        }

        $status = $response->getStatusCode();
        // One past the cap is not read: its status alone says whether the email was taken.
        $answer = AnswerCap::past($response, self::ANSWER_MOST) ? null : json_decode((string) $response->getBody(), true);
        if ($status < 200 || $status >= 300) {
            $said = is_array($answer) && is_string($answer['message'] ?? null) ? mb_substr($answer['message'], 0, self::REASON_MAX) : 'no reason given';

            throw new TransportException("Resend refused the email ({$status}): {$said}");
        }
        if (is_array($answer) && is_string($answer['id'] ?? null) && $answer['id'] !== '') {
            $message->setMessageId($answer['id']);
        }
    }

    /**
     * The email in Resend's JSON shape.
     *
     * @return array<string, string|list<string>>
     */
    private static function payload(Email $email): array
    {
        $html = $email->getHtmlBody();
        $text = $email->getTextBody();

        return array_filter([
            'from' => self::address($email->getFrom()[0] ?? throw new TransportException('An email to send needs its sender.')),
            'to' => array_map(self::address(...), $email->getTo()),
            'subject' => (string) $email->getSubject(),
            'html' => is_string($html) ? $html : '',
            'text' => is_string($text) ? $text : '',
        ], static fn(string|array $value): bool => $value !== '' && $value !== []);
    }

    /** An address as Resend reads one: bare, or `"Name" <address>` — the name quoted, as written, not MIME-encoded. */
    private static function address(Address $address): string
    {
        $name = $address->getName();

        return $name === '' ? $address->getAddress() : sprintf('"%s" <%s>', addcslashes($name, '"\\'), $address->getAddress());
    }
}
