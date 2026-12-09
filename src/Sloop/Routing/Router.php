<?php

declare(strict_types=1);

namespace Sloop\Routing;

use LogicException;
use Sloop\Support\Arr;

/**
 * HTTP router with file-based route definitions.
 *
 * Supports individual route registration, resource() for CRUD routes,
 * route groups with shared middleware, and named routes.
 */
final class Router
{
    /**
     * Registered routes.
     *
     * @var list<Route>
     */
    public private(set) array $routes = [];

    /**
     * Middleware stack applied to routes registered within a group.
     *
     * @var list<string>
     */
    private array $groupMiddleware = [];

    /**
     * Prefix applied to routes registered within a group.
     *
     * @var string
     */
    private string $groupPrefix = '';

    /**
     * Methods the framework implements, in the order the Allow header lists them.
     *
     * When routing is reached, a request with any other method is answered
     * with 501 (RFC 9110 §9.1); the global middleware runs first and may
     * answer before that. OPTIONS is implemented but no route answers it, so
     * it gets the 405 with Allow on a path some route matches, and the 404 on
     * a path none matches.
     *
     * @internal Read by Application when it routes a request.
     *
     * @var list<string>
     */
    public const array METHOD_ORDER = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    /**
     * Default resource method to HTTP method/pattern mapping.
     *
     * @var array<string, array{string, string}>
     */
    private const array RESOURCE_MAP = [
        'index'  => ['GET', ''],
        'find'   => ['GET', '/{id}'],
        'create' => ['POST', ''],
        'update' => ['PUT', '/{id}'],
        'delete' => ['DELETE', '/{id}'],
    ];

    /**
     * Register a GET route.
     *
     * @param  string $pattern    URI pattern
     * @param  string $controller Controller class name
     * @param  string $action     Action method name
     * @return Route
     */
    public function get(string $pattern, string $controller, string $action): Route
    {
        return $this->addRoute('GET', $pattern, $controller, $action);
    }

    /**
     * Register a POST route.
     *
     * @param  string $pattern    URI pattern
     * @param  string $controller Controller class name
     * @param  string $action     Action method name
     * @return Route
     */
    public function post(string $pattern, string $controller, string $action): Route
    {
        return $this->addRoute('POST', $pattern, $controller, $action);
    }

    /**
     * Register a PUT route.
     *
     * @param  string $pattern    URI pattern
     * @param  string $controller Controller class name
     * @param  string $action     Action method name
     * @return Route
     */
    public function put(string $pattern, string $controller, string $action): Route
    {
        return $this->addRoute('PUT', $pattern, $controller, $action);
    }

    /**
     * Register a PATCH route.
     *
     * @param  string $pattern    URI pattern
     * @param  string $controller Controller class name
     * @param  string $action     Action method name
     * @return Route
     */
    public function patch(string $pattern, string $controller, string $action): Route
    {
        return $this->addRoute('PATCH', $pattern, $controller, $action);
    }

    /**
     * Register a DELETE route.
     *
     * @param  string $pattern    URI pattern
     * @param  string $controller Controller class name
     * @param  string $action     Action method name
     * @return Route
     */
    public function delete(string $pattern, string $controller, string $action): Route
    {
        return $this->addRoute('DELETE', $pattern, $controller, $action);
    }

    /**
     * Register CRUD resource routes for a controller.
     *
     * Registers index, find, create, update, delete by default.
     * Use the `only:` / `except:` arguments to limit which methods
     * are registered.
     *
     * @param  string       $pattern    Base URI pattern (e.g., '/users')
     * @param  string       $controller Controller class name
     * @param  list<string> $only       Only register these methods (empty = all)
     * @param  list<string> $except     Exclude these methods
     * @return RouteGroup
     */
    public function resource(
        string $pattern,
        string $controller,
        array $only = [],
        array $except = [],
    ): RouteGroup {
        $methods = array_keys(self::RESOURCE_MAP);

        if ($only !== []) {
            $methods = array_intersect($methods, $only);
        }

        if ($except !== []) {
            $methods = array_diff($methods, $except);
        }

        $baseName = trim($pattern, '/');
        $routes   = [];

        foreach ($methods as $method) {
            [$httpMethod, $suffix] = self::RESOURCE_MAP[$method];
            $route                 = $this->addRoute($httpMethod, $pattern . $suffix, $controller, $method);
            $route->name($baseName . '.' . $method);
            $routes[] = $route;
        }

        return new RouteGroup($routes);
    }

    /**
     * Register routes within a group sharing attributes.
     *
     * @param  array<string, mixed> $attributes Group attributes (middleware, prefix)
     * @param  callable             $callback   Callback receiving the router
     * @return void
     */
    public function group(array $attributes, callable $callback): void
    {
        $previousMiddleware = $this->groupMiddleware;
        $previousPrefix     = $this->groupPrefix;

        if (isset($attributes['middleware'])) {
            $middleware            = Arr::toStringList($attributes['middleware']);
            $this->groupMiddleware = array_merge($this->groupMiddleware, $middleware);
        }

        if (isset($attributes['prefix']) && \is_string($attributes['prefix'])) {
            $this->groupPrefix .= $attributes['prefix'];
        }

        try {
            $callback($this);
        } finally {
            $this->groupMiddleware = $previousMiddleware;
            $this->groupPrefix     = $previousPrefix;
        }
    }

    /**
     * Resolve a request to a matching route.
     *
     * Static routes are matched before parameterized routes
     * for predictable resolution order. HEAD is matched against the GET
     * routes, as no route can be registered for HEAD itself (RFC 9110 §9.1:
     * a general-purpose server supports both).
     *
     * @param  string                                   $method HTTP method
     * @param  string                                   $path   URI path
     * @return array{Route, array<string, string>}|null Route and params, or null
     */
    public function resolve(string $method, string $path): ?array
    {
        if ($method === 'HEAD') {
            $method = 'GET';
        }
        $parameterizedMatch = null;

        foreach ($this->routes as $route) {
            $params = $route->match($method, $path);
            if ($params === null) {
                continue;
            }

            if ($params === []) {
                return [$route, []];
            }

            $parameterizedMatch ??= [$route, $params];
        }

        return $parameterizedMatch;
    }

    /**
     * The methods some route answers on a path, for the Allow header of a 405.
     *
     * Every route whose path matches counts, whatever its method, and HEAD is
     * listed with GET as resolve() answers it. The methods come in a fixed
     * order, not the order of registration, so the header is the same however
     * the routes were declared.
     *
     * @internal Used by Application when no route answers the request.
     *
     * @param  string       $path URI path
     * @return list<string> Methods in the order of self::METHOD_ORDER; empty when no route matches the path
     */
    public function allowedMethods(string $path): array
    {
        $found = [];
        foreach ($this->routes as $route) {
            if ($route->matchPath($path) !== null) {
                $found[$route->method] = true;
            }
        }
        if (isset($found['GET'])) {
            $found['HEAD'] = true;
        }

        return array_values(array_filter(self::METHOD_ORDER, static fn (string $method): bool => isset($found[$method])));
    }

    /**
     * Find a route by name.
     *
     * @param  string         $name Route name
     * @return Route
     * @throws LogicException If the named route is not found
     */
    public function findByName(string $name): Route
    {
        foreach ($this->routes as $route) {
            if ($route->name === $name) {
                return $route;
            }
        }

        throw new LogicException('Route not found: ' . $name);
    }

    /**
     * Add a route to the collection.
     *
     * @param  string $method     HTTP method
     * @param  string $pattern    URI pattern
     * @param  string $controller Controller class name
     * @param  string $action     Action method name
     * @return Route
     */
    private function addRoute(string $method, string $pattern, string $controller, string $action): Route
    {
        $route = new Route($method, $this->groupPrefix . $pattern, $controller, $action);

        if ($this->groupMiddleware !== []) {
            $route->middleware(...$this->groupMiddleware);
        }

        $this->routes[] = $route;

        return $route;
    }
}
