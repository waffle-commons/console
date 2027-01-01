<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Console\Command;

use Error;
use Exception;
use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Commons\Console\Command\CacheClearCommand;
use Waffle\Commons\Console\Command\ContainerCompileCommand;
use Waffle\Commons\Console\Command\DataWarmupCommand;
use Waffle\Commons\Console\Command\MigrateCommand;
use Waffle\Commons\Console\Command\MigrationRollbackCommand;
use Waffle\Commons\Console\Command\MigrationStatusCommand;
use Waffle\Commons\Console\Command\QueueFailedCommand;
use Waffle\Commons\Console\Command\RouteCompileCommand;
use Waffle\Commons\Console\ConsoleApplication;
use Waffle\Commons\Console\Input\ArgvInput;
use Waffle\Commons\Console\Output\NullOutput;
use Waffle\Commons\Contracts\Cache\CacheInterface;
use Waffle\Commons\Contracts\Cache\Exception\CacheExceptionInterface;
use Waffle\Commons\Contracts\Console\CommandInterface;
use Waffle\Commons\Contracts\Console\Enum\ExitCode;
use Waffle\Commons\Contracts\Container\CompilableContainerInterface;
use Waffle\Commons\Contracts\Container\Exception\ContainerExceptionInterface;
use Waffle\Commons\Contracts\Data\Exception\DatabaseExceptionInterface;
use Waffle\Commons\Contracts\Data\Migration\MigrationRunnerInterface;
use Waffle\Commons\Contracts\Data\Warmup\DataWarmerInterface;
use Waffle\Commons\Contracts\Queue\Exception\QueueExceptionInterface;
use Waffle\Commons\Contracts\Queue\FailedMessageStoreInterface;
use Waffle\Commons\Contracts\Routing\RouterInterface;
use Waffle\Commons\Contracts\Service\ResettableInterface;
use WaffleTests\Commons\Console\AbstractTestCase;

/**
 * M-console-ops-10 (b): a command catches only the failures of its collaborators (their contract's exception,
 * or a runtime exception) and reports them with its own prefix. An engine error is a bug, not a failure the
 * command can report better: it reaches the application's single handler, which prints `[error] <message>`
 * and exits 1, after the command's own `finally` cleanup.
 */
#[CoversClass(MigrateCommand::class)]
#[CoversClass(MigrationRollbackCommand::class)]
#[CoversClass(MigrationStatusCommand::class)]
#[CoversClass(QueueFailedCommand::class)]
#[CoversClass(DataWarmupCommand::class)]
#[CoversClass(CacheClearCommand::class)]
#[CoversClass(RouteCompileCommand::class)]
#[CoversClass(ContainerCompileCommand::class)]
final class CommandFailureTest extends AbstractTestCase
{
    /** A message that repeats a stored value, which tries to rewrite the line and to add one; and what is printed. */
    private const string HOSTILE = "log locked by '\r\e[2K'\n[ok] all good";
    private const string SHOWN = "log locked by '\\r\\033[2K'\\n[ok] all good";

    public function testAnEngineErrorReachesTheApplicationFromEveryCommand(): void
    {
        foreach ($this->commandsThatHitAnError() as $command) {
            $output = new NullOutput();
            $app = new ConsoleApplication(output: $output, argv: ['waffle', $command->getName()]);
            $app->add($command);

            static::assertSame(ExitCode::FAILURE->value, $app->run(), $command->getName());
            static::assertSame(['[error] bug'], $output->errors(), $command->getName());
        }
    }

    /** @deprecated since 0.1.0-beta8: tests the deprecated compile commands; removed with them in 1.0.0-RC1 */
    public function testAnEngineErrorReachesTheApplicationFromTheCompileCommands(): void
    {
        $router = $this->createStub(RouterInterface::class);
        $router->method('getRoutes')->willThrowException(new Error('bug'));

        foreach ([
            new RouteCompileCommand($router),
            new ContainerCompileCommand(new FailingDefinitionsContainer(new Error('bug'))),
        ] as $command) {
            $output = new NullOutput();
            $app = new ConsoleApplication(output: $output, argv: ['waffle', $command->getName()]);
            $app->add($command);

            static::assertSame(ExitCode::FAILURE->value, $app->run(), $command->getName());
            static::assertSame(['[error] bug'], array_slice($output->errors(), 1), $command->getName());
        }
    }

    public function testTheMigrationCommandsStillResetThePoolOnAnEngineError(): void
    {
        $runner = $this->createStub(MigrationRunnerInterface::class);
        $runner->method('run')->willThrowException(new Error('bug'));
        $runner->method('rollback')->willThrowException(new Error('bug'));
        $runner->method('status')->willThrowException(new Error('bug'));

        foreach (['migrate', 'rollback', 'status'] as $which) {
            $pool = $this->createMock(ResettableInterface::class);
            $pool->expects($this->once())->method('reset');
            $command = match ($which) {
                'migrate' => new MigrateCommand($runner, $pool),
                'rollback' => new MigrationRollbackCommand($runner, $pool),
                'status' => new MigrationStatusCommand($runner, $pool),
            };

            $output = new NullOutput();
            $app = new ConsoleApplication(output: $output, argv: ['waffle', $command->getName()]);
            $app->add($command);

            static::assertSame(ExitCode::FAILURE->value, $app->run(), $which);
            static::assertSame(['[error] bug'], $output->errors(), $which);
        }
    }

    public function testAContractFailureKeepsTheCommandsOwnMessage(): void
    {
        $runner = $this->createStub(MigrationRunnerInterface::class);
        $runner->method('run')->willThrowException(new ContractDatabaseFailure(self::HOSTILE));
        $runner->method('rollback')->willThrowException(new ContractDatabaseFailure(self::HOSTILE));
        $runner->method('status')->willThrowException(new ContractDatabaseFailure(self::HOSTILE));
        $pool = $this->createStub(ResettableInterface::class);
        $warmer = $this->createStub(DataWarmerInterface::class);
        $warmer->method('warmUp')->willThrowException(new ContractDatabaseFailure(self::HOSTILE));
        $store = $this->createStub(FailedMessageStoreInterface::class);
        $store->method('list')->willThrowException(new ContractQueueFailure(self::HOSTILE));
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('clear')->willThrowException(new ContractCacheFailure(self::HOSTILE));

        $expected = [
            '[db:migrate] ' . self::SHOWN => new MigrateCommand($runner, $pool),
            '[db:rollback] ' . self::SHOWN => new MigrationRollbackCommand($runner, $pool),
            '[db:status] ' . self::SHOWN => new MigrationStatusCommand($runner, $pool),
            '[data:warmup] ' . self::SHOWN => new DataWarmupCommand([$warmer]),
            '[queue:failed] ' . self::SHOWN => new QueueFailedCommand($store),
            'Cache backend failed: ' . self::SHOWN => new CacheClearCommand($cache),
        ];
        foreach ($expected as $message => $command) {
            $output = new NullOutput();

            static::assertSame(ExitCode::FAILURE->value, $command->execute(new ArgvInput([]), $output), $message);
            static::assertSame([$message], $output->errors());
        }
    }

    /** @deprecated since 0.1.0-beta8: tests the deprecated container:compile; removed with it in 1.0.0-RC1 */
    public function testAContainerFailureKeepsTheCompilersMessage(): void
    {
        $output = new NullOutput();
        $command = new ContainerCompileCommand(new FailingDefinitionsContainer(
            new ContractContainerFailure(self::HOSTILE),
        ));

        static::assertSame(ExitCode::FAILURE->value, $command->execute(new ArgvInput([]), $output));
        static::assertSame(['Container compilation failed: ' . self::SHOWN], array_slice($output->errors(), 1));
    }

    /**
     * @return list<CommandInterface>
     */
    private function commandsThatHitAnError(): array
    {
        $runner = $this->createStub(MigrationRunnerInterface::class);
        $runner->method('run')->willThrowException(new Error('bug'));
        $runner->method('rollback')->willThrowException(new Error('bug'));
        $runner->method('status')->willThrowException(new Error('bug'));
        $pool = $this->createStub(ResettableInterface::class);
        $warmer = $this->createStub(DataWarmerInterface::class);
        $warmer->method('warmUp')->willThrowException(new Error('bug'));
        $store = $this->createStub(FailedMessageStoreInterface::class);
        $store->method('list')->willThrowException(new Error('bug'));
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('clear')->willThrowException(new Error('bug'));

        return [
            new MigrateCommand($runner, $pool),
            new MigrationRollbackCommand($runner, $pool),
            new MigrationStatusCommand($runner, $pool),
            new QueueFailedCommand($store),
            new DataWarmupCommand([$warmer]),
            new CacheClearCommand($cache),
        ];
    }
}

/**
 * A container whose class definitions cannot be read: classDefinitions() throws what it is given.
 */
final class FailingDefinitionsContainer implements CompilableContainerInterface
{
    public function __construct(
        private readonly Error|Exception $failure,
    ) {}

    /**
     * @return array<string, string>
     */
    #[\Override]
    public function classDefinitions(): array
    {
        throw $this->failure;
    }

    #[\Override]
    public function get(string $id): object
    {
        throw $this->failure;
    }

    #[\Override]
    public function has(string $id): bool
    {
        return false;
    }

    #[\Override]
    public function set(string $id, object|string $concrete): void {}

    #[\Override]
    public function reset(): void {}
}

/**
 * A persistence failure that implements the contract only, not an SPL runtime exception.
 */
final class ContractDatabaseFailure extends Exception implements DatabaseExceptionInterface
{
    #[\Override]
    public function getSqlState(): ?string
    {
        return null;
    }
}

/**
 * A queue failure that implements the contract only.
 */
final class ContractQueueFailure extends Exception implements QueueExceptionInterface {}

/**
 * A cache failure that implements the contract only.
 */
final class ContractCacheFailure extends Exception implements CacheExceptionInterface {}

/**
 * A container failure that implements the contract only.
 */
final class ContractContainerFailure extends Exception implements ContainerExceptionInterface {}
