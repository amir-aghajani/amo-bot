<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Ibsng;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * XML-RPC as the panel's side writes and reads it, apart from the connector's own: an answer laid out as Python's
 * xmlrpclib lays it out (Marshaller.dumps()), a call read with DOM.
 */
final class IbsngAnswers
{
    /** What a method answers. */
    public static function ok(mixed $value): Response
    {
        return self::xml("<params>\n<param>\n" . self::value($value) . "</param>\n</params>\n");
    }

    /** A refusal: HTTP 200, the one fault code, `KEY|words`. */
    public static function fault(string $said): Response
    {
        return self::xml("<fault>\n" . self::value((object) ['faultCode' => 1, 'faultString' => $said]) . "</fault>\n");
    }

    public static function xml(string $inside): Response
    {
        return new Response(200, ['Content-Type' => 'text/xml'], "<?xml version='1.0'?>\n<methodResponse>\n{$inside}</methodResponse>\n");
    }

    /**
     * A call: its method, and its one struct.
     *
     * @return array{string, array<string, mixed>}
     */
    public static function called(RequestInterface $request): array
    {
        $dom = new \DOMDocument();
        if (!$dom->loadXML((string) $request->getBody())) {
            throw new \LogicException('A call that is not XML.');
        }
        $call = self::children($dom->documentElement ?? throw new \LogicException('An empty call.'));
        $argument = self::children(self::children($call[1])[0])[0];
        $read = self::read($argument);

        return [$call[0]->textContent, is_array($read) ? $read : throw new \LogicException('An argument that is no struct.')];
    }

    private static function value(mixed $value): string
    {
        return '<value>' . match (true) {
            is_bool($value) => '<boolean>' . (int) $value . "</boolean></value>\n",
            is_int($value) => "<int>{$value}</int></value>\n",
            is_float($value) => "<double>{$value}</double></value>\n",
            is_string($value) => '<string>' . strtr($value, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']) . "</string></value>\n",
            is_array($value) && array_is_list($value) => "<array><data>\n" . implode('', array_map(self::value(...), $value)) . "</data></array></value>\n",
            is_array($value), is_object($value) => "<struct>\n" . self::members((array) $value) . "</struct></value>\n",
            default => throw new \LogicException('xmlrpclib cannot write ' . get_debug_type($value) . '.'),
        };
    }

    /** @param array<mixed> $members */
    private static function members(array $members): string
    {
        $xml = '';
        foreach ($members as $name => $member) {
            $xml .= "<member>\n<name>{$name}</name>\n" . self::value($member) . "</member>\n";
        }

        return $xml;
    }

    private static function read(\DOMElement $value): mixed
    {
        $type = self::children($value)[0] ?? throw new \LogicException('A value without its type.');

        return match ($type->tagName) {
            'struct' => array_reduce(self::children($type), static function (array $struct, \DOMElement $member): array {
                [$name, $of] = self::children($member);

                return [$name->textContent => self::read($of)] + $struct;
            }, []),
            'array' => array_map(self::read(...), self::children(self::children($type)[0])),
            'boolean' => $type->textContent === '1',
            'int' => (int) $type->textContent,
            'string' => $type->textContent,
            default => throw new \LogicException("The shop sends no {$type->tagName}."),
        };
    }

    /** @return list<\DOMElement> */
    private static function children(\DOMElement $of): array
    {
        return array_values(array_filter(iterator_to_array($of->childNodes), static fn(\DOMNode $node): bool => $node instanceof \DOMElement));
    }
}
