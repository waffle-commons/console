<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Console\Command;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Commons\Console\Command\RouteCompileCommand;
use Waffle\Commons\Console\Input\ArgvInput;
use Waffle\Commons\Console\Output\NullOutput;
use Waffle\Commons\Contracts\Console\Enum\ExitCode;
use Waffle\Commons\Contracts\Routing\MatchedRoute;
use Waffle\Commons\Contracts\Routing\RouterInterface;
use WaffleTests\Commons\Console\AbstractTestCase;
use WaffleTests\Commons\Console\Command\Fixture\PlaceholderFixture;
use WaffleTests\Commons\Console\Command\Fixture\TrieNodeFixture;

#[CoversClass(RouteCompileCommand::class)]
#[AllowMockObjectsWithoutExpectations]
final class RouteCompileCommandTest extends AbstractTestCase
{
    private string $artifact = '';

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->artifact !== '' && is_file($this->artifact)) {
            @unlink($this->artifact);
        }
        parent::tearDown();
    }

    /**
     * @return list<MatchedRoute>
     */
    private function fixtureRoutes(): array
    {
        return [
            new MatchedRoute(
                className: 'App\\Controller\\Home',
                method: 'index',
                arguments: [],
                path: '/',
                name: 'home',
                methods: ['GET'],
            ),
            new MatchedRoute(
                className: 'App\\Controller\\User',
                method: 'show',
                arguments: ['id' => 'int'],
                path: '/users/{id}',
                name: 'users_show',
                methods: ['GET'],
            ),
        ];
    }

    public function testNameDescriptionAndSynopsis(): void
    {
        $router = $this->createStub(RouterInterface::class);
        $command = new RouteCompileCommand($router);

        static::assertSame('route:compile', $command->getName());
        static::assertNotEmpty($command->getDescription());
        static::assertNotEmpty($command->getHelp());
        static::assertStringContainsString('route:compile', $command->getSynopsis());
    }

    public function testWritesRouteListArtifactByDefault(): void
    {
        $router = $this->createMock(RouterInterface::class);
        $router->method('getRoutes')->willReturn($this->fixtureRoutes());

        $this->artifact = sys_get_temp_dir() . '/aot/routes_' . uniqid() . '.php';
        $command = new RouteCompileCommand($router);

        $input = new ArgvInput([$this->artifact]);
        $input->bindArgumentNames(['artifact-path']);
        $output = new NullOutput();

        $exit = $command->execute($input, $output);

        static::assertSame(ExitCode::SUCCESS->value, $exit);
        static::assertFileExists($this->artifact);

        // The artifact rehydrates to the exact route list (round-trip).
        /** @var mixed $rehydrated */
        $rehydrated = require $this->artifact;
        static::assertIsArray($rehydrated);
        static::assertCount(2, $rehydrated);
        static::assertContainsOnlyInstancesOf(MatchedRoute::class, $rehydrated);
    }

    public function testGeneratedArtifactRestrictsUnserializeToMatchedRoute(): void
    {
        // SEC-02 hardening: the emitted unserialize() call must scope
        // allowed_classes to MatchedRoute rather than accepting any class.
        $router = $this->createMock(RouterInterface::class);
        $router->method('getRoutes')->willReturn($this->fixtureRoutes());

        $this->artifact = sys_get_temp_dir() . '/aot/hardened_' . uniqid() . '.php';
        $command = new RouteCompileCommand($router);

        $input = new ArgvInput([$this->artifact]);
        $input->bindArgumentNames(['artifact-path']);
        $output = new NullOutput();

        $command->execute($input, $output);

        $contents = file_get_contents($this->artifact);
        static::assertIsString($contents);
        static::assertStringContainsString("'allowed_classes'", $contents);
        static::assertStringContainsString('MatchedRoute::class', $contents);
    }

    public function testUnserializeRestrictionRejectsForeignClasses(): void
    {
        // Proves the exact unserialize() shape RouteCompileCommand emits actually
        // rejects a class it never intended to carry (e.g. a tampered artifact),
        // rather than silently instantiating it.
        $hostile = base64_encode(serialize(new \stdClass()));

        $decoded = base64_decode($hostile, true);
        if ($decoded === false) {
            static::fail('Failed to decode the fixture payload.');
        }

        /** @var mixed $rehydrated */
        $rehydrated = unserialize($decoded, ['allowed_classes' => [MatchedRoute::class]]);

        static::assertNotInstanceOf(\stdClass::class, $rehydrated);
    }

    public function testUsesInjectedTrieCompilerWhenProvided(): void
    {
        $router = $this->createMock(RouterInterface::class);
        $router->method('getRoutes')->willReturn($this->fixtureRoutes());

        $this->artifact = sys_get_temp_dir() . '/aot/trie_' . uniqid() . '.php';

        // App-wired trie compiler: turns the route list into a plain trie array.
        $command = new RouteCompileCommand($router, static fn(array $routes): array => [
            'compiled' => true,
            'count' => count($routes),
        ]);

        $input = new ArgvInput([$this->artifact]);
        $input->bindArgumentNames(['artifact-path']);
        $output = new NullOutput();

        $exit = $command->execute($input, $output);

        static::assertSame(ExitCode::SUCCESS->value, $exit);
        /** @var mixed $rehydrated */
        $rehydrated = require $this->artifact;
        static::assertSame(['compiled' => true, 'count' => 2], $rehydrated);
    }

    public function testReportsConfigErrorWhenArtifactDirectoryCannotBeCreated(): void
    {
        // The parent of the artifact path is a regular FILE, so writeArtifact()'s
        // mkdir() fails and returns false — the command reports a CONFIG error.
        $router = $this->createMock(RouterInterface::class);
        $router->method('getRoutes')->willReturn($this->fixtureRoutes());

        $blocker = sys_get_temp_dir() . '/aot_route_blocker_' . uniqid();
        file_put_contents($blocker, 'x');
        $path = $blocker . '/nested/routes.trie.php';

        try {
            $command = new RouteCompileCommand($router);

            $input = new ArgvInput([$path]);
            $input->bindArgumentNames(['artifact-path']);
            $output = new NullOutput();

            // mkdir() emits a warning when its parent path is a file; the command's
            // own guard handles the failure, so the warning is expected and muted.
            $exit = @$command->execute($input, $output);

            static::assertSame(ExitCode::CONFIG->value, $exit);
            static::assertNotEmpty($output->errors());
            static::assertStringContainsString('route artifact', implode("\n", $output->errors()));
        } finally {
            @unlink($blocker);
        }
    }

    public function testReportsFailureWhenRouterThrows(): void
    {
        $router = $this->createMock(RouterInterface::class);
        $router->method('getRoutes')->willThrowException(new \RuntimeException('boom'));

        $this->artifact = sys_get_temp_dir() . '/aot/fail_' . uniqid() . '.php';
        $command = new RouteCompileCommand($router);

        $input = new ArgvInput([$this->artifact]);
        $input->bindArgumentNames(['artifact-path']);
        $output = new NullOutput();

        $exit = $command->execute($input, $output);

        static::assertSame(ExitCode::FAILURE->value, $exit);
        static::assertNotEmpty($output->errors());
    }

    public function testReplacesTheArtifactByRenameInsteadOfRewritingItInPlace(): void
    {
        // S-A08-03: a reader never sees a truncated artefact, so the old file is replaced (a new inode), not
        // truncated and rewritten.
        $router = $this->createStub(RouterInterface::class);
        $router->method('getRoutes')->willReturn($this->fixtureRoutes());

        $this->artifact = sys_get_temp_dir() . '/aot/atomic_' . uniqid() . '.php';
        if (!is_dir(dirname($this->artifact))) {
            mkdir(dirname($this->artifact), 0o775, true);
        }
        file_put_contents($this->artifact, '<?php return [];');
        clearstatcache();
        $before = fileinode($this->artifact);

        $input = new ArgvInput([$this->artifact]);
        $input->bindArgumentNames(['artifact-path']);
        $exit = new RouteCompileCommand($router)->execute($input, new NullOutput());

        clearstatcache();
        static::assertSame(ExitCode::SUCCESS->value, $exit);
        static::assertNotSame($before, fileinode($this->artifact));
    }

    public function testAFailedWriteLeavesThePreviousArtifactIntact(): void
    {
        $router = $this->createStub(RouterInterface::class);
        $router->method('getRoutes')->willReturn($this->fixtureRoutes());

        $directory = sys_get_temp_dir() . '/aot_ro_' . uniqid();
        mkdir($directory, 0o775, true);
        $artifact = $directory . '/routes.trie.php';
        file_put_contents($artifact, '<?php return [];');
        chmod($directory, 0o555);

        try {
            $input = new ArgvInput([$artifact]);
            $input->bindArgumentNames(['artifact-path']);
            $output = new NullOutput();
            $exit = new RouteCompileCommand($router)->execute($input, $output);

            static::assertSame(ExitCode::CONFIG->value, $exit);
            static::assertSame('<?php return [];', file_get_contents($artifact));
            static::assertSame([], glob($directory . '/*.tmp'));
        } finally {
            chmod($directory, 0o775);
            unlink($artifact);
            rmdir($directory);
        }
    }

    public function testATrieArtifactRehydratesItsWholeObjectGraph(): void
    {
        // A format-2 trie artifact holds a node graph (children and placeholders in private properties), not only
        // routes: every object must come back as itself, never as __PHP_Incomplete_Class.
        $router = $this->createStub(RouterInterface::class);
        $router->method('getRoutes')->willReturn($this->fixtureRoutes());

        $show = new MatchedRoute(
            className: 'App\\Controller\\User',
            method: 'show',
            arguments: [],
            path: '/users/{id}',
            name: 'users_show',
        );
        $this->artifact = sys_get_temp_dir() . '/aot/graph_' . uniqid() . '.php';
        $command = new RouteCompileCommand($router, static fn(): array => [
            'format' => 2,
            'root' => new TrieNodeFixture(static: [
                'users' => new TrieNodeFixture(dynamic: [
                    '{id}' => [
                        'placeholder' => new PlaceholderFixture('id'),
                        'node' => new TrieNodeFixture(routes: [['order' => 1, 'route' => $show]]),
                    ],
                ]),
            ]),
        ]);

        $input = new ArgvInput([$this->artifact]);
        $input->bindArgumentNames(['artifact-path']);
        static::assertSame(ExitCode::SUCCESS->value, $command->execute($input, new NullOutput()));

        /** @var array<string, object|int> $rehydrated */
        $rehydrated = require $this->artifact;
        static::assertSame(2, $rehydrated['format'] ?? null);
        $root = $rehydrated['root'] ?? null;
        static::assertInstanceOf(TrieNodeFixture::class, $root);
        $users = $root->child('users');
        static::assertInstanceOf(TrieNodeFixture::class, $users);
        static::assertInstanceOf(PlaceholderFixture::class, $users->placeholder('{id}'));
        $leaf = $users->child('{id}');
        static::assertInstanceOf(TrieNodeFixture::class, $leaf);
        static::assertSame('users_show', $leaf->firstRoute()?->name);
    }

    public function testTheArtifactAllowsExactlyTheClassesItHolds(): void
    {
        $router = $this->createStub(RouterInterface::class);
        $router->method('getRoutes')->willReturn($this->fixtureRoutes());

        $home = new MatchedRoute(
            className: 'App\\Controller\\Home',
            method: 'index',
            arguments: [],
            path: '/',
            name: 'home',
        );
        $this->artifact = sys_get_temp_dir() . '/aot/allowed_' . uniqid() . '.php';
        $command = new RouteCompileCommand($router, static fn(): array => [
            'format' => 2,
            'root' => new TrieNodeFixture(routes: [['order' => 0, 'route' => $home]]),
        ]);

        $input = new ArgvInput([$this->artifact]);
        $input->bindArgumentNames(['artifact-path']);
        $command->execute($input, new NullOutput());

        $contents = (string) file_get_contents($this->artifact);
        $match = [];
        static::assertSame(1, preg_match("/'allowed_classes' => \\[(.*)\\]\\]\\);/", $contents, $match));
        $allowed = array_map('trim', explode(',', $match[1] ?? ''));
        sort($allowed);
        static::assertSame(
            ['\\' . TrieNodeFixture::class . '::class', '\\' . MatchedRoute::class . '::class'],
            $allowed,
        );
    }

    public function testAnArtifactWithoutObjectsAllowsNoClass(): void
    {
        $router = $this->createStub(RouterInterface::class);
        $router->method('getRoutes')->willReturn([]);

        $this->artifact = sys_get_temp_dir() . '/aot/empty_' . uniqid() . '.php';
        $input = new ArgvInput([$this->artifact]);
        $input->bindArgumentNames(['artifact-path']);
        new RouteCompileCommand($router)->execute($input, new NullOutput());

        static::assertStringContainsString("'allowed_classes' => false", (string) file_get_contents($this->artifact));
        static::assertSame([], require $this->artifact);
    }

    public function testHonoursThePositionalPathOfACommandLine(): void
    {
        // As `bin/waffle route:compile <path>` passes it: raw argv, no names bound by the caller.
        $router = $this->createStub(RouterInterface::class);
        $router->method('getRoutes')->willReturn($this->fixtureRoutes());

        $this->artifact = sys_get_temp_dir() . '/aot/positional_' . uniqid() . '.php';
        $exit = new RouteCompileCommand($router)->execute(new ArgvInput([$this->artifact]), new NullOutput());

        static::assertSame(ExitCode::SUCCESS->value, $exit);
        static::assertFileExists($this->artifact);
    }

    public function testThePayloadTypesCarryNoMixed(): void
    {
        // M-console-ops-06: the trie payload is a string-keyed array of serialisable values, never `mixed`.
        $class = new \ReflectionClass(RouteCompileCommand::class);
        $constructor = $class->getConstructor();
        static::assertNotNull($constructor);

        static::assertStringNotContainsString('mixed', (string) $constructor->getDocComment());
        static::assertStringNotContainsString('mixed', (string) $class->getMethod('writeArtifact')->getDocComment());
    }
}
