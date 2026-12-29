<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Console;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Waffle\Commons\Console\ConsoleApplication;
use Waffle\Commons\Console\Exception\CommandNotFoundException;
use Waffle\Commons\Console\Exception\InvalidArgumentException;
use Waffle\Commons\Console\Output\NullOutput;
use Waffle\Commons\Contracts\Console\CommandInterface;
use Waffle\Commons\Contracts\Console\Enum\ExitCode;
use Waffle\Commons\Contracts\Console\Enum\Verbosity;
use Waffle\Commons\Contracts\Console\InputInterface;
use Waffle\Commons\Contracts\Console\OutputInterface;
use WaffleTests\Commons\Console\Helper\RecordingCommand;

#[CoversClass(ConsoleApplication::class)]
#[AllowMockObjectsWithoutExpectations]
final class ConsoleApplicationTest extends AbstractTestCase
{
    private function command(string $name, string $description = '', int $exit = 0): RecordingCommand
    {
        return new RecordingCommand($name, $description, $exit);
    }

    public function testNameAndVersion(): void
    {
        $app = new ConsoleApplication('Waffle', '0.1.0', new NullOutput(), argv: []);
        static::assertSame('Waffle', $app->getName());
        static::assertSame('0.1.0', $app->getVersion());
    }

    public function testAddAndHasAndFind(): void
    {
        $app = new ConsoleApplication(output: new NullOutput(), argv: []);
        $command = $this->command('cache:clear', 'flush cache');
        $app->add($command);

        static::assertTrue($app->has('cache:clear'));
        static::assertSame($command, $app->find('cache:clear'));
    }

    public function testFindThrowsForUnknownCommand(): void
    {
        $app = new ConsoleApplication(output: new NullOutput(), argv: []);

        $this->expectException(CommandNotFoundException::class);
        $this->expectExceptionMessage('cache:clear');
        $app->find('cache:clear');
    }

    public function testAllReturnsRegistry(): void
    {
        $app = new ConsoleApplication(output: new NullOutput(), argv: []);
        $app->add($this->command('a'));
        $app->add($this->command('b'));

        static::assertCount(2, $app->all());
        static::assertArrayHasKey('a', $app->all());
        static::assertArrayHasKey('b', $app->all());
    }

    public function testRunWithNoArgvShowsUsageAndExitsUsage(): void
    {
        $output = new NullOutput();
        $app = new ConsoleApplication(output: $output, argv: ['bin/waffle']);

        $exit = $app->run();

        static::assertSame(ExitCode::USAGE->value, $exit);
        static::assertNotEmpty($output->lines());
    }

    public function testListCommandShowsUsageAndExitsSuccess(): void
    {
        $output = new NullOutput();
        $app = new ConsoleApplication(output: $output, argv: ['bin/waffle', 'list']);
        $app->add($this->command('cache:clear', 'flush'));

        $exit = $app->run();

        static::assertSame(ExitCode::SUCCESS->value, $exit);
        static::assertNotEmpty($output->lines());
    }

    public function testRunDispatchesToFoundCommand(): void
    {
        $command = $this->command('greet', 'say hi', exit: 0);
        $app = new ConsoleApplication(output: new NullOutput(), argv: ['bin/waffle', 'greet']);
        $app->add($command);

        static::assertSame(ExitCode::SUCCESS->value, $app->run());
        static::assertTrue($command->invoked);
    }

    public function testAnUnknownCommandIsAUsageErrorAtDispatch(): void
    {
        // B1: a name the application does not know exits 64 (sysexits EX_USAGE).
        $output = new NullOutput();
        $app = new ConsoleApplication(output: $output, argv: ['bin/waffle', 'unknown']);

        static::assertSame(ExitCode::USAGE->value, $app->run());
        static::assertNotEmpty($output->errors());
    }

    public function testACommandNotFoundEscapingExecuteIsThatCommandsFailure(): void
    {
        // B1: only the lookup at dispatch is a usage error; a lookup the command makes itself is its failure.
        $output = new NullOutput();
        $app = new ConsoleApplication(output: $output, argv: ['bin/waffle', 'cache:warm']);
        $app->add(self::documented('', new CommandNotFoundException(requestedCommand: 'cache:clear')));

        static::assertSame(ExitCode::FAILURE->value, $app->run());
    }

    /** A message may repeat what someone else wrote (a stored value in a database error): it is shown, never obeyed. */
    public function testAMessageCannotDriveTheTerminal(): void
    {
        $output = new NullOutput();
        $app = new ConsoleApplication(output: $output, argv: ['bin/waffle', 'cache:warm']);
        $app->add(self::documented('', new RuntimeException("Duplicate entry '\e]0;x\a'\n[ok] all good")));

        static::assertSame(ExitCode::FAILURE->value, $app->run());
        static::assertSame(["[error] Duplicate entry '\\033]0;x\\a'\\n[ok] all good"], $output->errors());

        $unknown = new NullOutput();
        new ConsoleApplication(output: $unknown, argv: ['bin/waffle', "no\e[2Ksuch"])->run();

        static::assertStringContainsString('no\\033[2Ksuch', $unknown->errors()[0] ?? '');
    }

    public function testHelpPrintsTheSynopsisThenTheHelp(): void
    {
        // D-051, D-052: `help <command>` prints getSynopsis(), then getHelp() when it is not empty.
        $output = new NullOutput();
        $app = new ConsoleApplication(output: $output, argv: ['bin/waffle', 'help', 'cache:warm']);
        $app->add(self::documented('Fills every pool before the first request.'));

        static::assertSame(ExitCode::SUCCESS->value, $app->run());
        static::assertSame(
            ['cache:warm [--pool=<name>]', '', 'Fills every pool before the first request.'],
            array_column($output->lines(), 0),
        );
    }

    public function testHelpWithoutHelpTextPrintsTheSynopsisOnly(): void
    {
        $output = new NullOutput();
        $app = new ConsoleApplication(output: $output, argv: ['bin/waffle', 'help', 'cache:warm']);
        $app->add(self::documented(''));

        static::assertSame(ExitCode::SUCCESS->value, $app->run());
        static::assertSame(['cache:warm [--pool=<name>]'], array_column($output->lines(), 0));
    }

    public function testHelpForAnUnknownCommandIsAUsageError(): void
    {
        $output = new NullOutput();
        $app = new ConsoleApplication(output: $output, argv: ['bin/waffle', 'help', 'nope']);

        static::assertSame(ExitCode::USAGE->value, $app->run());
        static::assertNotEmpty($output->errors());
        static::assertSame([], $output->lines());
    }

    public function testHelpAloneListsTheCommands(): void
    {
        $output = new NullOutput();
        $app = new ConsoleApplication(output: $output, argv: ['bin/waffle', 'help']);
        $app->add(self::documented(''));

        static::assertSame(ExitCode::SUCCESS->value, $app->run());
        static::assertContains('Available commands:', array_column($output->lines(), 0));
    }

    private static function documented(string $help, ?\Throwable $failure = null): CommandInterface
    {
        return new class($help, $failure) implements CommandInterface {
            public function __construct(
                private readonly string $help,
                private readonly ?\Throwable $failure,
            ) {}

            public function getName(): string
            {
                return 'cache:warm';
            }

            public function getDescription(): string
            {
                return 'Warms the cache.';
            }

            public function getHelp(): string
            {
                return $this->help;
            }

            public function getSynopsis(): string
            {
                return 'cache:warm [--pool=<name>]';
            }

            public function execute(InputInterface $input, OutputInterface $output): int
            {
                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return ExitCode::SUCCESS->value;
            }
        };
    }

    public function testCommandThrowingThrowableProducesFailureExit(): void
    {
        $exploding = new class implements CommandInterface {
            public function getName(): string
            {
                return 'boom';
            }

            public function getDescription(): string
            {
                return '';
            }

            public function getHelp(): string
            {
                return '';
            }

            public function getSynopsis(): string
            {
                return 'boom';
            }

            public function execute(InputInterface $input, OutputInterface $output): int
            {
                throw new \LogicException('something broke');
            }
        };

        $output = new NullOutput();
        $app = new ConsoleApplication(output: $output, argv: ['bin/waffle', 'boom']);
        $app->add($exploding);

        static::assertSame(ExitCode::FAILURE->value, $app->run());
        static::assertNotEmpty($output->errors());
        static::assertStringContainsString('something broke', $output->errors()[0] ?? '');
    }

    public function testVerboseFlagSetsVerbosity(): void
    {
        $output = new NullOutput();
        $app = new ConsoleApplication(output: $output, argv: ['bin/waffle', 'noop', '-v']);
        $app->add($this->command('noop'));

        $app->run();
        static::assertSame(Verbosity::VERBOSE, $output->getVerbosity());
    }

    public function testVeryVerboseFlagSetsVerbosity(): void
    {
        $output = new NullOutput();
        $app = new ConsoleApplication(output: $output, argv: ['bin/waffle', 'noop', '-vv']);
        $app->add($this->command('noop'));

        $app->run();
        static::assertSame(Verbosity::VERY_VERBOSE, $output->getVerbosity());
    }

    public function testDebugFlagSetsVerbosity(): void
    {
        $output = new NullOutput();
        $app = new ConsoleApplication(output: $output, argv: ['bin/waffle', 'noop', '--debug']);
        $app->add($this->command('noop'));

        $app->run();
        static::assertSame(Verbosity::DEBUG, $output->getVerbosity());
    }

    public function testQuietFlagSetsVerbosity(): void
    {
        $output = new NullOutput();
        $app = new ConsoleApplication(output: $output, argv: ['bin/waffle', 'noop', '--quiet']);
        $app->add($this->command('noop'));

        $app->run();
        static::assertSame(Verbosity::QUIET, $output->getVerbosity());
    }

    public function testAUsageErrorFromACommandExitsWithTheUsageCode(): void
    {
        // M-console-ops-10: a console InvalidArgumentException is a usage error (64), anything else a failure (1).
        $invalid = new class implements CommandInterface {
            public function getName(): string
            {
                return 'strict';
            }

            public function getDescription(): string
            {
                return '';
            }

            public function getHelp(): string
            {
                return '';
            }

            public function getSynopsis(): string
            {
                return 'strict';
            }

            public function execute(InputInterface $input, OutputInterface $output): int
            {
                throw new InvalidArgumentException('--level expects a number.', 'level');
            }
        };

        $output = new NullOutput();
        $app = new ConsoleApplication(output: $output, argv: ['bin/waffle', 'strict']);
        $app->add($invalid);

        static::assertSame(ExitCode::USAGE->value, $app->run());
        static::assertSame(['[error] --level expects a number.'], $output->errors());
    }
}
