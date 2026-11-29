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
        $counter        = new \stdClass();
        $counter->value = 0;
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
                'Entry not found: ' . SimpleInterface::class,
            ],
            'the dependency is bound to a class that does not exist' => [
                static function (Container $c): void {
                    $c->bind(SimpleClass::class, 'Nonexistent\\Concrete');
                },
                ClassWithNullableDependency::class,
                'Entry not found: Nonexistent\\Concrete',
            ],
            'the closure binding of the dependency asks for a missing entry' => [
                static function (Container $c): void {
                    $c->bind(SimpleClass::class, static fn (Container $c): mixed => $c->get('Nonexistent\\Class'));
                },
                ClassWithNullableDependency::class,
                'Entry not found: Nonexistent\\Class',
            ],
            'the interface is bound to a class whose dependency is missing' => [
                static function (Container $c): void {
                    $c->bind(SimpleInterface::class, ImplementationWithMissingDependency::class);
                },
                ClassWithNullableInterfaceDependency::class,
                'Entry is not instantiable: ' . AbstractService::class,
            ],
            'the dependency is a singleton whose dependency is missing' => [
                static function (Container $c): void {
                    $c->singleton(ClassWithInterfaceDependency::class, ClassWithInterfaceDependency::class);
                },
                ClassWithNullableBrokenDependency::class,
                'Entry not found: ' . SimpleInterface::class,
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
            EntryNotFoundException::class,
            fn () => $this->container->get($className),
        );

        $this->assertSame(EntryNotFoundException::class, $e::class);
        $this->assertSame($message, $e->getMessage());
    }

    public function testAutowireUnionTypeWithoutDefaultThrows(): void
    {
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessageIsOrContains('Cannot resolve parameter $value in ' . ClassWithUnionType::class . '::__construct().');

        $this->container->get(ClassWithUnionType::class);
    }

    public function testAutowireThrowsForUnboundInterfaceDependency(): void
    {
        $this->expectException(EntryNotFoundException::class);
        $this->expectExceptionMessageIsOrContains('Entry not found: ' . SimpleInterface::class);

        $this->container->get(ClassWithInterfaceDependency::class);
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
            fn () => $this->container->get(ClassNeedingSimpleInterface::class),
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

readonly class ClassNeedingSimpleInterface
{
    public function __construct(
        public SimpleInterface $dependency,
    ) {
    }
}
