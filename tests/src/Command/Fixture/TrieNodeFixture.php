<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Console\Command\Fixture;

use Waffle\Commons\Contracts\Routing\MatchedRoute;

/**
 * Stands in for routing's trie node: an object graph whose children (and their placeholders) sit in private
 * properties, the shape a format-2 `RouteTrie::toArray()` artifact holds under `root`.
 */
final class TrieNodeFixture
{
    /**
     * @param array<string, TrieNodeFixture> $static
     * @param array<string, array{placeholder: PlaceholderFixture, node: TrieNodeFixture}> $dynamic
     * @param list<array{order: int, route: MatchedRoute}> $routes
     */
    public function __construct(
        private readonly array $static = [],
        private readonly array $dynamic = [],
        private readonly array $routes = [],
    ) {}

    public function child(string $segment): ?self
    {
        return $this->static[$segment] ?? $this->dynamic[$segment]['node'] ?? null;
    }

    public function placeholder(string $segment): ?PlaceholderFixture
    {
        return $this->dynamic[$segment]['placeholder'] ?? null;
    }

    public function firstRoute(): ?MatchedRoute
    {
        return $this->routes[0]['route'] ?? null;
    }
}
