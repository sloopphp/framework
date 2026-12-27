<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Debug;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sloop\Debug\Format;

final class FormatTest extends TestCase
{
    #[DataProvider('readerProvider')]
    public function testSuitingFollowsTheServerApiAndTheAcceptHeader(string $sapi, mixed $accept, Format $expected): void
    {
        $this->assertSame($expected, Format::suiting($sapi, $accept));
    }

    /**
     * @return array<string, array{string, mixed, Format}>
     */
    public static function readerProvider(): array
    {
        return [
            'command line'            => ['cli', 'text/html', Format::Text],
            'phpdbg'                  => ['phpdbg', null, Format::Text],
            'browser'                 => ['fpm-fcgi', 'text/html,application/xhtml+xml,*/*;q=0.8', Format::Html],
            'browser in another case' => ['fpm-fcgi', 'Text/HTML', Format::Html],
            'any type'                => ['fpm-fcgi', '*/*', Format::Json],
            'no header'               => ['cli-server', null, Format::Json],
        ];
    }
}
