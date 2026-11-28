<?php
declare(strict_types=1);

namespace App\Api;

/** Method + "/people/{id}/invite" → handler(ApiContext): array|Response. */
final class ApiRouter
{
    /** @var list<array{0:string,1:string,2:callable}> */
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void
    {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern) . '/?$#u';
        $this->routes[] = [strtoupper($method), $regex, $handler];
    }

    public function get(string $pattern, callable $h): void { $this->add('GET', $pattern, $h); }
    public function post(string $pattern, callable $h): void { $this->add('POST', $pattern, $h); }

    /**
     * @return array{0:callable,1:array<string,string>}|'method'|null
     */
    public function match(string $method, string $path): array|string|null
    {
        $pathMatched = false;
        foreach ($this->routes as [$m, $regex, $handler]) {
            if (preg_match($regex, $path, $mm)) {
                if ($m === strtoupper($method)) {
                    return [$handler, array_filter($mm, 'is_string', ARRAY_FILTER_USE_KEY)];
                }
                $pathMatched = true;
            }
        }
        return $pathMatched ? 'method' : null;
    }
}
