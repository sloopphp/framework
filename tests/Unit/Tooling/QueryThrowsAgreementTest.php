<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Tooling;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Sloop\Database\Query\Delete;
use Sloop\Database\Query\Insert;
use Sloop\Database\Query\Query;
use Sloop\Database\Query\Select;
use Sloop\Database\Query\Update;

// Query declares the five methods every statement has, and its @throws gather
// the conditions of the four builders. Nothing ties the two texts together, so
// a condition added to a builder can be missing from Query unnoticed.
final class QueryThrowsAgreementTest extends TestCase
{
    // The builder and the article Query's LogicException text names it with.
    private const array BUILDERS = [
        'a Select'  => Select::class,
        'an Insert' => Insert::class,
        'an Update' => Update::class,
        'a Delete'  => Delete::class,
    ];

    /**
     * @return array<string, string> Condition text by exception type, as the docblock writes them
     */
    private static function throwsOf(string $class, string $method): array
    {
        $doc = (string) new ReflectionMethod($class, $method)->getDocComment();
        preg_match_all('/^\s*\*\s*@throws\s+(\S+)\s+(.+?)\s*$/m', $doc, $matches, \PREG_SET_ORDER);

        $throws = [];
        foreach ($matches as [, $type, $text]) {
            $throws[$type] = $text;
        }

        return $throws;
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function builderReaders(): iterable
    {
        foreach (self::BUILDERS as $builder) {
            foreach (['toSql', 'toBindings', 'toRawSql'] as $method) {
                yield new ReflectionClass($builder)->getShortName() . '::' . $method => [$builder, $method];
            }
        }
    }

    /**
     * @param class-string $builder
     */
    #[DataProvider('builderReaders')]
    public function testABuilderReaderRepeatsTheConditionsOfItsCompile(string $builder, string $method): void
    {
        $reader = self::throwsOf($builder, $method);

        foreach (self::throwsOf($builder, 'compile') as $type => $text) {
            $this->assertArrayHasKey($type, $reader, $builder . '::' . $method . ' lacks @throws ' . $type);
            $this->assertSame($text, $reader[$type], $builder . '::' . $method . ' @throws ' . $type);
        }
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function builders(): iterable
    {
        foreach (self::BUILDERS as $builder) {
            yield new ReflectionClass($builder)->getShortName() => [$builder];
        }
    }

    /**
     * @param class-string $builder
     */
    #[DataProvider('builders')]
    public function testABuilderExecuteRefusesWhereverItsCompileRefuses(string $builder): void
    {
        $compile = self::throwsOf($builder, 'compile')['LogicException'] ?? '';
        $execute = self::throwsOf($builder, 'execute')['LogicException'] ?? '';

        // execute() may add conditions after those of compile(); the "or" that
        // closed compile()'s list then moves to the last of them.
        $reopened = preg_replace('/, or (?!.*, or )/', ', ', $compile);
        $this->assertTrue(
            str_starts_with($execute, $compile) || ($reopened !== null && str_starts_with($execute, $reopened . ', ')),
            $builder . '::execute does not start with the conditions of ' . $builder . '::compile',
        );

        // The other types compile() throws reach execute() unchanged.
        $executeThrows = self::throwsOf($builder, 'execute');
        foreach (self::throwsOf($builder, 'compile') as $type => $text) {
            if ($type === 'LogicException') {
                continue;
            }
            $this->assertArrayHasKey($type, $executeThrows, $builder . '::execute lacks @throws ' . $type);
            $this->assertSame($text, $executeThrows[$type], $builder . '::execute @throws ' . $type);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function queryMethods(): iterable
    {
        yield 'compile' => ['compile', 'compile'];
        yield 'toSql' => ['toSql', 'compile'];
        yield 'toBindings' => ['toBindings', 'compile'];
        yield 'toRawSql' => ['toRawSql', 'compile'];
        yield 'execute' => ['execute', 'execute'];
    }

    #[DataProvider('queryMethods')]
    public function testQueryRefusesWhereverABuilderRefuses(string $method, string $source): void
    {
        $query = self::throwsOf(Query::class, $method);
        $this->assertArrayHasKey('LogicException', $query, 'Query::' . $method);

        foreach (self::BUILDERS as $name => $builder) {
            $text = self::throwsOf($builder, $source)['LogicException'] ?? '';
            $this->assertStringStartsWith('When ', $text, $builder . '::' . $source);

            $clause = $name . ' when ' . substr($text, \strlen('When '));
            $this->assertMatchesRegularExpression(
                '/' . preg_quote($clause, '/') . '(?:;|$)/',
                $query['LogicException'],
                'Query::' . $method . ' lacks the condition of ' . $builder . '::' . $source,
            );
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function queryMethodNames(): iterable
    {
        foreach (self::queryMethods() as $name => [$method]) {
            yield $name => [$method];
        }
    }

    #[DataProvider('queryMethodNames')]
    public function testQueryDeclaresEveryTypeABuilderThrows(string $method): void
    {
        $query = self::throwsOf(Query::class, $method);

        foreach (self::BUILDERS as $builder) {
            foreach (array_keys(self::throwsOf($builder, $method)) as $type) {
                $this->assertArrayHasKey($type, $query, 'Query::' . $method . ' lacks @throws ' . $type . ' of ' . $builder);
            }
        }
    }

    // Outside execute(), whose types differ by kind of statement (only a Select
    // reads values back), every builder throws what Query declares: toRawSql()
    // adds the connection and the quoting to compile() for all four alike.
    /**
     * @return iterable<string, array{string}>
     */
    public static function queryMethodNamesButExecute(): iterable
    {
        foreach (self::queryMethodNames() as $name => [$method]) {
            if ($method !== 'execute') {
                yield $name => [$method];
            }
        }
    }

    #[DataProvider('queryMethodNamesButExecute')]
    public function testEveryBuilderDeclaresTheTypesQueryDeclares(string $method): void
    {
        $expected = array_keys(self::throwsOf(Query::class, $method));
        sort($expected);

        foreach (self::BUILDERS as $builder) {
            $actual = array_keys(self::throwsOf($builder, $method));
            sort($actual);
            $this->assertSame($expected, $actual, $builder . '::' . $method . ' @throws types');
        }
    }
}
