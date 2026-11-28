<?php
declare(strict_types=1);

namespace App\Core;

/** Tiny lazy service container (singletons). */
final class Container
{
    /** @var array<string, callable(Container): mixed> */
    private array $factories = [];
    /** @var array<string, mixed> */
    private array $instances = [];

    public function set(string $id, callable $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->instances[$id]);
    }

    public function has(string $id): bool
    {
        return isset($this->factories[$id]) || array_key_exists($id, $this->instances);
    }

    /**
     * @template T of object
     * @param class-string<T>|string $id
     * @return T|mixed
     */
    public function get(string $id): mixed
    {
        if (array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }
        if (!isset($this->factories[$id])) {
            throw new \LogicException("Service not registered: {$id}");
        }
        return $this->instances[$id] = ($this->factories[$id])($this);
    }
}
