<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Console\Command\Fixture;

/**
 * Stands in for routing's segment placeholder: a value object nested in the trie's dynamic children.
 */
final readonly class PlaceholderFixture
{
    public function __construct(
        public string $name,
    ) {}
}
