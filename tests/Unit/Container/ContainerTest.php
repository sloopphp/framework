<?php

declare(strict_types=1);

namespace Sloop\Tests\Unit\Container;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Sloop\Container\Container;
use Sloop\Container\ContainerException;
use Sloop\Container\EntryNotFoundException;
use Sloop\Tests\Support\ThrowsAssertions;

final class ContainerTest extends TestCase
{
    use ThrowsAssertions;

    private Container $container;

    protected function setUp(): void
    {
        $this->container = new Container();
    }

    // ---------------------------------------------------------------
    // PSR-11 compliance
    // ---------------------------------------------------------------

    public function testImplementsContainerInterface(): void
    {
        $this->assertInstanceOf(ContainerInterface::class, new Container());
    }

    // ---------------------------------------------------------------
    // bind
    // ---------------------------------------------------------------

    public function testBindResolvesClassName(): void
    {
        $this->container->bind(SimpleInterface::class, SimpleClass::class);

        $result = $this->container->get(SimpleInterface::class);

        $this->assertInstanceOf(SimpleClass::class, $result);
    }

    public function testBindReturnsNewInstanceEachTime(): void
    {
        $this->container->bind(SimpleInterface::class, SimpleClass::class);

        $a = $this->container->get(SimpleInterface::class);
        $b = $this->container->get(SimpleInterface::class);

        $this->assertNotSame($a, $b);
    }

    public function testBindResolvesClosure(): void
    {
        $this->container->bind(SimpleInterface::class, fn () => new SimpleClass());

        $result = $this->container->get(SimpleInterface::class);

        $this->assertInstanceOf(SimpleClass::class, $result);
    }

    public function testBindClosureReceivesContainer(): void
    {
        $obj = new SimpleClass();
        $this->container->instance(SimpleInterface::class, $obj);
        $this->container->bind('resolved', fn (Container $c) => $c->get(SimpleInterface::class));

        $this->assertSame($obj, $this->container->get('resolved'));
    }

    // ---------------------------------------------------------------
    // singleton
    // ---------------------------------------------------------------

    public function testSingletonReturnsSameInstance(): void
    {
        $this->container->singleton(SimpleInterface::class, SimpleClass::class);

        $a = $this->container->get(SimpleInterface::class);
        $b = $this->container->get(SimpleInterface::class);

        $this->assertSame($a, $b);
    }

    public function testSingletonWithClosureReturnsSameInstance(): void
    {
        $this->container->singleton(SimpleInterface::class, fn () => new SimpleClass());

        $a = $this->container->get(SimpleInterface::class);
        $b = $this->container->get(SimpleInterface::class);

        $this->assertSame($a, $b);
    }

    public function testSingletonClosureIsCalledOnlyOnce(): void
    {
        $counter = new class () {
            public int $value = 0;
        };
        $this->container->singleton(SimpleInterface::class, function () use ($counter) {
            $counter->value++;

            return new SimpleClass();
        });

        $this->container->get(SimpleInterface::class);
        $this->container->get(SimpleInterface::class);
        $this->container->get(SimpleInterface::class);

        $this->assertSame(1, $counter->value);
    }

    // ---------------------------------------------------------------
    // instance
    // ---------------------------------------------------------------

    public function testInstanceRegistersExistingObject(): void
    {
        $obj = new SimpleClass();
        $this->container->instance(SimpleInterface::class, $obj);

        $this->assertSame($obj, $this->container->get(SimpleInterface::class));
    }

    public function testInstanceRegistersScalarValue(): void
    {
        $this->container->instance('app.name', 'Sloop');

        $this->assertSame('Sloop', $this->container->get('app.name'));
    }

    public function testInstanceOverridesBinding(): void
    {
        $this->container->bind(SimpleInterface::class, SimpleClass::class);

        $obj = new SimpleClass();
        $this->container->instance(SimpleInterface::class, $obj);

        $this->assertSame($obj, $this->container->get(SimpleInterface::class));
    }

    public function testBindOverridesInstance(): void
    {
        $obj = new SimpleClass();
        $this->container->instance(SimpleInterface::class, $obj);
        $this->container->bind(SimpleInterface::class, SimpleClass::class);

        $result = $this->container->get(SimpleInterface::class);

        $this->assertNotSame($obj, $result);
        $this->assertInstanceOf(SimpleClass::class, $result);
    }

    public function testBindOverridesSingletonCache(): void
    {
        $this->container->singleton(SimpleInterface::class, SimpleClass::class);
        $cached = $this->container->get(SimpleInterface::class);

        $this->container->bind(SimpleInterface::class, SimpleClass::class);
        $result = $this->container->get(SimpleInterface::class);

        $this->assertNotSame($cached, $result);
    }

    public function testInstanceOverridesSingletonCache(): void
    {
        $this->container->singleton(SimpleInterface::class, SimpleClass::class);
        $this->container->get(SimpleInterface::class);

        $replacement = new SimpleClass();
        $this->container->instance(SimpleInterface::class, $replacement);

        $this->assertSame($replacement, $this->container->get(SimpleInterface::class));
    }

    public function testInstanceAcceptsNull(): void
    {
        $this->container->instance('nullable', null);

        $this->assertTrue($this->container->has('nullable'));
        $this->assertNull($this->container->get('nullable'));
    }

    // ---------------------------------------------------------------
    // has
    // ---------------------------------------------------------------

    public function testHasReturnsTrueForBinding(): void
    {
        $this->container->bind(SimpleInterface::class, SimpleClass::class);

        $this->assertTrue($this->container->has(SimpleInterface::class));
    }

    public function testHasReturnsTrueForInstance(): void
    {
        $this->container->instance('key', 'value');

        $this->assertTrue($this->container->has('key'));
    }

    public function testHasReturnsTrueForInstantiableClass(): void
    {
        $this->assertTrue($this->container->has(SimpleClass::class));
    }

    public function testHasReturnsFalseForAbstractClass(): void
    {
        $this->assertFalse($this->container->has(AbstractService::class));
    }

    public function testHasReturnsFalseForInterface(): void
    {
        $this->assertFalse($this->container->has(SimpleInterface::class));
    }

    public function testHasReturnsFalseForNonexistentClass(): void
    {
        $this->assertFalse($this->container->has('Nonexistent\\Class'));
    }

    // ---------------------------------------------------------------
    // Auto-wiring
    // ---------------------------------------------------------------

    public function testAutowireClassWithNoDependencies(): void
    {
        $result = $this->container->get(SimpleClass::class);

        $this->assertInstanceOf(SimpleClass::class, $result);
    }

    public function testAutowireClassWithDependency(): void
    {
        $result = $this->container->get(ClassWithDependency::class);

        $this->assertInstanceOf(ClassWithDependency::class, $result);
        $this->assertInstanceOf(SimpleClass::class, $result->dependency);
    }

    public function testAutowireClassWithInterfaceDependency(): void
    {
        $this->container->bind(SimpleInterface::class, SimpleClass::class);

        $result = $this->container->get(ClassWithInterfaceDependency::class);

        $this->assertInstanceOf(ClassWithInterfaceDependency::class, $result);
        $this->assertInstanceOf(SimpleClass::class, $result->dependency);
    }

    public function testAutowireClassWithDefaultParameter(): void
    {
        $result = $this->container->get(ClassWithDefault::class);

        $this->assertInstanceOf(ClassWithDefault::class, $result);
        $this->assertSame('default', $result->value);
    }

    public function testAutowireClassWithMultipleDependencies(): void
    {
        $result = $this->container->get(ClassWithMultipleDependencies::class);

        $this->assertInstanceOf(ClassWithMultipleDependencies::class, $result);
        $this->assertInstanceOf(SimpleClass::class, $result->simple);
        $this->assertInstanceOf(ClassWithNoConstructor::class, $result->noConstructor);
        $this->assertSame('fallback', $result->name);
    }

    public function testAutowireResolvesNestedDependencies(): void
    {
        $result = $this->container->get(ClassWithNestedDependency::class);

        $this->assertInstanceOf(ClassWithNestedDependency::class, $result);
        $this->assertInstanceOf(ClassWithDependency::class, $result->nested);
        $this->assertInstanceOf(SimpleClass::class, $result->nested->dependency);
    }

    public function testAutowireReturnsNewInstanceEachTime(): void
    {
        $a = $this->container->get(SimpleClass::class);
        $b = $this->container->get(SimpleClass::class);

        $this->assertNotSame($a, $b);
    }

    public function testAutowireNullableResolvesWhenAvailable(): void
    {
        $result = $this->container->get(ClassWithNullableDependency::class);

        $this->assertInstanceOf(ClassWithNullableDependency::class, $result);
        $this->assertInstanceOf(SimpleClass::class, $result->dependency);
    }

    public function testAutowireNullableFallsToDefaultWhenUnresolvable(): void
    {
        $result = $this->container->get(ClassWithNullableInterfaceDependency::class);

        $this->assertInstanceOf(ClassWithNullableInterfaceDependency::class, $result);
        $this->assertNull($result->dependency);
    }

    public function testAutowireNullableFallsToDefaultForUnboundAbstractClass(): void
    {
        $result = $this->container->get(ClassWithNullableAbstractDependency::class);

        $this->assertInstanceOf(ClassWithNullableAbstractDependency::class, $result);
        $this->assertNull($result->dependency);
    }

    /**
     * @return array<string, array{Closure(Container): void, class-string, string}>
     */
    public static function brokenOptionalDependencyProvider(): array
    {
        return [
            'a dependency of the dependency is missing' => [
                static function (Container $c): void {
                },
                ClassWithNullableBrokenDependency::class,
                'Cannot resolve ' . ClassWithInterfaceDependency::class . ': Entry not found: ' . SimpleInterface::class,
            ],
            'the dependency is bound to a class that does not exist' => [
                static function (Container $c): void {
                    $c->bind(SimpleClass::class, 'Nonexistent\\Concrete');
                },
                ClassWithNullableDependency::class,
                'Cannot resolve ' . SimpleClass::class . ': Entry not found: Nonexistent\\Concrete',
            ],
            'the closure binding of the dependency asks for a missing entry' => [
                static function (Container $c): void {
                    $c->bind(SimpleClass::class, static fn (Container $c): mixed => $c->get('Nonexistent\\Class'));
                },
                ClassWithNullableDependency::class,
                'Cannot resolve ' . SimpleClass::class . ': Entry not found: Nonexistent\\Class',
            ],
            'the interface is bound to a class whose dependency is missing' => [
                static function (Container $c): void {
                    $c->bind(SimpleInterface::class, ImplementationWithMissingDependency::class);
                },
                ClassWithNullableInterfaceDependency::class,
                'Cannot resolve ' . SimpleInterface::class . ': Entry is not instantiable: ' . AbstractService::class,
            ],
            'the dependency is a singleton whose dependency is missing' => [
                static function (Container $c): void {
                    $c->singleton(ClassWithInterfaceDependency::class, ClassWithInterfaceDependency::class);
                },
                ClassWithNullableBrokenDependency::class,
                'Cannot resolve ' . ClassWithInterfaceDependency::class . ': Entry not found: ' . SimpleInterface::class,
            ],
        ];
    }

    /**
     * @param Closure(Container): void $setup
     * @param class-string             $className
     */
    #[DataProvider('brokenOptionalDependencyProvider')]
    public function testAutowireThrowsWhenAnOptionalDependencyIsRegisteredOrAutowirableButFails(Closure $setup, string $className, string $message): void
    {
        $setup($this->container);

        $e = $this->assertThrows(
            ContainerException::class,
            fn () => $this->container->get($className),
        );

        $this->assertSame($message, $e->getMessage());
    }

    public function testAutowireUnionTypeWithoutDefaultThrows(): void
    {
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessageIsOrContains('Cannot resolve parameter $value in ' . ClassWithUnionType::class . '::__construct().');

        $this->container->get(ClassWithUnionType::class);
    }

    public function testAutowireClassWithNoConstructor(): void
    {
        $result = $this->container->get(ClassWithNoConstructor::class);

        $this->assertInstanceOf(ClassWithNoConstructor::class, $result);
    }

    // ---------------------------------------------------------------
    // Error cases
    // ---------------------------------------------------------------

    public function testGetThrowsForNonexistentEntry(): void
    {
        $this->expectException(EntryNotFoundException::class);
        $this->expectExceptionMessageIsOrContains('Entry not found: Nonexistent\Class');

        $this->container->get('Nonexistent\\Class');
    }

    public function testGetThrowsForAbstractClass(): void
    {
        $this->expectException(EntryNotFoundException::class);
        $this->expectExceptionMessageIsOrContains('Entry is not instantiable: ' . AbstractService::class);

        $this->container->get(AbstractService::class);
    }

    public function testGetThrowsForUnboundInterface(): void
    {
        $this->assertFalse($this->container->has(SimpleInterface::class));

        $this->expectException(EntryNotFoundException::class);
        $this->expectExceptionMessageIsOrContains('Entry not found: ' . SimpleInterface::class);

        $this->container->get(SimpleInterface::class);
    }

    /**
     * @return array<string, array{Closure(Container): void, string, string, class-string<\Throwable>, string}>
     */
    public static function knownEntryThatCannotBeResolvedProvider(): array
    {
        return [
            'a dependency is an unbound interface' => [
                static function (Container $c): void {
                },
                ClassWithInterfaceDependency::class,
                ClassWithInterfaceDependency::class,
                EntryNotFoundException::class,
                'Entry not found: ' . SimpleInterface::class,
            ],
            'a dependency is an abstract class' => [
                static function (Container $c): void {
                },
                ImplementationWithMissingDependency::class,
                ImplementationWithMissingDependency::class,
                EntryNotFoundException::class,
                'Entry is not instantiable: ' . AbstractService::class,
            ],
            'a dependency further down is missing' => [
                static function (Container $c): void {
                },
                ClassWithBrokenDependency::class,
                ClassWithInterfaceDependency::class,
                EntryNotFoundException::class,
                'Entry not found: ' . SimpleInterface::class,
            ],
            'it is bound to a class that does not exist' => [
                static function (Container $c): void {
                    $c->bind(SimpleInterface::class, 'Nonexistent\\Concrete');
                },
                SimpleInterface::class,
                SimpleInterface::class,
                EntryNotFoundException::class,
                'Entry not found: Nonexistent\\Concrete',
            ],
            'it is a singleton whose dependency is missing' => [
                static function (Container $c): void {
                    $c->singleton('service', ClassWithInterfaceDependency::class);
                },
                'service',
                'service',
                EntryNotFoundException::class,
                'Entry not found: ' . SimpleInterface::class,
            ],
            'its closure asks for an unknown entry' => [
                static function (Container $c): void {
                    $c->bind('service', static fn (Container $c): mixed => $c->get('unknown'));
                },
                'service',
                'service',
                EntryNotFoundException::class,
                'Entry not found: unknown',
            ],
            'its constructor asks the container for an unknown entry' => [
                static function (Container $c): void {
                    $c->instance(Container::class, $c);
                },
                ClassAskingTheContainer::class,
                ClassAskingTheContainer::class,
                EntryNotFoundException::class,
                'Entry not found: unknown',
            ],
            'its closure throws the not-found exception of another container' => [
                static function (Container $c): void {
                    $c->bind('service', static fn (): never => throw new ForeignNotFoundException('no such service'));
                },
                'service',
                'service',
                ForeignNotFoundException::class,
                'no such service',
            ],
            'its constructor throws the not-found exception of another container' => [
                static function (Container $c): void {
                },
                ClassWhoseConstructorThrowsForeignNotFound::class,
                ClassWhoseConstructorThrowsForeignNotFound::class,
                ForeignNotFoundException::class,
                'no such service',
            ],
        ];
    }

    /**
     * @param Closure(Container): void $setup
     * @param class-string<\Throwable> $cause
     */
    #[DataProvider('knownEntryThatCannotBeResolvedProvider')]
    public function testAnEntryHasReportsNeverEndsInANotFoundException(Closure $setup, string $id, string $unresolved, string $cause, string $causeMessage): void
    {
        $setup($this->container);
        $this->assertTrue($this->container->has($id));

        $e = $this->assertThrows(\Throwable::class, fn () => $this->container->get($id));

        $this->assertNotInstanceOf(NotFoundExceptionInterface::class, $e);
        $this->assertSame(ContainerException::class, $e::class);
        $this->assertSame('Cannot resolve ' . $unresolved . ': ' . $causeMessage, $e->getMessage());
        $this->assertSame(0, $e->getCode());

        $previous = $e->getPrevious();
        $this->assertNotNull($previous);
        $this->assertSame($cause, $previous::class);
        $this->assertSame($causeMessage, $previous->getMessage());
    }

    public function testAClosureCanFallBackWhenAnOptionalEntryIsUnknown(): void
    {
        $this->container->bind('service', static function (Container $c): mixed {
            try {
                return $c->get('unknown');
            } catch (NotFoundExceptionInterface) {
                return 'fallback';
            }
        });

        $this->assertSame('fallback', $this->container->get('service'));
    }

    public function testAnEntryResolvesOnceItsMissingDependencyIsBound(): void
    {
        $this->assertThrows(
            ContainerException::class,
            fn () => $this->container->get(ClassWithInterfaceDependency::class),
        );

        $this->container->bind(SimpleInterface::class, SimpleClass::class);

        $this->assertInstanceOf(ClassWithInterfaceDependency::class, $this->container->get(ClassWithInterfaceDependency::class));
    }

    public function testGetThrowsForCircularDependency(): void
    {
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessageIsOrContains('Circular dependency detected while resolving: ' . CircularA::class);

        $this->container->get(CircularA::class);
    }

    public function testGetThrowsForUnresolvableParameter(): void
    {
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessageIsOrContains('Cannot resolve parameter $required in ' . ClassWithUnresolvableParam::class . '::__construct().');

        $this->container->get(ClassWithUnresolvableParam::class);
    }

    public function testEntryNotFoundExceptionImplementsPsr(): void
    {
        $exception = new EntryNotFoundException('test');

        $this->assertInstanceOf(NotFoundExceptionInterface::class, $exception);
    }

    public function testContainerExceptionImplementsPsr(): void
    {
        $exception = new ContainerException('test');

        $this->assertInstanceOf(ContainerExceptionInterface::class, $exception);
    }

    public function testAReflectionExceptionFromTheConstructorPropagatesUnwrapped(): void
    {
        $e = $this->assertThrows(
            \ReflectionException::class,
            fn () => $this->container->get(ClassWhoseConstructorThrowsReflection::class),
        );

        $this->assertSame(\ReflectionException::class, $e::class);
        $this->assertSame('broken by the constructor', $e->getMessage());
        $this->assertNull($e->getPrevious());
    }

    public function testAReflectionExceptionFromTheConstructorOfADependencyPropagatesUnwrapped(): void
    {
        $e = $this->assertThrows(
            \ReflectionException::class,
            fn () => $this->container->get(ClassNeedingAThrowingConstructor::class),
        );

        $this->assertSame(\ReflectionException::class, $e::class);
        $this->assertSame('broken by the constructor', $e->getMessage());
        $this->assertNull($e->getPrevious());
    }

    public function testAReflectionExceptionFromABindingClosureResolvedAsADependencyPropagatesUnwrapped(): void
    {
        $this->container->bind(SimpleInterface::class, static function (): never {
            throw new \ReflectionException('broken by the binding');
        });

        $e = $this->assertThrows(
            \ReflectionException::class,
            fn () => $this->container->get(ClassWithInterfaceDependency::class),
        );

        $this->assertSame(\ReflectionException::class, $e::class);
        $this->assertSame('broken by the binding', $e->getMessage());
        $this->assertNull($e->getPrevious());
    }

    public function testResolvingAgainAfterAThrowingConstructorDoesNotReportACircularDependency(): void
    {
        $this->assertThrows(
            \ReflectionException::class,
            fn () => $this->container->get(ClassNeedingAThrowingConstructor::class),
        );

        $e = $this->assertThrows(
            \ReflectionException::class,
            fn () => $this->container->get(ClassNeedingAThrowingConstructor::class),
        );

        $this->assertSame(\ReflectionException::class, $e::class);
    }
}

// ---------------------------------------------------------------
// Test fixtures
// ---------------------------------------------------------------

interface SimpleInterface
{
}

abstract class AbstractService
{
}

class SimpleClass implements SimpleInterface
{
}

class ClassWithNoConstructor
{
}

readonly class ClassWithDependency
{
    public function __construct(
        public SimpleClass $dependency,
    ) {
    }
}

readonly class ClassWithMultipleDependencies
{
    public function __construct(
        public SimpleClass $simple,
        public ClassWithNoConstructor $noConstructor,
        public string $name = 'fallback',
    ) {
    }
}

readonly class ClassWithInterfaceDependency
{
    public function __construct(
        public SimpleInterface $dependency,
    ) {
    }
}

readonly class ClassWithDefault
{
    public function __construct(
        public string $value = 'default',
    ) {
    }
}

readonly class ClassWithNullableDependency
{
    public function __construct(
        public ?SimpleClass $dependency = null,
    ) {
    }
}

readonly class ClassWithNullableInterfaceDependency
{
    public function __construct(
        public ?SimpleInterface $dependency = null,
    ) {
    }
}

readonly class ClassWithNullableAbstractDependency
{
    public function __construct(
        public ?AbstractService $dependency = null,
    ) {
    }
}

readonly class ClassWithNullableBrokenDependency
{
    public function __construct(
        public ?ClassWithInterfaceDependency $dependency = null,
    ) {
    }
}

readonly class ClassWithBrokenDependency
{
    public function __construct(
        public ClassWithInterfaceDependency $dependency,
    ) {
    }
}

class ClassAskingTheContainer
{
    public function __construct(Container $container)
    {
        $container->get('unknown');
    }
}

class ForeignNotFoundException extends \RuntimeException implements NotFoundExceptionInterface
{
}

class ClassWhoseConstructorThrowsForeignNotFound
{
    public function __construct()
    {
        throw new ForeignNotFoundException('no such service');
    }
}

readonly class ImplementationWithMissingDependency implements SimpleInterface
{
    public function __construct(
        public AbstractService $dependency,
    ) {
    }
}

readonly class ClassWithUnionType
{
    public function __construct(
        public SimpleClass|string $value,
    ) {
    }
}

readonly class ClassWithNestedDependency
{
    public function __construct(
        public ClassWithDependency $nested,
    ) {
    }
}

readonly class ClassWithUnresolvableParam
{
    public function __construct(
        public string $required,
    ) {
    }
}

readonly class CircularA
{
    public function __construct(
        public CircularB $b,
    ) {
    }
}

readonly class CircularB
{
    public function __construct(
        public CircularA $a,
    ) {
    }
}

class ClassWhoseConstructorThrowsReflection
{
    public function __construct()
    {
        throw new \ReflectionException('broken by the constructor');
    }
}

readonly class ClassNeedingAThrowingConstructor
{
    public function __construct(
        public ClassWhoseConstructorThrowsReflection $dependency,
    ) {
    }
}
