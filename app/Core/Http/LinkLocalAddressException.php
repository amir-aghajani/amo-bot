<?php

declare(strict_types=1);

namespace App\Core\Http;

use GuzzleHttp\Exception\GuzzleException;

/**
 * An outgoing call to a link-local address (LinkLocal), not made or its answer not read. A transport failure to every
 * client, as a host that does not answer is.
 */
final class LinkLocalAddressException extends \RuntimeException implements GuzzleException
{
    public function __construct()
    {
        parent::__construct('A link-local address (169.254.0.0/16, fe80::/10): the shop calls none');
    }
}
