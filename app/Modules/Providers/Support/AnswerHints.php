<?php

declare(strict_types=1);

namespace App\Modules\Providers\Support;

/**
 * A connector's guesses at why something other than its panel's API answered, in Persian and in that panel's terms —
 * what PanelHttp puts on the failure (UnexpectedResponseException::$hint) as it reads an answer.
 */
final class AnswerHints
{
    /** @param array<int, string> $byStatus A status that says more on this panel (a portal's 401, a proxy's 502), over the rest */
    public function __construct(
        /** A redirect: https for http, another address. */
        public readonly string $redirect,
        /** A 404 that is not the API's: the address, or a panel too old. */
        public readonly string $unknownRoute,
        /** A page that came back as a success: another page of the panel's, another site. */
        public readonly string $notApi,
        /** Any other 4xx that is not the API's, where the panel's host answers a wrong path with one. */
        public readonly string $refused = '',
        public readonly array $byStatus = [],
    ) {}

    /** The guess for an answer of this status that is no redirect; '' for none. */
    public function of(int $status): string
    {
        return $this->byStatus[$status] ?? match (true) {
            $status === 404 => $this->unknownRoute,
            $status < 400 => $this->notApi,
            $status < 500 => $this->refused,
            default => '',
        };
    }
}
