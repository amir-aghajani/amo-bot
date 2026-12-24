<?php

declare(strict_types=1);

namespace App\Modules\Providers\Exceptions;

use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Support\PanelSecrets;

/**
 * The panel answered but would not let the shop in: `failure` says how, `panelMessage` keeps the panel's own words
 * when it gave some, and `hint` is the driver's remedy in Persian (where on that panel the token is made, which rights
 * it needs), appended to the generic explanation the admin reads. `httpStatus` is the status a refused token came with
 * (0 when the panel says it otherwise: S-UI's envelope).
 */
final class AuthenticationException extends ProviderException
{
    public readonly string $panelMessage;

    public function __construct(
        string $message,
        public readonly AuthenticationFailure $failure = AuthenticationFailure::Login,
        string $panelMessage = '',
        public readonly string $hint = '',
        public readonly int $httpStatus = 0,
    ) {
        $this->panelMessage = PanelSecrets::hide($panelMessage);
        parent::__construct($message);
    }

    public static function missingCredentials(): self
    {
        return new self('No API token nor username and password are set for the panel.', AuthenticationFailure::Missing);
    }

    /** An API token or key refused, in the panel's words when it gave some. */
    public static function rejectedToken(int $httpStatus, string $hint = '', string $panelMessage = ''): self
    {
        $said = $panelMessage !== '' ? ": {$panelMessage}" : '.';

        return new self("The panel refused the API token (HTTP {$httpStatus}){$said}", AuthenticationFailure::Token, $panelMessage, $hint, $httpStatus);
    }

    public static function insufficientScope(string $panelMessage, string $hint = ''): self
    {
        $detail = $panelMessage !== '' ? $panelMessage : 'HTTP 403';

        return new self("The token or admin signed in with may not make this call: {$detail}", AuthenticationFailure::Scope, $panelMessage, $hint);
    }

    public static function loginFailed(string $panelMessage, bool $twoFactor, string $hint = ''): self
    {
        $reason = $panelMessage !== '' ? $panelMessage : 'no reason given';

        return $twoFactor
            ? new self("The panel refused the login: {$reason} (its two-factor authentication is on)", AuthenticationFailure::TwoFactor, $panelMessage, $hint)
            : new self("The panel refused the login: {$reason}", AuthenticationFailure::Login, $panelMessage, $hint);
    }

    public static function sessionRejected(int $httpStatus): self
    {
        return new self("The panel keeps refusing the session right after the login (HTTP {$httpStatus}).", AuthenticationFailure::Session);
    }

    public static function csrfRejected(): self
    {
        return new self('The panel refused the login request without a valid session CSRF token (HTTP 403).', AuthenticationFailure::Csrf);
    }

    public function unavailable(): bool
    {
        return true;
    }
}
