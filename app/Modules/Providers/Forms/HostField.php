<?php

declare(strict_types=1);

namespace App\Modules\Providers\Forms;

use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\FieldRefused;
use App\Core\Forms\FieldSpec;
use App\Core\Forms\FieldType;
use App\Support\Input;
use App\Support\Persian;
use App\Support\Validation;

/**
 * A host by itself: a host name or an IP address, without a scheme or a port. An IPv6 address may be typed in brackets,
 * an IPv4 one in Persian digits; it is kept without them, the name in lower case. A subclass names it, words what is no
 * host, and says whether it may be left blank.
 *
 * @extends Field<string>
 */
abstract class HostField extends Field
{
    public function __construct(string $name, string $key, ?FieldSpec $spec = null)
    {
        parent::__construct($name, $key, '', $spec);
    }

    /** What the refusals call it. */
    abstract protected function label(): string;

    /** The refusal of what is no host. */
    abstract protected function notAHost(): string;

    /** The longest one kept, in characters. */
    abstract protected function longest(): int;

    public function type(): FieldType
    {
        return FieldType::Host;
    }

    public function read(array $input, mixed $kept): string
    {
        // An address typed on a Persian keyboard: its digits (and «٫») Latin, as no host name has them.
        $host = strtolower(Persian::latinDigits(Input::text($input, $this->name)));
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        if ($host === '') {
            return $this->required() ? throw new FieldRefused($this->label() . ' را وارد کنید.') : '';
        }
        if (mb_strlen($host) > $this->longest()) {
            throw new FieldRefused(Validation::tooLong($this->label(), $this->longest()));
        }

        return self::isHost($host) ? $host : throw new FieldRefused($this->notAHost());
    }

    public function cast(mixed $kept): string
    {
        return is_string($kept) ? $kept : $this->default;
    }

    /** An IP address, or a host name — but not digits and dots that make no IPv4 address (203.0.113.300). */
    private static function isHost(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        return preg_match('/^[\d.]+\z/', $host) !== 1 && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }
}
