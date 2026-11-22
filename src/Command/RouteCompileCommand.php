<?php

declare(strict_types=1);

namespace Waffle\Commons\Console\Command;

use Closure;
use RuntimeException;
use Waffle\Commons\Console\Input\ArgvInput;
use Waffle\Commons\Contracts\Console\Enum\ExitCode;
use Waffle\Commons\Contracts\Console\Enum\Verbosity;
use Waffle\Commons\Contracts\Console\InputInterface;
use Waffle\Commons\Contracts\Console\OutputInterface;
use Waffle\Commons\Contracts\Routing\MatchedRoute;
use Waffle\Commons\Contracts\Routing\RouterInterface;
use Waffle\Commons\Utils\File\AtomicFile;

/**
 * `waffle route:compile` — serialises the discovered routing table to a build-time
 * cache artifact (AOT-02).
 *
 * The command boots the router (running attribute discovery via the existing
 * `RouteDiscoverer`/`RouteParser`), takes the priority-sorted `MatchedRoute` list
 * from {@see RouterInterface::getRoutes()}, and writes a PHP file the router
 * rehydrates at boot — skipping discovery entirely on the hot path.
 *
 * Perimeter note (RFC-019 / mago guard): this component depends only on the
 * routing **contracts**, never on the concrete `Waffle\Commons\Routing` package.
 * The concrete static-lookup-tree (`RouteTrie`) lives in routing, so producing
 * the trie array is delegated to an OPTIONAL build closure the application wires
 * (the app may reference `RouteTrie::build($routes)->toArray()`). When no closure
 * is injected the command falls back to serialising the route list itself — the
 * router rebuilds the trie from that list at boot, so behaviour is identical
 * either way (transparency + mandatory fallback).
 *
 * Default artifact path: `var/cache/routes.trie.php`. A positional argument
 * overrides it.
 */
final readonly class RouteCompileCommand extends AbstractCommand
{
    private const string DEFAULT_ARTIFACT = 'var/cache/routes.trie.php';

    /**
     * The trie as routing's `RouteTrie::toArray()` returns it (`format`, the layout version, and `root`, the
     * root node object): the command only serialises it, so it asks for string keys and serialisable values.
     *
     * @param (Closure(list<MatchedRoute>): array<string, object|array|scalar|null>)|null $trieCompiler
     *        Optional app-wired builder turning the route list into the trie's
     *        serialised array; null serialises the route list directly.
     */
    public function __construct(
        private RouterInterface $router,
        private ?Closure $trieCompiler = null,
    ) {}

    #[\Override]
    public function getName(): string
    {
        return 'route:compile';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Compiles the routing table to a build-time cache artifact (AOT-02).';
    }

    #[\Override]
    public function getSynopsis(): string
    {
        return 'route:compile [<artifact-path>]';
    }

    #[\Override]
    public function getHelp(): string
    {
        return (
            "Discovers every #[Route] via the router, then serialises the resulting\n"
            . "static lookup tree to a PHP artifact (default: var/cache/routes.trie.php)\n"
            . 'that the router rehydrates at boot to avoid runtime discovery.'
        );
    }

    #[\Override]
    public function execute(InputInterface $input, OutputInterface $output): int
    {
        // A command line holds its arguments by position: name the first one. Any other input already
        // carries its arguments by name.
        if ($input instanceof ArgvInput) {
            $input->bindArgumentNames(['artifact-path']);
        }

        $artifactPath = $input->getArgument('artifact-path') ?? self::DEFAULT_ARTIFACT;

        $output->write(sprintf('Compiling routes to "%s"… ', $artifactPath), Verbosity::NORMAL);

        try {
            $routes = $this->router->getRoutes();
            $payload = $this->trieCompiler !== null ? ($this->trieCompiler)($routes) : $routes;

            if (!$this->writeArtifact($artifactPath, $payload)) {
                $output->writeError(sprintf('Failed to write the route artifact to "%s".', $artifactPath));
                return ExitCode::CONFIG->value;
            }
        } catch (RuntimeException $e) {
            $output->writeError(sprintf('Route compilation failed: %s', $e->getMessage()));
            return ExitCode::FAILURE->value;
        }

        $output->writeLine(sprintf('done (%d route(s)).', count($routes)), Verbosity::NORMAL);
        return ExitCode::SUCCESS->value;
    }

    /**
     * Writes a PHP artifact that `return`s the rehydrated payload. The payload is
     * serialised (not `var_export()`ed) so the immutable `MatchedRoute` DTOs and
     * the trie's node objects round-trip exactly without a `__set_state()` hook.
     *
     * SEC-02 hardening: the emitted `unserialize()` call allows exactly the
     * classes the payload holds (a route list: `MatchedRoute`; a trie artifact:
     * its node, placeholder, pattern and route classes), collected here at build
     * time from the trusted producer (`RouterInterface::getRoutes()` or the
     * app-wired trie compiler), and nothing broader; a payload with no object
     * allows none. A class a tampered artifact adds stays incomplete.
     *
     * @param list<MatchedRoute>|array<string, object|array|scalar|null> $payload
     */
    private function writeArtifact(string $path, array $payload): bool
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            return false;
        }

        $classes = self::classesOf($payload);
        $allowed = $classes === []
            ? 'false'
            : '['
            . implode(', ', array_map(static fn(string $class): string => '\\' . $class . '::class', $classes))
            . ']';

        $encoded = base64_encode(serialize($payload));
        $source =
            "<?php\n\n"
            . "declare(strict_types=1);\n\n"
            . "// Generated by `waffle route:compile` (AOT-02). Do not edit by hand.\n"
            . "return \\unserialize(\\base64_decode('{$encoded}'), ['allowed_classes' => {$allowed}]);\n";

        // Whole or not at all: a reader never sees a truncated artefact.
        return AtomicFile::write($path, $source);
    }

    /**
     * Every class an object in the payload is an instance of, walking nested
     * arrays and every property (private and protected ones included), each
     * object once.
     *
     * @param array<array-key, object|array|scalar|null> $payload
     *
     * @return list<string>
     */
    private static function classesOf(array $payload): array
    {
        $classes = [];
        $seen = [];
        /** @var list<array> $pending */
        $pending = [$payload];
        while ($pending !== []) {
            $value = array_pop($pending);
            foreach (array_filter($value, is_array(...)) as $nested) {
                $pending[] = $nested;
            }

            foreach (array_filter($value, is_object(...)) as $object) {
                $id = spl_object_id($object);
                if ($seen[$id] ?? false) {
                    continue;
                }

                $seen[$id] = true;
                $classes[$object::class] = true;
                $pending[] = get_mangled_object_vars($object);
            }
        }

        $names = array_keys($classes);
        sort($names);

        return $names;
    }
}
