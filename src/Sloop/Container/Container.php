<?php

declare(strict_types=1);

namespace Sloop\Container;

use Closure;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Dependency injection container with auto-wiring support.
 *
 * Implements PSR-11 ContainerInterface. Supports explicit bindings,
 * singletons, instance registration, and constructor auto-wiring.
 */
final class Container implements ContainerInterface
{
    /**
     * Registered bindings (class name or closure).
     *
     * @var array<string, array{resolver: Closure|string, shared: bool}>
     */
    private array $bindings = [];

    /**
     * Resolved singleton instances.
     *
     * @var array<string, mixed>
     */
    private array $instances = [];

    /**
     * Class names currently being resolved, for circular dependency detection.
     *
     * @var array<string, true>
     */
    private array $resolving = [];

    /**
     * Register a binding that creates a new instance on every resolution.
     *
     * @param  string         $id       Identifier (typically an interface or class name)
     * @param  Closure|string $resolver Closure or concrete class name
     * @return void
     */
    public function bind(string $id, Closure|string $resolver): void
    {
        $this->bindings[$id] = ['resolver' => $resolver, 'shared' => false];
        unset($this->instances[$id]);
    }

    /**
     * Register a binding that creates an instance only once and caches it.
     *
     * @param  string         $id       Identifier (typically an interface or class name)
     * @param  Closure|string $resolver Closure or concrete class name
     * @return void
     */
    public function singleton(string $id, Closure|string $resolver): void
    {
        $this->bindings[$id] = ['resolver' => $resolver, 'shared' => true];
        unset($this->instances[$id]);
    }

    /**
     * Register an existing instance in the container.
     *
     * @param  string $id       Identifier (typically an interface or class name)
     * @param  mixed  $instance The instance to register
     * @return void
     */
    public function instance(string $id, mixed $instance): void
    {
        $this->instances[$id] = $instance;
        unset($this->bindings[$id]);
    }

    /**
     * Resolve an entry from the container.
     *
     * Checks in order: registered instances, explicit bindings, then
     * falls back to auto-wiring via constructor reflection.
     *
     * A not-found exception is kept for an identifier has() answers false to,
     * as PSR-11 requires. One raised while a known entry is resolved, by a
     * missing dependency or by the constructor or closure that builds it, is
     * wrapped in a ContainerException whatever class it is. Any other
     * exception from a constructor or a closure propagates unchanged.
     *
     * @param  string                 $id Identifier of the entry to look for
     * @return mixed
     * @throws EntryNotFoundException If nothing is registered for the identifier and it is not an instantiable class
     * @throws ContainerException     If the entry is known but an entry it needs cannot be found, a constructor parameter cannot be resolved, or a circular dependency is detected
     */
    public function get(string $id): mixed
    {
        if (\array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }

        try {
            return isset($this->bindings[$id]) ? $this->resolveBinding($id) : $this->autowire($id);
        } catch (NotFoundExceptionInterface $e) {
            if (!$this->has($id)) {
                throw $e;
            }

            throw new ContainerException('Cannot resolve ' . $id . ': ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Check if the container can resolve the given identifier.
     *
     * Returns true if the identifier has a registered instance, binding,
     * or is an instantiable class. Note that a true return does not guarantee
     * get() will succeed — resolving the entry may still throw, but not a
     * NotFoundExceptionInterface, which PSR-11 keeps for an unknown identifier.
     *
     * @param  string $id Identifier of the entry to look for
     * @return bool
     */
    public function has(string $id): bool
    {
        if (\array_key_exists($id, $this->instances)) {
            return true;
        }

        if (isset($this->bindings[$id])) {
            return true;
        }

        return class_exists($id) && new ReflectionClass($id)->isInstantiable();
    }

    /**
     * Resolve an entry from an explicit binding.
     *
     * @param  string                 $id Identifier of the binding
     * @return mixed
     * @throws EntryNotFoundException If the concrete class does not exist or is not instantiable, a parameter of its constructor without a default value has a type the container cannot provide, or the closure asks for an unknown entry
     * @throws ContainerException     If a circular dependency is detected, a constructor parameter cannot be resolved, or resolving a dependency or an entry the closure asks for fails
     */
    private function resolveBinding(string $id): mixed
    {
        $binding  = $this->bindings[$id];
        $resolver = $binding['resolver'];

        if ($binding['shared'] && \array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }

        $instance = $resolver instanceof Closure
            ? $resolver($this)
            : $this->autowire($resolver);

        if ($binding['shared']) {
            $this->instances[$id] = $instance;
        }

        return $instance;
    }

    /**
     * Auto-wire a class by resolving its constructor dependencies.
     *
     * An exception thrown by the constructor propagates from here unchanged, a
     * ReflectionException included. One from the closure of a dependency's
     * binding has passed through get(), which wraps only a not-found one.
     *
     * @param  string                 $className Fully qualified class name
     * @return object
     * @throws EntryNotFoundException If the class does not exist or is not instantiable, or a parameter without a default value has a type the container cannot provide
     * @throws ContainerException     If a circular dependency is detected, a constructor parameter cannot be resolved, or resolving a dependency fails
     */
    private function autowire(string $className): object
    {
        if (!class_exists($className)) {
            throw new EntryNotFoundException(
                'Entry not found: ' . $className
            );
        }

        $reflection = new ReflectionClass($className);

        if (!$reflection->isInstantiable()) {
            throw new EntryNotFoundException(
                'Entry is not instantiable: ' . $className
            );
        }

        if (isset($this->resolving[$className])) {
            throw new ContainerException(
                'Circular dependency detected while resolving: ' . $className
            );
        }

        $this->resolving[$className] = true;

        try {
            $constructor = $reflection->getConstructor();

            if ($constructor === null) {
                return $reflection->newInstance();
            }

            $parameters = $constructor->getParameters();
            $args       = $this->resolveParameters($parameters, $className);

            return $reflection->newInstanceArgs($args);
        } finally {
            unset($this->resolving[$className]);
        }
    }

    /**
     * Resolve an array of constructor parameters.
     *
     * @param  array<int, ReflectionParameter> $parameters Constructor parameters
     * @param  string                          $className  Class being resolved (for error messages)
     * @return array<int, mixed>
     * @throws EntryNotFoundException          If a parameter without a default value has a type the container cannot provide
     * @throws ContainerException              If a parameter that is not a single class type has no default value, or resolving a dependency fails
     */
    private function resolveParameters(array $parameters, string $className): array
    {
        $args = [];

        foreach ($parameters as $param) {
            $args[] = $this->resolveParameter($param, $className);
        }

        return $args;
    }

    /**
     * Resolve a single constructor parameter.
     *
     * A class-typed parameter falls back to its default value only when the
     * container cannot provide its type at all: nothing is registered for it
     * and it is not an instantiable class. A type the container can provide
     * is resolved, and any failure while resolving it is thrown even when a
     * default value exists, so a missing dependency further down is not
     * silently replaced by the default.
     *
     * @param  ReflectionParameter    $param     Parameter to resolve
     * @param  string                 $className Class being resolved (for error messages)
     * @return mixed
     * @throws EntryNotFoundException If the parameter has no default value and the container cannot provide its type
     * @throws ContainerException     If the parameter is not a single class type and has no default value, or resolving a type the container can provide fails
     */
    private function resolveParameter(ReflectionParameter $param, string $className): mixed
    {
        $type = $param->getType();

        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
            $typeName = $type->getName();

            if (!$this->has($typeName) && $param->isDefaultValueAvailable()) {
                return $param->getDefaultValue();
            }

            return $this->get($typeName);
        }

        if ($param->isDefaultValueAvailable()) {
            return $param->getDefaultValue();
        }

        throw new ContainerException(
            'Cannot resolve parameter $' . $param->getName()
            . ' in ' . $className . '::__construct().'
        );
    }
}
