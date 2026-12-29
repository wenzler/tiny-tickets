<?php

declare(strict_types=1);

namespace TinyTickets\Core;

/**
 * Small regex router for /api routes. Handlers receive (Request, params[]) and
 * return a Response.
 */
final class Router
{
    /** @var array<int, array{method:string, regex:string, handler:callable}> */
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void
    {
        $method = strtoupper($method);
        $regex = $this->compilePattern($pattern);
        $this->routes[] = [
            'method' => $method,
            'regex' => $regex,
            'handler' => $handler,
        ];
    }

    public function has(string $method, string $pattern): bool
    {
        $method = strtoupper($method);
        $regex = $this->compilePattern($pattern);
        foreach ($this->routes as $route) {
            if ($route['method'] === $method && $route['regex'] === $regex) {
                return true;
            }
        }
        return false;
    }

    private function compilePattern(string $pattern): string
    {
        $quoted = preg_quote($pattern, '#');
        $regex = preg_replace('#\\\\\{([a-zA-Z_][a-zA-Z0-9_]*)\\\\\}#', '(?P<$1>[^/]+)', $quoted);
        return '#^' . $regex . '$#';
    }

    public function get(string $pattern, callable $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    public function patch(string $pattern, callable $handler): void
    {
        $this->add('PATCH', $pattern, $handler);
    }

    public function delete(string $pattern, callable $handler): void
    {
        $this->add('DELETE', $pattern, $handler);
    }

    public function put(string $pattern, callable $handler): void
    {
        $this->add('PUT', $pattern, $handler);
    }

    public function dispatch(Request $request): Response
    {
        $pathMatched = false;
        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $request->path, $matches) !== 1) {
                continue;
            }
            $pathMatched = true;
            if ($route['method'] !== $request->method) {
                continue;
            }
            $params = [];
            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = $value;
                }
            }
            $response = ($route['handler'])($request, $params);
            if (!$response instanceof Response) {
                throw new \RuntimeException('Route handlers must return a Response.');
            }
            return $response;
        }

        if ($pathMatched) {
            throw new HttpException(405, 'method_not_allowed', 'This HTTP method is not allowed for this endpoint.');
        }
        throw HttpException::notFound('The requested API endpoint does not exist.', 'endpoint_not_found');
    }
}
