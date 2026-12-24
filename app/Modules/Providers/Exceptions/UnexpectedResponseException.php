<?php

declare(strict_types=1);

namespace App\Modules\Providers\Exceptions;

use App\Modules\Providers\Support\PanelSecrets;

/**
 * Something answered, but not the panel API the driver speaks: a 404 for a route it does not know, a redirect (http to
 * https, a trailing slash), a proxy's HTML error page, a body that is not JSON. `httpStatus`, `location` and `excerpt`
 * are what was seen; `hint` is the driver's Persian guess at the cause (a missing base path, a panel too old).
 */
final class UnexpectedResponseException extends ProviderException
{
    public readonly string $excerpt;

    public readonly string $location;

    public function __construct(
        public readonly int $httpStatus,
        string $excerpt = '',
        string $location = '',
        public readonly string $hint = '',
    ) {
        $this->excerpt = PanelSecrets::hide($excerpt);
        $this->location = PanelSecrets::hide($location);
        parent::__construct(rtrim("The panel did not answer as its API (HTTP {$httpStatus}): " . ($this->isRedirect() ? 'a redirect' : $excerpt), ': '), $httpStatus);
    }

    public function isRedirect(): bool
    {
        return $this->httpStatus >= 300 && $this->httpStatus < 400;
    }

    public function unavailable(): bool
    {
        return true;
    }

    /** A 5xx page from something in front of the panel (a proxy that gave up waiting): the panel may have done it. */
    protected function leavesWriteOpen(): bool
    {
        return $this->httpStatus >= 500;
    }
}
