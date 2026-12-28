<?php

declare(strict_types=1);

namespace Sloop\Error;

use Sloop\Security\Html;

/**
 * The page a browser gets for an unexpected exception while app.debug is true.
 *
 * It has no script and loads nothing. The style is inline, so a
 * Content-Security-Policy that refuses it leaves the page unstyled but readable.
 *
 * @internal Used by Application.
 */
final class ErrorPage
{
    /**
     * Style of the page.
     *
     * @var string
     */
    private const string STYLE = 'body{font:16px/1.5 system-ui,sans-serif;margin:2rem;color:#1f2328;background:#fff}'
        . 'h1,h2{font-size:1.25rem;overflow-wrap:anywhere}'
        . 'pre{white-space:pre-wrap;overflow-wrap:anywhere;padding:1rem;background:#f6f8fa}'
        . 'li{font-family:ui-monospace,monospace;overflow-wrap:anywhere}';

    /**
     * Render the page.
     *
     * @param  int                                                                                      $status  HTTP status code of the response
     * @param  non-empty-list<array{class: string, message: string, file: string, trace: list<string>}> $details What ExceptionDetail::of() returned
     * @return string
     */
    public static function render(int $status, array $details): string
    {
        $sections = '';
        foreach ($details as $index => $detail) {
            $heading = $index === 0
                ? '<h1>' . $status . ' ' . Html::escape($detail['class']) . '</h1>'
                : '<h2>Caused by ' . Html::escape($detail['class']) . '</h2>';

            $frames = '';
            foreach ($detail['trace'] as $frame) {
                $frames .= '<li>' . Html::escape($frame) . "</li>\n";
            }

            $sections .= $heading . "\n"
                . '<pre>' . Html::escape($detail['message']) . "</pre>\n"
                . '<p>' . Html::escape($detail['file']) . "</p>\n"
                . "<ol>\n" . $frames . "</ol>\n";
        }

        return "<!DOCTYPE html>\n"
            . '<html lang="en"><head><meta charset="utf-8"><title>' . $status . ' ' . Html::escape($details[0]['class']) . '</title>'
            . '<style>' . self::STYLE . "</style></head><body>\n"
            . $sections
            . "</body></html>\n";
    }
}
