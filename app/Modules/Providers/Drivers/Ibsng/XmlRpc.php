<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Ibsng;

/**
 * XML-RPC as IBSng speaks it (Python's xmlrpclib): a call written, an answer read. By hand, for the shop needs no XML
 * extension of PHP, and none of those it requires reads XML.
 *
 * The reader knows the few elements an answer is made of and nothing more of XML: no document type, no comment, no
 * attribute, and of entities the five XML itself names and characters by their number. An answer with anything else is
 * refused, so nothing in one is ever expanded or fetched.
 */
final class XmlRpc
{
    /** How deep lists and structs may lie in each other: far past any of IBSng's. */
    private const DEEPEST = 32;

    /** The largest whole number the protocol has; a larger one is sent as text, which the panel reads as well. */
    private const INT_MAX = 2_147_483_647;

    /** Characters XML cannot hold, even by their number. */
    private const NOT_XML = '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u';

    private const ENTITIES = ['lt' => '<', 'gt' => '>', 'amp' => '&', 'quot' => '"', 'apos' => "'"];

    private int $at = 0;

    private function __construct(private readonly string $xml) {}

    /**
     * The call of `$method` with its one argument, a struct.
     *
     * @param array<string, mixed> $argument
     */
    public static function call(string $method, #[\SensitiveParameter] array $argument): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><methodCall><methodName>' . self::text($method) . '</methodName><params><param>'
            . self::written((object) $argument) . '</param></params></methodCall>';
    }

    /**
     * Whether `$body` is an answer of the protocol rather than a page: whole, or cut short anywhere, before its first
     * element is told or within the declaration too. One with nothing in it is neither.
     */
    public static function answers(string $body): bool
    {
        if (trim($body) === '') {
            return false;
        }
        $rest = (string) preg_replace('/^(?:\xEF\xBB\xBF)?\s*(?:<\?xml[^>]*\?>\s*)?/', '', $body);

        return preg_match('/^<methodResponse\b|^<\?xml[^>]*\z/', $rest) === 1 || str_starts_with('<methodResponse', $rest) || str_starts_with('<?xml', $rest);
    }

    /**
     * An answer: the value the method gave, or the words of its fault. A struct and a list are both arrays.
     *
     * @return array{value: mixed, fault: string|null}
     * @throws \UnexpectedValueException for one that is not whole, or holds anything but the protocol's own elements
     */
    public static function answer(string $body): array
    {
        $reader = new self($body);
        if (preg_match('/^(?:\xEF\xBB\xBF)?\s*(?:<\?xml[^>]*\?>)?/', $body, $start) === 1) {
            $reader->at = strlen($start[0]);
        }
        $reader->expect('<methodResponse>');
        if ($reader->next('<fault>')) {
            $fault = $reader->value(0);
            $reader->expect('</fault>');
            $reader->end();
            $said = is_array($fault) ? $fault['faultString'] ?? null : null;

            return ['value' => null, 'fault' => is_string($said) ? $said : throw self::malformed()];
        }
        $reader->expect('<params>');
        $reader->expect('<param>');
        $value = $reader->value(0);
        $reader->expect('</param>');
        $reader->expect('</params>');
        $reader->end();

        return ['value' => $value, 'fault' => null];
    }

    /** One value of a call: an object is a struct, an empty one too, and a list an array. */
    private static function written(#[\SensitiveParameter] mixed $value): string
    {
        if (is_object($value) || (is_array($value) && !array_is_list($value))) {
            $members = '';
            foreach ((array) $value as $name => $member) {
                $members .= '<member><name>' . self::text((string) $name) . '</name>' . self::written($member) . '</member>';
            }

            return "<value><struct>{$members}</struct></value>";
        }

        return '<value>' . match (true) {
            is_array($value) => '<array><data>' . implode('', array_map(self::written(...), $value)) . '</data></array>',
            is_bool($value) => '<boolean>' . ($value ? '1' : '0') . '</boolean>',
            is_int($value) && abs($value) <= self::INT_MAX => "<int>{$value}</int>",
            is_scalar($value) => '<string>' . self::text((string) $value) . '</string>',
            default => throw new \LogicException('XML-RPC has no value of type ' . get_debug_type($value) . '.'),
        } . '</value>';
    }

    /** Text as XML holds it, without the characters it cannot. */
    private static function text(#[\SensitiveParameter] string $text): string
    {
        return htmlspecialchars((string) preg_replace(self::NOT_XML, '', mb_scrub($text, 'UTF-8')), ENT_XML1 | ENT_NOQUOTES, 'UTF-8');
    }

    /** One `<value>`: of a type, or text without one, which is a string. */
    private function value(int $depth): mixed
    {
        if ($depth > self::DEEPEST) {
            throw self::malformed();
        }
        $this->expect('<value>');
        $text = $this->upToTag();
        if ($this->next('</value>')) {
            return $this->unescaped($text);
        }
        if (trim($text) !== '' || preg_match('/\G<([a-z][A-Za-z0-9.]*)>/', $this->xml, $tag, 0, $this->at) !== 1) {
            throw self::malformed();
        }
        $this->at += strlen($tag[0]);
        $value = match ($tag[1]) {
            'struct' => $this->members($depth),
            'array' => $this->items($depth),
            default => $this->scalar($tag[1], $this->unescaped($this->upToTag())),
        };
        $this->expect("</{$tag[1]}>");
        $this->expect('</value>');

        return $value;
    }

    /** @return array<mixed> */
    private function members(int $depth): array
    {
        $members = [];
        while ($this->next('<member>')) {
            $this->expect('<name>');
            $name = $this->unescaped($this->upToTag());
            $this->expect('</name>');
            $members[$name] = $this->value($depth + 1);
            $this->expect('</member>');
        }

        return $members;
    }

    /** @return list<mixed> */
    private function items(int $depth): array
    {
        $items = [];
        $this->expect('<data>');
        while (!$this->next('</data>')) {
            $items[] = $this->value($depth + 1);
        }

        return $items;
    }

    private function scalar(string $type, #[\SensitiveParameter] string $text): string|int|float|bool
    {
        $number = trim($text);

        return match (true) {
            $type === 'string', $type === 'dateTime.iso8601' => $text,
            $type === 'boolean' && ($number === '0' || $number === '1') => $number === '1',
            in_array($type, ['int', 'i4', 'i8'], true) && preg_match('/^[+-]?\d{1,18}$/D', $number) === 1 => (int) $number,
            $type === 'double' && is_numeric($number) => (float) $number,
            default => throw self::malformed(),
        };
    }

    /** What stands before the next tag. */
    private function upToTag(): string
    {
        $tag = strpos($this->xml, '<', $this->at);
        if ($tag === false) {
            throw self::malformed();
        }
        $text = substr($this->xml, $this->at, $tag - $this->at);
        $this->at = $tag;

        return $text;
    }

    /** Text with its entities read: the five of XML's own and characters by number; any other is refused. */
    private function unescaped(#[\SensitiveParameter] string $text): string
    {
        if (str_contains($text, '&')) {
            $text = (string) preg_replace_callback(
                '/&([^;&]{0,12};)?/',
                static function (array $entity): string {
                    $name = rtrim($entity[1] ?? '', ';');
                    $code = match (true) {
                        preg_match('/^#(\d{1,7})$/D', $name, $decimal) === 1 => (int) $decimal[1],
                        preg_match('/^#x([0-9A-Fa-f]{1,6})$/D', $name, $hex) === 1 => (int) hexdec($hex[1]),
                        default => null,
                    };
                    $character = $code !== null ? mb_chr($code, 'UTF-8') : self::ENTITIES[$name] ?? false;

                    return is_string($character) ? $character : throw self::malformed();
                },
                $text,
            );
        }

        return mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8');
    }

    /** Whether `$tag` comes next, whitespace aside; taken when it does. */
    private function next(string $tag): bool
    {
        $at = $this->at + strspn($this->xml, " \t\r\n", $this->at);
        if (substr_compare($this->xml, $tag, min($at, strlen($this->xml)), strlen($tag)) !== 0) {
            return false;
        }
        $this->at = $at + strlen($tag);

        return true;
    }

    private function expect(string $tag): void
    {
        if (!$this->next($tag)) {
            throw self::malformed();
        }
    }

    /** The answer's end, and nothing after it. */
    private function end(): void
    {
        $this->expect('</methodResponse>');
        if (trim(substr($this->xml, $this->at)) !== '') {
            throw self::malformed();
        }
    }

    /** Never says what it met: an answer holds customers' passwords. */
    private static function malformed(): \UnexpectedValueException
    {
        return new \UnexpectedValueException('Not a whole XML-RPC answer.');
    }
}
