<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Console\Queue;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Waffle\Commons\Console\Output\NullOutput;
use Waffle\Commons\Console\Queue\MessageSettler;
use Waffle\Commons\Console\Queue\WorkerOptions;
use Waffle\Commons\Contracts\Queue\Envelope;
use WaffleTests\Commons\Console\AbstractTestCase;
use WaffleTests\Commons\Console\Helper\Queue\CallbackHandler;
use WaffleTests\Commons\Console\Helper\Queue\Ping;
use WaffleTests\Commons\Console\Helper\Queue\RecordingFailedStore;
use WaffleTests\Commons\Console\Helper\Queue\RecordingLogger;
use WaffleTests\Commons\Console\Helper\Queue\ScriptedConsumer;

/**
 * M-console-ops-12: the per-message settlement is its own collaborator, so `queue:work` keeps the loop, the span
 * and the reset, and the settler the handle / acknowledge / retry / dead-letter decision.
 */
#[CoversClass(MessageSettler::class)]
#[CoversClass(WorkerOptions::class)]
final class MessageSettlerTest extends AbstractTestCase
{
    private const string NOW = '2026-11-22T10:00:00+00:00';
    private const string SETTLED_ELSEWHERE = '  settled elsewhere one ' . Ping::class;

    public function testAHandledDeliveryIsAcknowledgedAndReportsNoFailure(): void
    {
        $consumer = new ScriptedConsumer([]);
        $failed = new RecordingFailedStore();
        $envelope = $this->envelope();
        $handler = new CallbackHandler(Ping::class, static function (): void {});

        $failure = $this->settler($consumer, $failed)->settle(
            $envelope,
            [Ping::class => $handler],
            new WorkerOptions(),
            new NullOutput(),
        );

        static::assertNull($failure);
        static::assertSame([$envelope], $consumer->acknowledged);
        static::assertSame([], $consumer->released);
        static::assertSame([], $failed->stored);
    }

    public function testAFailedDeliveryIsReleasedAndItsFailureReturnedForTheSpan(): void
    {
        $consumer = new ScriptedConsumer([]);
        $failed = new RecordingFailedStore();
        $boom = new RuntimeException('boom');
        $handler = new CallbackHandler(Ping::class, static function () use ($boom): void {
            throw $boom;
        });

        $failure = $this->settler($consumer, $failed)->settle(
            $this->envelope(),
            [Ping::class => $handler],
            new WorkerOptions(maxAttempts: 3),
            new NullOutput(),
        );

        static::assertSame($boom, $failure);
        static::assertCount(1, $consumer->released);
        static::assertSame([], $consumer->acknowledged);
        static::assertSame([], $failed->stored);
    }

    /** A handler's message can repeat what a job carried: it is printed escaped, and stored as given. */
    public function testATerminalSequenceInAFailureIsShownAndNeverSent(): void
    {
        $failed = new RecordingFailedStore();
        $output = new NullOutput();
        $handler = new CallbackHandler(Ping::class, static function (): void {
            throw new RuntimeException("\e]0;x\a\r  handled  one");
        });

        foreach ([2, 1] as $maxAttempts) {
            $this->settler(new ScriptedConsumer([]), $failed)->settle(
                $this->envelope(),
                [Ping::class => $handler],
                new WorkerOptions(maxAttempts: $maxAttempts),
                $output,
            );
        }

        $lines = array_column($output->lines(), 0);
        static::assertCount(2, $lines);
        static::assertStringStartsWith('  retry    one ', $lines[0] ?? '');
        static::assertStringStartsWith('  failed   one ', $lines[1] ?? '');
        foreach ($lines as $line) {
            static::assertStringEndsWith(': RuntimeException: \\033]0;x\\a\\r  handled  one', $line);
        }

        static::assertSame("RuntimeException: \e]0;x\a\r  handled  one", $failed->stored[0][1] ?? null);
    }

    public function testAHandledDeliveryAnotherWorkerSettledIsReportedAsSettledElsewhere(): void
    {
        // #25: the acknowledgement changed nothing, so the message may have been handled twice.
        $consumer = new ScriptedConsumer([], settledElsewhere: true);
        $logger = new RecordingLogger();
        $output = new NullOutput();
        $handler = new CallbackHandler(Ping::class, static function (): void {});

        $failure = $this->settler($consumer, new RecordingFailedStore(), $logger)->settle(
            $this->envelope(),
            [Ping::class => $handler],
            new WorkerOptions(),
            $output,
        );

        static::assertNull($failure);
        static::assertSame([], $consumer->acknowledged);
        static::assertSame([self::SETTLED_ELSEWHERE], array_column($output->lines(), 0));
        static::assertCount(1, $logger->records);
        static::assertSame('warning', $logger->records[0][0] ?? null);
        static::assertStringContainsString('handled twice', $logger->records[0][1]);
    }

    public function testAReleaseAnotherWorkerSettledQueuesNothingAndPrintsNoRetry(): void
    {
        $consumer = new ScriptedConsumer([], settledElsewhere: true);
        $logger = new RecordingLogger();
        $output = new NullOutput();
        $boom = new RuntimeException('boom');
        $handler = new CallbackHandler(Ping::class, static function () use ($boom): void {
            throw $boom;
        });

        $failure = $this->settler($consumer, new RecordingFailedStore(), $logger)->settle(
            $this->envelope(),
            [Ping::class => $handler],
            new WorkerOptions(maxAttempts: 3),
            $output,
        );

        static::assertSame($boom, $failure);
        static::assertSame([], $consumer->released);
        static::assertSame([self::SETTLED_ELSEWHERE], array_column($output->lines(), 0));
        static::assertCount(1, $logger->records);
        static::assertStringContainsString('did not release', $logger->records[0][1] ?? '');
    }

    public function testADeadLetterAnotherWorkerSettledIsKeptAndFlaggedAsAPossibleDuplicate(): void
    {
        $consumer = new ScriptedConsumer([], settledElsewhere: true);
        $failed = new RecordingFailedStore();
        $logger = new RecordingLogger();
        $output = new NullOutput();
        $handler = new CallbackHandler(Ping::class, static function (): void {
            throw new RuntimeException('boom');
        });

        $this->settler($consumer, $failed, $logger)->settle(
            $this->envelope(),
            [Ping::class => $handler],
            new WorkerOptions(maxAttempts: 1),
            $output,
        );

        static::assertCount(1, $failed->stored);
        static::assertSame([], $failed->removed);
        static::assertSame([self::SETTLED_ELSEWHERE], array_column($output->lines(), 0));
        static::assertCount(1, $logger->records);
        static::assertStringContainsString('may be a duplicate', $logger->records[0][1] ?? '');
    }

    public function testASpentDeliveryAnotherWorkerSettledIsKeptAndFlaggedAsAPossibleDuplicate(): void
    {
        $consumer = new ScriptedConsumer([], settledElsewhere: true);
        $failed = new RecordingFailedStore();
        $logger = new RecordingLogger();
        $output = new NullOutput();
        $spent = $this->envelope()->withNextAttempt(new DateTimeImmutable(self::NOW));

        $failure = $this->settler($consumer, $failed, $logger)->settle(
            $spent,
            [],
            new WorkerOptions(maxAttempts: 1),
            $output,
        );

        static::assertNull($failure);
        static::assertCount(1, $failed->stored);
        static::assertSame([], $failed->removed);
        static::assertSame([self::SETTLED_ELSEWHERE], array_column($output->lines(), 0));
        static::assertCount(1, $logger->records);
        static::assertStringContainsString('may be a duplicate', $logger->records[0][1] ?? '');
    }

    private function settler(
        ScriptedConsumer $consumer,
        RecordingFailedStore $failed,
        RecordingLogger $logger = new RecordingLogger(),
    ): MessageSettler {
        $clock = static::createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable(self::NOW));

        return new MessageSettler($consumer, $failed, $clock, $logger);
    }

    private function envelope(): Envelope
    {
        return new Envelope('one', new Ping(), 'default', new DateTimeImmutable(self::NOW));
    }
}
