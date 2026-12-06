<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Core\Http\AnswerCap;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;

/**
 * An outgoing call's answer read up to a cap: cURL stopped as soon as the size the answer announces, or what came of it,
 * passes it — the stop said so —, and one a transport could not stop refused by its Content-Length or what it holds.
 */
final class AnswerCapTest extends TestCase
{
    public function testCurlIsStoppedPastTheCapAndTheStopIsSaid(): void
    {
        $options = AnswerCap::options(100, $stopped);

        self::assertFalse($options['progress'](100, 100), 'at the cap: on');
        self::assertTrue($options['progress'](101, 0), 'an announced size past it');
        self::assertTrue($stopped, 'the stop said');
        self::assertTrue($options['progress'](0, 101), 'more than it came, announced or not');
    }

    public function testAnAnswerThatCameIsPastTheCapByItsLengthOrWhatItHolds(): void
    {
        self::assertFalse(AnswerCap::past(new Response(200, ['Content-Length' => '100'], str_repeat('x', 100)), 100));
        self::assertTrue(AnswerCap::past(new Response(200, ['Content-Length' => '101'], ''), 100), 'its Content-Length');
        self::assertTrue(AnswerCap::past(new Response(200, ['Content-Length' => '99999999999999999999999'], ''), 100), 'a length past any integer');
        self::assertTrue(AnswerCap::past(new Response(200, [], str_repeat('x', 101)), 100), 'what it holds');
        self::assertFalse(AnswerCap::past(new Response(200, [], FnStream::decorate(Utils::streamFor('x'), ['getSize' => static fn(): ?int => null])), 100), 'a size nobody knows: read');
    }
}
