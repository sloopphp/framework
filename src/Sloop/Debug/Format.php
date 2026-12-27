<?php

declare(strict_types=1);

namespace Sloop\Debug;

/**
 * Forms a dump can be written in.
 *
 * @internal Used by dump() and dd().
 */
enum Format
{
    case Text;
    case Html;
    case Json;

    /**
     * The form that suits whoever reads the output.
     *
     * @param  string $sapi   Name of the server API, as in PHP_SAPI
     * @param  mixed  $accept Accept header of the request, null when there is none
     * @return self
     */
    public static function suiting(string $sapi, mixed $accept): self
    {
        if (\in_array($sapi, ['cli', 'phpdbg'], true)) {
            return self::Text;
        }

        return \is_string($accept) && stripos($accept, 'text/html') !== false ? self::Html : self::Json;
    }
}
