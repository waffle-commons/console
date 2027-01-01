<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Console\Command;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Waffle\Commons\Console\Command\QueueFailedCommand;
use Waffle\Commons\Console\Input\ArgvInput;
use Waffle\Commons\Console\Output\NullOutput;
use Waffle\Commons\Console\Queue\FailedListOptions;
use Waffle\Commons\Contracts\Console\Enum\ExitCode;
use Waffle\Commons\Contracts\Queue\Envelope;
use Waffle\Commons\Contracts\Queue\FailedMessage;
use Waffle\Commons\Contracts\Queue\FailedMessageStoreInterface;
use Waffle\Commons\Contracts\Queue\MessageInterface;
use WaffleTests\Commons\Console\AbstractTestCase;

use function array_column;

#[CoversClass(QueueFailedCommand::class)]
#[CoversClass(FailedListOptions::class)]
final class QueueFailedCommandTest extends AbstractTestCase
{
    public function testNameDescriptionHelpAndSynopsis(): void
    {
        $command = new QueueFailedCommand(self::store());

        static::assertSame('queue:failed', $command->getName());
        static::assertNotEmpty($command->getDescription());
        static::assertStringContainsString('--purge', $command->getHelp());
        static::assertStringContainsString('--remove=<id>', $command->getSynopsis());
    }

    /**
     * The dead letters are listed oldest first, without their payload: the secret a message carries never
     * reaches the console.
     */
    public function testListsTheDeadLettersWithoutTheirPayload(): void
    {
        $store = self::store(self::failed('msg-1', 'Timeout'), self::failed('msg-22', 'SMTP refused'));
        $output = new NullOutput();

        $exit = new QueueFailedCommand($store)->execute(new ArgvInput([]), $output);

        static::assertSame(ExitCode::SUCCESS->value, $exit);
        $lines = array_map(static fn(array $line): string => $line[0], $output->lines());
        static::assertCount(4, $lines);
        static::assertMatchesRegularExpression(
            '/^ID {6}QUEUE {3}MESSAGE +ATTEMPTS  FAILED AT {12}REASON$/',
            $lines[0] ?? '',
        );
        static::assertMatchesRegularExpression(
            '/^msg-1 {3}emails  ' . preg_quote(SendReport::class, '/') . '  3 {9}2026-11-21 05:00:00  Timeout$/',
            $lines[1] ?? '',
        );
        static::assertStringStartsWith('msg-22  emails  ', $lines[2] ?? '');
        static::assertSame(
            '2 dead letter(s) listed. Remove one with --remove=<id>, or all of these with --purge.',
            $lines[3] ?? '',
        );
        static::assertStringNotContainsString('s3cret', implode("\n", $lines));
        static::assertSame([], $store->removed);
    }

    /** A reason repeats a handler's exception message, which can repeat what a job carried. */
    public function testATerminalSequenceInADeadLetterIsShownAndNeverSent(): void
    {
        $output = new NullOutput();

        new QueueFailedCommand(self::store(self::failed("msg-1\r", "\e]0;x\a\rmsg-2  refunded\n")))->execute(
            new ArgvInput([]),
            $output,
        );

        $row = $output->lines()[1][0] ?? '';
        static::assertStringStartsWith('msg-1\\r  emails  ', $row);
        static::assertStringEndsWith('  \\033]0;x\\a\\rmsg-2  refunded\\n', $row);
    }

    public function testAStoreFailureIsPrintedWithoutItsControlCharacters(): void
    {
        $output = new NullOutput();
        $store = $this->createStub(FailedMessageStoreInterface::class);
        $store->method('list')->willThrowException(new RuntimeException("Redis is down\r\e[2K"));

        new QueueFailedCommand($store)->execute(new ArgvInput([]), $output);

        static::assertSame(['[queue:failed] Redis is down\\r\\033[2K'], $output->errors());
    }

    public function testRemovesOneDeadLetterById(): void
    {
        $store = self::store(self::failed('msg-1', 'Timeout'));
        $output = new NullOutput();

        $exit = new QueueFailedCommand($store)->execute(new ArgvInput(['--remove=msg-1']), $output);

        static::assertSame(ExitCode::SUCCESS->value, $exit);
        static::assertSame(['msg-1'], $store->removed);
        static::assertSame(['Dead letter msg-1 removed, if the store held it.'], array_column($output->lines(), 0));
    }

    public function testPurgesTheDeadLettersItLists(): void
    {
        $store = self::store(self::failed('msg-1', 'a'), self::failed('msg-2', 'b'), self::failed('msg-3', 'c'));
        $output = new NullOutput();

        $exit = new QueueFailedCommand($store)->execute(new ArgvInput(['--purge', '--limit=2']), $output);

        static::assertSame(ExitCode::SUCCESS->value, $exit);
        static::assertSame(['msg-1', 'msg-2'], $store->removed);
        static::assertSame(['2 dead letter(s) removed.'], array_column($output->lines(), 0));
    }

    /**
     * The verbosity flags the application reads are passed on to every command: they are accepted here.
     *
     * @return iterable<string, array{list<string>}>
     */
    public static function verbosityFlags(): iterable
    {
        foreach (['-v', '-vv', '-vvv', '--verbose', '--very-verbose', '--debug', '--quiet'] as $flag) {
            yield $flag => [[$flag]];
        }

        yield 'with a purge' => [['--purge', '-v']];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('verbosityFlags')]
    public function testAcceptsTheApplicationsVerbosityFlags(array $arguments): void
    {
        $output = new NullOutput();

        $exit = new QueueFailedCommand(self::store())->execute(new ArgvInput($arguments), $output);

        static::assertSame(ExitCode::SUCCESS->value, $exit);
        static::assertSame([], $output->errors());
    }

    public function testAnEmptyStoreIsReported(): void
    {
        $output = new NullOutput();

        $exit = new QueueFailedCommand(self::store())->execute(new ArgvInput([]), $output);

        static::assertSame(ExitCode::SUCCESS->value, $exit);
        static::assertSame(['No dead letter.'], array_column($output->lines(), 0));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function invalidOptions(): iterable
    {
        yield 'a limit that is not a number' => [['--limit=many'], '--limit expects a whole number, "many" given.'];
        yield 'a limit out of range' => [['--limit=0'], '--limit must be between 1 and 1000, 0 given.'];
        yield 'a remove without an id' => [['--remove'], '--remove needs a value: --remove=<id>.'];
        yield 'remove and purge together' => [['--remove=msg-1', '--purge'], 'Use --remove=<id> or --purge, not both.'];
        yield 'a purge with a value' => [['--purge=no'], '--purge takes no value.'];
        yield 'a bare limit' => [['--limit'], '--limit needs a value: --limit=<n>.'];
        yield 'an unknown option' => [['--purg'], 'Unknown option --purg.'];
        yield 'an unknown short option' => [['-x'], 'Unknown option -x.'];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('invalidOptions')]
    public function testAnInvalidOptionIsAnErrorAndChangesNothing(array $arguments, string $error): void
    {
        $store = self::store(self::failed('msg-1', 'a'));
        $output = new NullOutput();

        $exit = new QueueFailedCommand($store)->execute(new ArgvInput($arguments), $output);

        static::assertSame(ExitCode::USAGE->value, $exit);
        static::assertSame(['[queue:failed] ' . $error], $output->errors());
        static::assertSame([], $store->removed);
    }

    public function testAStoreThatFailsIsAFailure(): void
    {
        $store = $this->createStub(FailedMessageStoreInterface::class);
        $store->method('list')->willThrowException(new RuntimeException('Redis is down'));
        $output = new NullOutput();

        $exit = new QueueFailedCommand($store)->execute(new ArgvInput([]), $output);

        static::assertSame(ExitCode::FAILURE->value, $exit);
        static::assertSame(['[queue:failed] Redis is down'], $output->errors());
    }

    private static function failed(string $id, string $reason): FailedMessage
    {
        return new FailedMessage(
            new Envelope($id, new SendReport('s3cret'), 'emails', new DateTimeImmutable('@0'), 3),
            $reason,
            new DateTimeImmutable('2026-11-21T05:00:00+00:00'),
        );
    }

    private static function store(FailedMessage ...$failed): InMemoryFailedStore
    {
        return new InMemoryFailedStore(array_values($failed));
    }
}

/**
 * A message whose payload must never reach the console.
 */
final readonly class SendReport implements MessageInterface
{
    public function __construct(
        public string $reportId,
    ) {}
}

/**
 * A dead-letter store in memory that records what is removed.
 */
final class InMemoryFailedStore implements FailedMessageStoreInterface
{
    /** @var list<string> */
    public array $removed = [];

    /**
     * @param list<FailedMessage> $failed
     */
    public function __construct(
        private readonly array $failed,
    ) {}

    #[\Override]
    public function store(Envelope $envelope, string $reason): void {}

    #[\Override]
    public function list(int $limit = 100): array
    {
        return array_slice($this->failed, 0, $limit);
    }

    #[\Override]
    public function remove(string $id): void
    {
        $this->removed[] = $id;
    }
}
