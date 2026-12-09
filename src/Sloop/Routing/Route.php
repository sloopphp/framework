<?php

declare(strict_types=1);

namespace Sloop\Routing;

/**
 * A single route definition.
 *
 * Holds the HTTP method, URI pattern, controller class, action method,
 * optional name, and middleware stack for a route.
 */
final class Route
{
    /**
     * Route name for URL generation.
     *
     * @var string|null
     */
    public private(set) ?string $name = null;

    /**
     * Middleware class names for this route.
     *
     * @var list<string>
     */
    public private(set) array $middleware = [];

    /**
     * Compiled regex pattern for matching.
     *
     * @var string|null
     */
    private ?string $regex = null;

    /**
     * Parameter names extracted from the pattern.
     *
     * @var list<string>
     */
    private array $paramNames = [];

    /**
     * Create a new route.
     *
     * @param string $method     HTTP method
     * @param string $pattern    URI pattern
     * @param string $controller Controller class name
     * @param string $action     Action method name
     */
    public function __construct(/**
                                 * HTTP method (GET, POST, PUT, PATCH, DELETE).
                                 */
        public readonly string $method, /**
                                         * URI pattern (e.g., '/users/{id}').
                                         */
        public readonly string $pattern, /**
                                          * Controller class name.
                                          */
        public readonly string $controller, /**
                                             * Controller action method name.
                                             */
        public readonly string $action
    ) {
        $this->compilePattern();
    }

    /**
     * Set the route name.
     *
     * @param  string $name Route name
     * @return self
     */
    public function name(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    /**
     * Add middleware to this route.
     *
     * @param  string ...$middleware Middleware class names
     * @return self
     */
    public function middleware(string ...$middleware): self
    {
        foreach ($middleware as $m) {
            $this->middleware[] = $m;
        }

        return $this;
    }

    /**
     * Try to match this route against a request method and path.
     *
     * @param  string                     $method Request HTTP method
     * @param  string                     $path   Request URI path
     * @return array<string, string>|null Route parameters, or null if no match
     */
    public function match(string $method, string $path): ?array
    {
        if ($this->method !== $method) {
            return null;
        }

        return $this->matchPath($path);
    }

    /**
     * Try to match this route against a request path, whatever the method.
     *
     * @internal Used by Router to list the methods a path allows.
     *
     * @param  string                     $path Request URI path
     * @return array<string, string>|null Route parameters, or null if the path does not match
     */
    public function matchPath(string $path): ?array
    {
        if ($this->paramNames === []) {
            return $this->pattern === $path ? [] : null;
        }

        if ($this->regex === null || preg_match($this->regex, $path, $matches) !== 1) {
            return null;
        }

        $params = [];
        foreach ($this->paramNames as $i => $name) {
            $params[$name] = $matches[$i + 1];
        }

        return $params;
    }

    /**
     * Compile the URI pattern into a regex and extract parameter names.
     *
     * Static segments are quoted with preg_quote so that regex metacharacters
     * such as `.` match literally. Parameter placeholders (`{name}`) are
     * replaced with a non-slash capture group.
     *
     * @return void
     */
    private function compilePattern(): void
    {
        if (!str_contains($this->pattern, '{')) {
            return;
        }

        $segments = preg_split('/(\{\w+})/', $this->pattern, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($segments === false) {
            return;
        }

        $regex = '';
        foreach ($segments as $segment) {
            if (preg_match('/^\{(\w+)}$/', $segment, $matches) === 1) {
                $this->paramNames[] = $matches[1];
                $regex             .= '([^/]+)';
            } else {
                $regex .= preg_quote($segment, '#');
            }
        }

        $this->regex = '#^' . $regex . '$#';
    }
}
