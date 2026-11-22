<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Console\Compiler\Fixture;

use Waffle\Commons\Contracts\Container\ContainerInterface;

/**
 * Test stand-in for the kernel's `SecureContainer`: a decorator over the runtime container that implements the
 * container contract only (no `memoise()`, no `definitions` map) and checks each `get()` itself. It records the
 * ids it resolves, so a test can see that every resolution went through it.
 */
final class DecoratingContainer implements ContainerInterface
{
    /** @var list<string> */
    public private(set) array $resolved = [];

    public function __construct(
        private readonly ContainerInterface $inner,
    ) {}

    #[\Override]
    public function get(string $id): object
    {
        $this->resolved[] = $id;
        $service = [$this->inner->get($id)];
        if (!is_object($service[0])) {
            throw new \RuntimeException(sprintf('Service "%s" is not an object.', $id));
        }

        return $service[0];
    }

    #[\Override]
    public function has(string $id): bool
    {
        return $this->inner->has($id);
    }

    #[\Override]
    public function set(string $id, object|callable|string $concrete): void
    {
        $this->inner->set($id, $concrete);
    }

    #[\Override]
    public function reset(): void
    {
        $this->inner->reset();
    }
}
