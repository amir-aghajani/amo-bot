<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Handlers;

/**
 * A renewal's pay button tapped once what the renewal replaces changed since its checkout was drawn (RenewalHandler::
 * pay(): the fingerprint the button carries is no longer that of the renewals ahead — one delivered meanwhile, or one
 * begun): nothing is ordered, and the checkout is drawn again as it is now.
 */
final class RenewalChangedException extends \RuntimeException {}
