<?php
declare(strict_types=1);

namespace App\Api;

/** Method + "/people/{id}/invite" → handler(ApiContext): array|Response. */
final class ApiRouter
{
    /** @var list<array{0:string,1:string,2:callable,3:bool}> */
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler, bool $public = false): void
    {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern) . '/?$#u';
        $this->routes[] = [strtoupper($method), $regex, $handler, $public];
    }

    public function get(string $pattern, callable $h): void { $this->add('GET', $pattern, $h); }
    public function post(string $pattern, callable $h): void { $this->add('POST', $pattern, $h); }
    public function publicGet(string $pattern, callable $h): void { $this->add('GET', $pattern, $h, true); }
    public function publicPost(string $pattern, callable $h): void { $this->add('POST', $pattern, $h, true); }

    /**
     * @return array{0:callable,1:array<string,string>,2:bool}|'method'|null
     */
    public function match(string $method, string $path): array|string|null
    {
        $pathMatched = false;
        foreach ($this->routes as [$m, $regex, $handler, $public]) {
            if (preg_match($regex, $path, $mm)) {
                if ($m === strtoupper($method)) {
                    return [$handler, array_filter($mm, 'is_string', ARRAY_FILTER_USE_KEY), $public];
                }
                $pathMatched = true;
            }
        }
        return $pathMatched ? 'method' : null;
    }
}
