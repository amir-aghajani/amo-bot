<?php

declare(strict_types=1);

namespace App\Modules\Providers\Exceptions;

use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Support\PanelSecrets;

/**
 * The panel could not be reached at all: `failure` says why (its name, the port, a timeout, its TLS certificate, its
 * proxy), so the admin knows what to fix; `detail` is what the transport said (cURL's message: the host and the port).
 * The transport's own exception is not kept with it: its message names the request's whole address, whose path may be
 * the panel's secret, and a logged exception prints the ones it was chained to — what the diagnosis needs is `failure`
 * and `detail`, scrubbed of any address (a proxy's, with its login, too).
 */
final class ConnectionException extends ProviderException
{
    public readonly string $detail;

    public function __construct(
        public readonly ConnectionFailure $failure,
        string $detail,
        /** What to do about it in the panel's own terms, for a cause only its connector knows; '' when there is none. */
        public readonly string $hint = '',
    ) {
        $this->detail = PanelSecrets::hide($detail);
        parent::__construct("The panel could not be reached ({$failure->value}): {$detail}");
    }

    /**
     * The same failure with its connector's remedy (`hint`) — Remnawave drops a request that came through no HTTPS proxy —,
     * as the transport threw it: before any afterWrite(), which a new one does not carry.
     */
    public function withHint(string $hint): self
    {
        $hinted = new self($this->failure, $this->detail, $hint);

        return $this->sentNoWrite() ? $hinted->beforeWrite() : $hinted;
    }

    /**
     * A Guzzle/cURL transport failure, classified — of a request sent through the panel's proxy when `$proxied` — and let
     * go of. A timeout while still connecting (a panel that is down) sent nothing: beforeWrite().
     */
    public static function fromTransport(\Throwable $e, bool $proxied = false): self
    {
        $failure = new self(ConnectionFailure::of($e->getMessage(), $proxied), self::tidy($e->getMessage()));

        return ConnectionFailure::connecting($e->getMessage()) ? $failure->beforeWrite() : $failure;
    }

    public function unavailable(): bool
    {
        return true;
    }

    /** A timeout once sent or a connection cut off, not one never made (ConnectionFailure::beforeRequest(), fromTransport()). */
    protected function leavesWriteOpen(): bool
    {
        return !$this->failure->beforeRequest();
    }

    /**
     * Guzzle's message without the link to cURL's manual and without the request's address — the one it ends with
     * ("… for https://host/path"), or any other, a proxy's (socks5h://user:password@host:port) too —: cURL names the
     * host and the port itself, never the path or a login.
     */
    private static function tidy(string $message): string
    {
        $message = preg_replace('~\s*\(see https?://curl\.[^)]*\)~', '', $message) ?? $message;
        $message = preg_replace('~\s+for https?://\S+\s*\z~', '', $message) ?? $message;
        $message = preg_replace('~\b[a-z][a-z0-9+.-]*://[^\s()<>"\']+~i', '[address]', $message) ?? $message;

        return trim($message);
    }
}
