<?php

declare(strict_types=1);

namespace Tests\Feature;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\HttpTestCase;

/**
 * What the HTTP and database tests lean on: a request that is not what the API description says fails its test, and
 * nothing a test hung on the one database connection reaches the next.
 */
final class HttpHarnessTest extends HttpTestCase
{
    /** @return iterable<string, array{string, string, array<string, mixed>|null, string}> */
    public static function requestsNotDescribed(): iterable
    {
        yield 'a query parameter the operation does not name' => ['GET', '/api/admin/payments?q=1', null, 'takes no «q» in its query'];
        yield 'a body where it takes none' => ['GET', '/api/admin/payments', ['page' => 1], 'takes no body'];
        yield 'a null for a field described by others and not said to be nullable' => ['POST', '/api/admin/agency/levels', ['name' => 'طلایی', 'price_per_gb' => null], 'does not match the API description'];
        yield 'a field it does not name' => ['POST', '/api/admin/auth/login', ['username' => 'root', 'password' => 'secret123', 'remember' => true], 'does not match the API description'];
    }

    /** @param array<string, mixed>|null $body */
    #[DataProvider('requestsNotDescribed')]
    public function testARequestTheDescriptionDoesNotTakeFailsItsTest(string $method, string $path, ?array $body, string $says): void
    {
        self::assertStringContainsString($says, $this->failureOf(fn() => $this->json($method, $path, $body)));
    }

    public function testARequestTheDescriptionTakesIsNotSentUnchecked(): void
    {
        self::assertStringContainsString('send it checked', $this->failureOf(fn() => $this->unchecked()->get('/api/admin/payments?search=1')));
    }

    public function testWhatATestHungOnTheConnectionGoesWithIt(): void
    {
        $ran = 0;
        $this->db()->beforeExecuting(static function () use (&$ran): void {
            $ran++;
        });
        $this->db()->enableQueryLog();
        $this->db()->table('users')->count();
        self::assertSame(1, $ran);

        // The test's end and the next one's beginning, played here.
        $this->tearDown();
        $this->setUp();

        $this->db()->table('users')->count();
        self::assertSame([1, false, []], [$ran, $this->db()->logging(), $this->db()->getQueryLog()]);
    }

    public function testATestThatLeavesATransactionOpenFailsAndTheNextStartsOutsideIt(): void
    {
        $this->db()->beginTransaction();
        $this->customer();

        self::assertStringContainsString('transaction level 2', $this->failureOf($this->tearDown(...)));

        $this->setUp();
        self::assertSame([1, 0], [$this->db()->transactionLevel(), $this->db()->table('users')->count()]);
    }

    /** How the harness fails a test that does `$work`. */
    private function failureOf(\Closure $work): string
    {
        try {
            $work();
        } catch (AssertionFailedError $e) {
            return $e->getMessage();
        }

        self::fail('The harness let it by.');
    }
}
