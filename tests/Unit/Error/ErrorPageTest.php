<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Error;

use PHPUnit\Framework\TestCase;
use Sloop\Error\ErrorPage;

final class ErrorPageTest extends TestCase
{
    public function testShowsTheExceptionThenEachCauseWithItsTrace(): void
    {
        $html = ErrorPage::render(503, [
            ['class' => 'Outer', 'message' => 'outer message', 'file' => '/app/Outer.php:10', 'trace' => ['/app/a.php:1 a()', '/app/b.php:2 b()']],
            ['class' => 'Inner', 'message' => 'inner message', 'file' => '/app/Inner.php:20', 'trace' => ['/app/c.php:3 c()']],
        ]);

        $this->assertStringContainsString('<title>503 Outer</title>', $html);
        $this->assertStringContainsString(
            "<body>\n<h1>503 Outer</h1>\n<pre>outer message</pre>\n<p>/app/Outer.php:10</p>\n"
            . "<ol>\n<li>/app/a.php:1 a()</li>\n<li>/app/b.php:2 b()</li>\n</ol>\n"
            . "<h2>Caused by Inner</h2>\n<pre>inner message</pre>\n<p>/app/Inner.php:20</p>\n"
            . "<ol>\n<li>/app/c.php:3 c()</li>\n</ol>\n</body></html>\n",
            $html,
        );
    }

    public function testStartsAsAnHtmlDocumentInUtf8(): void
    {
        $html = ErrorPage::render(500, [['class' => 'A', 'message' => '', 'file' => '', 'trace' => []]]);

        $this->assertStringStartsWith("<!DOCTYPE html>\n<html lang=\"en\"><head><meta charset=\"utf-8\"><title>", $html);
        $this->assertMatchesRegularExpression('~</title><style>body\{.+\}</style></head><body>~', $html);
    }

    public function testEscapesEveryValue(): void
    {
        $value = '<script>alert(1)</script>';

        $html = ErrorPage::render(500, [
            ['class' => $value, 'message' => $value, 'file' => $value, 'trace' => [$value]],
            ['class' => $value, 'message' => $value, 'file' => $value, 'trace' => [$value]],
        ]);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertSame(9, substr_count($html, '&lt;script&gt;alert(1)&lt;/script&gt;'));
    }
}
