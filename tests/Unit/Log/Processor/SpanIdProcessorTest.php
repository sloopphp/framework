<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Log\Processor;

use DateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Sloop\Log\Processor\SpanIdProcessor;
use Sloop\Log\TraceContext;

final class SpanIdProcessorTest extends TestCase
{
    /**
     * @param array<string, mixed> $extra
     */
    private function createRecord(array $extra = []): LogRecord
    {
        return new LogRecord(
            datetime: new DateTimeImmutable(),
            channel: 'test',
            level: Level::Info,
            message: 'test message',
            extra: $extra,
        );
    }

    public function testInjectsSpanIdIntoExtra(): void
    {
        $context = new TraceContext();

        $processor = new SpanIdProcessor($context);
        $record    = $this->createRecord();

        $processed = $processor($record);

        $this->assertSame($context->spanId, $processed->extra['span_id']);
    }

    public function testPreservesExistingExtraValues(): void
    {
        $context   = new TraceContext();
        $processor = new SpanIdProcessor($context);
        $record    = $this->createRecord(extra: ['existing' => 'value']);

        $processed = $processor($record);

        $this->assertSame('value', $processed->extra['existing']);
        $this->assertArrayHasKey('span_id', $processed->extra);
    }

    public function testReflectsContextChangesBetweenInvocations(): void
    {
        $context   = new TraceContext();
        $processor = new SpanIdProcessor($context);

        $firstSpanId = $context->spanId;
        $first       = $processor($this->createRecord());

        $context->startSpan();
        $secondSpanId = $context->spanId;
        $second       = $processor($this->createRecord());

        $this->assertNotSame($firstSpanId, $secondSpanId);
        $this->assertSame($firstSpanId, $first->extra['span_id']);
        $this->assertSame($secondSpanId, $second->extra['span_id']);
    }
}
