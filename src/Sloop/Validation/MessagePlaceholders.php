<?php

declare(strict_types=1);

namespace Sloop\Validation;

/**
 * Reads the names of the placeholders out of an ICU message pattern.
 *
 * PHP's MessageFormatter does not tell which arguments a pattern names, and
 * the braces around a name cannot be told from the braces around the text of a
 * plural or select branch without following the nesting, so the pattern is read
 * here the way ICU's MessagePattern reads it. Names in branches that no value
 * selects are included.
 *
 * @internal Used by ValidationMessages.
 */
final class MessagePlaceholders
{
    /**
     * Text of the message, or of a select branch.
     *
     * @var int
     */
    private const int TEXT = 0;

    /**
     * Text of a plural or selectordinal branch, where `#` is the number and can be quoted.
     *
     * @var int
     */
    private const int PLURAL_TEXT = 1;

    /**
     * Branches of a choice argument: text separated by `|`, which can be quoted.
     *
     * @var int
     */
    private const int CHOICE = 2;

    /**
     * Branches of a select argument: keys, each with its text in braces.
     *
     * @var int
     */
    private const int SELECT = 3;

    /**
     * Branches of a plural or selectordinal argument: keys, each with its text in braces.
     *
     * @var int
     */
    private const int PLURAL = 4;

    /**
     * Rest of any other argument (its format), where braces are part of the format.
     *
     * @var int
     */
    private const int FORMAT = 5;

    /**
     * What an opening brace starts where it does not start a placeholder.
     *
     * @var array<int, int>
     */
    private const array BRACED = [self::SELECT => self::TEXT, self::PLURAL => self::PLURAL_TEXT, self::FORMAT => self::FORMAT];

    /**
     * What the types with branches hold; any other type holds a format.
     *
     * @var array<string, int>
     */
    private const array BRANCHES = [
        'choice'        => self::CHOICE,
        'select'        => self::SELECT,
        'plural'        => self::PLURAL,
        'selectordinal' => self::PLURAL,
    ];

    /**
     * One character of the white space ICU skips around a name (Pattern_White_Space), as UTF-8 bytes.
     *
     * @var string
     */
    private const string SPACE = '(?:[\t-\r ]|\xC2\x85|\xE2\x80[\x8E\x8F\xA8\xA9])';

    /**
     * An opening brace with the name after it and the type, if one follows.
     *
     * @var string
     */
    private const string PLACEHOLDER = '/\G\{' . self::SPACE . '*+((?:(?!' . self::SPACE . ')[^,}])++)' . self::SPACE . '*+(?:,' . self::SPACE . '*+([a-z]++))?/i';

    /**
     * An apostrophe with what it quotes: nothing, another apostrophe, or text up to the next single one.
     *
     * @var array<int, string>
     */
    private const array QUOTED = [
        self::TEXT        => '/\G\'(?:\'|(?=[{}])(?:[^\']++|\'\')*+\'?)?/',
        self::PLURAL_TEXT => '/\G\'(?:\'|(?=[{}#])(?:[^\']++|\'\')*+\'?)?/',
        self::CHOICE      => '/\G\'(?:\'|(?=[{}|])(?:[^\']++|\'\')*+\'?)?/',
        self::SELECT      => '/\G\'/',
        self::PLURAL      => '/\G\'/',
        self::FORMAT      => '/\G\'[^\']*+\'?/',
    ];

    /**
     * Names of the placeholders, each once, in the order they first appear.
     *
     * @param  string       $pattern Pattern ICU accepts
     * @return list<string>
     */
    public static function names(string $pattern): array
    {
        $names = [];
        $open  = [self::TEXT];
        $at    = strcspn($pattern, "'{}");
        while ($at < \strlen($pattern)) {
            $inside = $open[array_key_last($open)];
            $read   = 1;
            if ($pattern[$at] === "'") {
                $read = self::quotedLength($pattern, $at, $inside);
            } elseif ($pattern[$at] === '}') {
                // A closing brace that closes nothing is text.
                if (\count($open) > 1) {
                    array_pop($open);
                }
            } elseif (isset(self::BRACED[$inside])) {
                $open[] = self::BRACED[$inside];
            } else {
                [$names[], $open[]] = self::placeholder($pattern, $at);
            }
            $at += $read;
            $at += strcspn($pattern, "'{}", $at);
        }

        return array_values(array_unique($names));
    }

    /**
     * Length of an apostrophe and what it quotes.
     *
     * @param  string $pattern Pattern ICU accepts
     * @param  int    $at      Offset of the apostrophe
     * @param  int    $inside  What the apostrophe is in, one of the constants above
     * @return int
     */
    private static function quotedLength(string $pattern, int $at, int $inside): int
    {
        preg_match(self::QUOTED[$inside], $pattern, $match, 0, $at);

        return \strlen($match[0] ?? "'");
    }

    /**
     * Read the placeholder an opening brace starts, up to its type.
     *
     * @param  string             $pattern Pattern ICU accepts
     * @param  int                $at      Offset of the opening brace
     * @return array{string, int} Name, and what follows up to the closing brace (one of the constants above)
     */
    private static function placeholder(string $pattern, int $at): array
    {
        preg_match(self::PLACEHOLDER, $pattern, $match, 0, $at);

        return [$match[1] ?? '', self::BRANCHES[strtolower($match[2] ?? '')] ?? self::FORMAT];
    }
}
