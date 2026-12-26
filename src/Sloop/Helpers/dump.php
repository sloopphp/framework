<?php

declare(strict_types=1);

use Sloop\Debug\Dumper;

if (!function_exists('dump')) {
    /**
     * Show values for debugging and carry on.
     *
     * Colored text goes to a terminal. In a web request the values are written
     * into the response body right away, as HTML when the Accept header names
     * text/html and as JSON otherwise. As with echo, that can send the headers
     * before the response sets its own.
     *
     * @param  mixed                          ...$values Values to show; a named argument is shown under its name
     * @return void
     * @throws RuntimeException               If PCRE fails on a value
     * @throws \Sloop\Terminal\WriteException If the terminal does not take the output and PHP reports it
     */
    function dump(mixed ...$values): void
    {
        Dumper::write($values);
    }
}

if (!function_exists('dd')) {
    /**
     * Show values for debugging, as dump() does, and end the script.
     *
     * The exit status is 1. In a web request the status is 500, unless earlier
     * output has already sent the headers.
     *
     * @param  mixed                          ...$values Values to show; a named argument is shown under its name
     * @return never
     * @throws RuntimeException               If PCRE fails on a value
     * @throws \Sloop\Terminal\WriteException If the terminal does not take the output and PHP reports it
     */
    function dd(mixed ...$values): never
    {
        Dumper::sendHeaders();
        Dumper::write($values);
        exit(1);
    }
}
