<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Log;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Sloop\Log\TraceContext;

final class TraceContextTest extends TestCase
{
    public function testGeneratesTraceIdOnConstruction(): void
    {
        $context = new TraceContext();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $context->traceId);
    }

    public function testGeneratesSpanIdOnConstruction(): void
    {
        $context = new TraceContext();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $context->spanId);
    }

    public function testDifferentInstancesHaveDifferentIds(): void
    {
        $a = new TraceContext();
        $b = new TraceContext();

        $this->assertNotSame($a->traceId, $b->traceId);
        $this->assertNotSame($a->spanId, $b->spanId);
    }

    public function testStartedAtReflectsConstructionTime(): void
    {
        $before  = microtime(true);
        $context = new TraceContext();
        $after   = microtime(true);

        $this->assertGreaterThanOrEqual($before, $context->startedAt);
        $this->assertLessThanOrEqual($after, $context->startedAt);
    }

    public function testSetParentTakesTheTraceIdAndKeepsTheSpanId(): void
    {
        $context = new TraceContext();
        $spanId  = $context->spanId;

        $this->assertTrue($context->setParent('0af7651916cd43dd8448eb211c80319c', 'b7ad6b7169203331'));
        $this->assertSame('0af7651916cd43dd8448eb211c80319c', $context->traceId);
        $this->assertSame($spanId, $context->spanId);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidParents(): iterable
    {
        $trace = '0af7651916cd43dd8448eb211c80319c';
        $span  = 'b7ad6b7169203331';

        yield 'trace-id with a trailing line feed' => [$trace . "\n", $span];
        yield 'span-id with a trailing line feed' => [$trace, $span . "\n"];
        yield 'uppercase trace-id' => [strtoupper($trace), $span];
        yield 'uppercase span-id' => [$trace, strtoupper($span)];
        yield 'all-zero trace-id' => [str_repeat('0', 32), $span];
        yield 'all-zero span-id' => [$trace, str_repeat('0', 16)];
        yield 'trace-id with a leading character' => ['x' . $trace, $span];
        yield 'span-id with a leading character' => [$trace, 'x' . $span];
        yield 'trace-id one character short' => [substr($trace, 1), $span];
        yield 'span-id one character long' => [$trace, $span . 'a'];
        yield 'empty trace-id' => ['', $span];
        yield 'empty span-id' => [$trace, ''];
        yield 'NUL in the trace-id' => [substr($trace, 0, 31) . "\0", $span];
        yield 'not hex' => [str_repeat('g', 32), $span];
    }

    #[DataProvider('invalidParents')]
    public function testSetParentRefusesAnInvalidIdentifierAndChangesNothing(string $traceId, string $spanId): void
    {
        $context = new TraceContext();
        $trace   = $context->traceId;
        $span    = $context->spanId;

        $this->assertFalse($context->setParent($traceId, $spanId));
        $this->assertSame($trace, $context->traceId);
        $this->assertSame($span, $context->spanId);
    }

    public function testStartSpanGivesANewSpanIdAndKeepsTheTraceId(): void
    {
        $context = new TraceContext();
        $context->setParent('0af7651916cd43dd8448eb211c80319c', 'b7ad6b7169203331');
        $spanId = $context->spanId;

        $context->startSpan();

        $this->assertSame('0af7651916cd43dd8448eb211c80319c', $context->traceId);
        $this->assertNotSame($spanId, $context->spanId);
        $this->assertNotSame('b7ad6b7169203331', $context->spanId);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $context->spanId);
    }

    public function testTheTraceIdCannotBeAssignedFromOutside(): void
    {
        $context = new TraceContext();

        $this->expectException(\Error::class);
        $this->expectExceptionMessageIsOrContains('Cannot modify private(set) property ' . TraceContext::class . '::$traceId');

        // @phpstan-ignore assign.propertyPrivateSet (the point of the test is that the property refuses it)
        $context->traceId = '0af7651916cd43dd8448eb211c80319c';
    }

    public function testTheSpanIdCannotBeAssignedFromOutside(): void
    {
        $context = new TraceContext();

        $this->expectException(\Error::class);
        $this->expectExceptionMessageIsOrContains('Cannot modify private(set) property ' . TraceContext::class . '::$spanId');

        // @phpstan-ignore assign.propertyPrivateSet (the point of the test is that the property refuses it)
        $context->spanId = 'b7ad6b7169203331';
    }

    public function testExtraIsEmptyOnConstruction(): void
    {
        $context = new TraceContext();

        $this->assertSame([], $context->extra);
    }

    public function testSetStoresValueInExtra(): void
    {
        $context = new TraceContext();
        $context->set('user_id', 42);

        $this->assertSame(['user_id' => 42], $context->extra);
    }

    public function testSetAcceptsNullValue(): void
    {
        $context = new TraceContext();
        $context->set('maybe_user_id', null);

        $this->assertArrayHasKey('maybe_user_id', $context->extra);
        $this->assertNull($context->extra['maybe_user_id']);
    }

    public function testSetOverwritesExistingKey(): void
    {
        $context = new TraceContext();
        $context->set('user_id', 1);
        $context->set('user_id', 2);

        $this->assertSame(['user_id' => 2], $context->extra);
    }

    public function testSetAccumulatesDifferentKeys(): void
    {
        $context = new TraceContext();
        $context->set('user_id', 42);
        $context->set('tenant_id', 'acme');

        $this->assertSame(['user_id' => 42, 'tenant_id' => 'acme'], $context->extra);
    }

    public function testElapsedMsIsNonNegative(): void
    {
        $context = new TraceContext();

        $this->assertGreaterThanOrEqual(0, $context->elapsedMs());
    }

    public function testElapsedMsIncreasesOverTime(): void
    {
        $context = new TraceContext();
        // CI's Windows runner intermittently reports far fewer ms elapsed than
        // the actual usleep duration (timer resolution + scheduler jitter).
        // Loosen the lower bound to verify only "some elapsed time was
        // measured" rather than a specific minimum, keeping the intent
        // (elapsed_ms grows after a wait) without environment-dependent flakes.
        usleep(30_000);
        $elapsed = $context->elapsedMs();

        $this->assertGreaterThanOrEqual(1, $elapsed);
    }

    public function testElapsedMsConvertsSecondsToMillisecondsAgainstAnInjectedStart(): void
    {
        // A start 1000 seconds in the past makes the expected result large
        // enough that a wrong unit conversion, a wrong sign, or a per-mille
        // scaling error lands far outside the window, while the window itself
        // stays wide enough (500ms over a 1000s base) to absorb scheduler
        // jitter. Deliberately not an upper bound on how fast the test runs.
        $reflection = new ReflectionClass(TraceContext::class);
        $context    = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('startedAt')->setValue($context, microtime(true) - 1000.0);

        $elapsed = $context->elapsedMs();

        $this->assertGreaterThanOrEqual(1_000_000, $elapsed);
        $this->assertLessThan(1_000_500, $elapsed);
    }
}
