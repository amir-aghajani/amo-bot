<?php

declare(strict_types=1);

namespace App\Modules\Providers\Support;

use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ProviderException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * An admin's username and password traded for a token the calls then carry (Marzban, PasarGuard, Guard, Zagros,
 * Marzneshin; for VPN-UI the session cookie its sign-in sets): signed in for once, kept for the client's life and — for a
 * saved server, with the panels' store (PanelTokens) — across requests, dropped when the panel refuses it (expired, the
 * password changed, the admin removed) and signed in for once more. How the token is asked for and sent is the client's;
 * none of it reaches a message or the log.
 */
final class PanelSignIn
{
    /** What the last sign-in gave, while the panel takes it. */
    private ?string $token = null;

    /** @param \Closure(): string $trade The sign-in itself: the username and password traded for the token; it throws a ProviderException when refused */
    public function __construct(
        /** The panel's name, for the log. */
        private readonly string $panel,
        private readonly LoggerInterface $logger,
        private readonly PanelConnection $connection,
        private readonly PanelCredentials $credentials,
        private readonly \Closure $trade,
        /** Where the token outlives the client, for the saved server `$server`; null: for its life alone. */
        private readonly ?PanelTokens $tokens = null,
        private readonly ?int $server = null,
        /** What tells this panel's kept sign-ins from another's (PanelTokens::issuedFor()). */
        private readonly ?string $kind = null,
    ) {}

    /**
     * The answer to `$send`, a call sent with the token it is handed: the kept one, else a fresh one; a kept one the panel
     * refuses (401) is dropped and the call sent once more with a fresh one. A fresh token refused too is the end of it.
     * Only a token this client sent is dropped: one another request kept meanwhile stays.
     *
     * @param \Closure(string): ResponseInterface $send
     * @throws ProviderException
     */
    public function send(\Closure $send): ResponseInterface
    {
        $kept = $this->token ??= $this->kept();
        $sent = $kept ?? $this->fresh();
        $response = $send($sent);
        if ($response->getStatusCode() === 401 && $kept !== null) {
            $this->logger->info('{panel} at {host} refused the kept sign-in; signing in again', ['panel' => $this->panel, 'host' => parse_url($this->connection->baseUrl, PHP_URL_HOST)]);
            $this->drop($kept);
            $sent = $this->fresh();
            $response = $send($sent);
        }
        if ($response->getStatusCode() === 401) {
            $this->drop($sent);

            throw AuthenticationException::sessionRejected(401);
        }

        return $response;
    }

    /**
     * A token signed in for now, and kept. The sign-in is never the write a call is for, which waits for it — or was
     * refused with the token before —: any failure of it, a timeout too, left none (beforeWrite()).
     *
     * @throws ProviderException
     */
    private function fresh(): string
    {
        if (!$this->credentials->canLogin()) {
            throw AuthenticationException::missingCredentials();
        }
        $token = ProviderException::readBefore($this->trade);
        $issuedFor = $this->issuedFor();
        if ($issuedFor !== null) {
            $this->tokens?->keep($issuedFor, $token);
        }

        return $this->token = $token;
    }

    /** The token kept across requests for this server and these credentials, if any. */
    private function kept(): ?string
    {
        $issuedFor = $this->issuedFor();

        return $issuedFor !== null ? $this->tokens?->find($issuedFor) : null;
    }

    /** `$token`, which the panel refused, forgotten — by the client, and across requests while it is still the one kept there. */
    private function drop(#[\SensitiveParameter] string $token): void
    {
        $this->token = null;
        $issuedFor = $this->issuedFor();
        if ($issuedFor !== null) {
            $this->tokens?->forget($issuedFor, $token);
        }
    }

    /** What the token is issued for; null without a store, a saved server or a login: nothing is kept across requests then. */
    private function issuedFor(): ?string
    {
        return $this->tokens !== null && $this->server !== null && $this->credentials->canLogin()
            ? PanelTokens::issuedFor($this->server, $this->connection, $this->credentials, $this->kind)
            : null;
    }
}
