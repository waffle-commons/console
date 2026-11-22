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

    private function settler(ScriptedConsumer $consumer, RecordingFailedStore $failed): MessageSettler
    {
        $clock = static::createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable(self::NOW));

        return new MessageSettler($consumer, $failed, $clock, new RecordingLogger());
    }

    private function envelope(): Envelope
    {
        return new Envelope('one', new Ping(), 'default', new DateTimeImmutable(self::NOW));
    }
}
