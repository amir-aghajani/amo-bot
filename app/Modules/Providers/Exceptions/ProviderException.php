<?php

declare(strict_types=1);

namespace App\Modules\Providers\Exceptions;

use App\Modules\Providers\Support\PanelSecrets;

/**
 * Anything that goes wrong talking to a panel. Its message is for the log: it may quote the panel and its host, never
 * the panel's address (whose path can be a secret) nor a credential — one the panel wrote back at the shop is masked as
 * the failure is made, here and in each kind that keeps the panel's words (PanelSecrets::hide()). What a person reads is
 * ProviderErrorPresenter's.
 */
class ProviderException extends \RuntimeException
{
    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct(PanelSecrets::hide($message), $code, $previous);
    }

    /** The last mark put on this failure: true by afterWrite(), false by beforeWrite(), null for none. */
    private ?bool $written = null;

    /** Set by inPart(), taken back by beforeWrite(). */
    private bool $inPart = false;

    /** Set by quiet(). */
    private bool $quiet = false;

    /** Set by maybeLeft(). */
    private ?string $leftClient = null;
    private bool $leftRetried = false;

    /**
     * The panel may have the client `$name`, and could not be asked or did not take it back: nobody keeps it, so the owner
     * is told to look for it there (ProviderErrorPresenter::explain()) — or, `$retried`, that its order's next try will.
     */
    public function maybeLeft(string $name, bool $retried = false): static
    {
        $this->leftClient = $name;
        $this->leftRetried = $retried;

        return $this;
    }

    /** Whether the next try of the order it was made for looks for the client and delivers it (maybeLeft()). */
    public function leftRetried(): bool
    {
        return $this->leftRetried;
    }

    /** The client the panel may be left with (maybeLeft()); null for none. */
    public function leftClient(): ?string
    {
        return $this->leftClient;
    }

    /**
     * This failure says nothing of the panel's health either way — a customer's link claim the token's calls a minute
     * refused —: ServerHealth records neither the server down nor back up for it.
     */
    public function quiet(): static
    {
        $this->quiet = true;

        return $this;
    }

    public function saysNothing(): bool
    {
        return $this->quiet;
    }

    /**
     * This failure came once the panel had taken the write it followed — the read of what the write left failed —: what
     * a connector throws then, so a caller asks the panel how it stands (mayHaveBeenDone()) rather than taking the write
     * for one not made, and leaving it unrecorded or making it again. Of this mark and beforeWrite(), the last put on a
     * failure is the one that counts: whoever marks it last knows more of the change it was part of.
     */
    public function afterWrite(): static
    {
        $this->written = true;

        return $this;
    }

    /**
     * This failure left no write on the panel — it came before the write it was for was sent (a read the connector makes
     * first, a sign-in), or the connector took the write back —: a timeout or a proxy's 5xx page then says nothing was
     * made (mayHaveBeenDone() false), so a caller looks for none.
     */
    public function beforeWrite(): static
    {
        $this->written = false;
        $this->inPart = false;

        return $this;
    }

    /**
     * afterWrite() for a change that takes several writes (NX-Panel's new link: its id, then its credentials), when only
     * some of them may be there: what the panel shows of one is then no word on the others.
     */
    public function inPart(): static
    {
        $this->inPart = true;

        return $this->afterWrite();
    }

    /** Whether the change may be on the panel in part (inPart()): a new link found there does not make it done. */
    public function maybeInPart(): bool
    {
        return $this->inPart;
    }

    /**
     * What `$read` answers — a read a connector makes before the write it is for: the client to change, the panel's
     * inbounds —, a failure of it marked beforeWrite(): a timeout there sent no write, so a caller neither looks for one
     * nor counts it as maybe given.
     *
     * @template T
     * @param \Closure(): T $read
     * @return T
     * @throws self
     */
    public static function readBefore(\Closure $read): mixed
    {
        try {
            return $read();
        } catch (ProviderException $e) {
            throw $e->beforeWrite();
        }
    }

    /**
     * What `$rest` answers — the part of a change that follows a write the panel took: the read of what the write left,
     * a second write —, a failure of it marked afterWrite(): the first write stands, so a caller asks the panel how it
     * stands and never takes the change for one not made.
     *
     * @template T
     * @param \Closure(): T $rest
     * @return T
     * @throws self
     */
    public static function afterwards(\Closure $rest): mixed
    {
        try {
            return $rest();
        } catch (ProviderException $e) {
            throw $e->afterWrite();
        }
    }

    /** Whether beforeWrite() marked this failure last: no write of the call it was for is on the panel. */
    protected function sentNoWrite(): bool
    {
        return $this->written === false;
    }

    /**
     * Whether the panel could not be worked with at all — out of reach, refusing the shop's credentials, not answering as
     * its API — rather than answering about the one thing asked. Such a failure is recorded on the server, which then
     * backs off a while (Server::isBackingOff()).
     */
    public function unavailable(): bool
    {
        return false;
    }

    /**
     * Whether a write that failed so may have been done on the panel all the same, no answer having come: the connection
     * timed out or was cut once the request was on its way (ConnectionException), something in front of the panel
     * answered for it with an HTTP 5xx page (UnexpectedResponseException) — a proxy that gave up waiting, the panel maybe
     * still at it —, or the panel failed at it with a 5xx of its own (PanelApiException::$write); or any failure of the
     * read after a write the panel took (afterWrite()). Otherwise never a refusal in the panel's own words, nor a
     * connection never made, nor a failure that left no write (beforeWrite()): such a write did not happen. A caller
     * asks the panel before doing it again, or counts it as not to be done twice.
     */
    final public function mayHaveBeenDone(): bool
    {
        return $this->written ?? $this->leavesWriteOpen();
    }

    /** What the failure says by itself, neither mark on it, of whether a write it answered may have been done. */
    protected function leavesWriteOpen(): bool
    {
        return false;
    }
}
