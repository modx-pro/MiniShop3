<?php

namespace MiniShop3\Router;

/**
 * Route class
 *
 * Router stores the Route object itself (not a toArray() copy), so chained
 * middleware()/name()/replaceMiddlewares() calls affect the dispatched route (#1110).
 */
class Route
{
    protected $method;
    protected $pattern;
    protected $handler;

    /** @var array<int, string|object> Middleware instances or class-name strings */
    protected $middlewares = [];

    protected $name;

    public function __construct($method, string $pattern, $handler, array $middlewares = [])
    {
        $this->method = $method;
        $this->pattern = $pattern;
        $this->handler = $handler;
        $this->middlewares = $middlewares;
    }

    /**
     * Add middleware to route (appends to the current stack)
     *
     * The Router stores this object live, so chained calls apply to the
     * dispatched route (#1110). On an override the stack already contains
     * the inherited middleware of the replaced route (#1109).
     *
     * @param string|object|array $middleware Middleware instance(s) or class-name string(s)
     */
    public function middleware($middleware): self
    {
        if (is_array($middleware)) {
            $this->middlewares = array_merge($this->middlewares, $middleware);
        } else {
            $this->middlewares[] = $middleware;
        }

        return $this;
    }

    /**
     * Replace the WHOLE middleware stack — explicit opt-out from inherited protection (#1109).
     *
     * Unlike middleware(), this discards everything accumulated so far, including
     * middleware inherited from the overridden route and group middleware.
     * This is the only supported way to drop or swap the protection of a route;
     * a plain override keeps the inherited stack.
     *
     * @param array $middlewares Full replacement stack (instances or class-name strings)
     */
    public function replaceMiddlewares(array $middlewares): self
    {
        $this->middlewares = array_values($middlewares);

        return $this;
    }

    /**
     * Current middleware stack (inherited + appended)
     *
     * @return array
     */
    public function getMiddlewares(): array
    {
        return $this->middlewares;
    }

    /**
     * Set route name
     */
    public function name(string $name): self
    {
        $this->name = $name;
        return $this;
    }

    /**
     * Get route data array
     */
    public function toArray(): array
    {
        return [
            'method' => $this->method,
            'pattern' => $this->pattern,
            'handler' => $this->handler,
            'middlewares' => $this->middlewares,
            'name' => $this->name
        ];
    }
}
