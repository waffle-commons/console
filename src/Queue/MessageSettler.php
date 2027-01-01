<?php

declare(strict_types=1);

namespace Waffle\Commons\Console\Queue;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use Waffle\Commons\Console\Exception\ConsoleException;
use Waffle\Commons\Console\Output\Printable;
use Waffle\Commons\Contracts\Console\Enum\Verbosity;
use Waffle\Commons\Contracts\Console\OutputInterface;
use Waffle\Commons\Contracts\Queue\Envelope;
use Waffle\Commons\Contracts\Queue\Exception\QueueExceptionInterface;
use Waffle\Commons\Contracts\Queue\FailedMessageStoreInterface;
use Waffle\Commons\Contracts\Queue\MessageHandlerInterface;
use Waffle\Commons\Contracts\Queue\QueueConsumerInterface;

use function sprintf;

/**
 * Settles one delivery for `queue:work` ([QUEUE-02]): hands the message to the handler of its class, then
 * acknowledges it, releases it for another attempt after its back-off, or dead-letters it once its attempts
 * are spent. A delivery that comes back with its attempts spent is dead-lettered without being handled again.
 *
 * Stateless: every collaborator is read-only and nothing survives the delivery (FrankenPHP worker rule).
 *
 * @internal The worker's per-message step, split out of {@see \Waffle\Commons\Console\Command\QueueWorkCommand}.
 */
final readonly class MessageSettler
{
    public function __construct(
        private QueueConsumerInterface $consumer,
        private FailedMessageStoreInterface $failed,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    /**
     * Handles and settles one delivery.
     *
     * @param array<string, MessageHandlerInterface> $handlers The registered handlers by the message class they handle.
     *
     * @return Throwable|null What the handler failed with, already settled, or null when it was handled or given up.
     *
     * @throws QueueExceptionInterface When the queue or the dead-letter store cannot settle it.
     */
    public function settle(
        Envelope $envelope,
        array $handlers,
        WorkerOptions $options,
        OutputInterface $output,
    ): ?Throwable {
        if ($options->spent($envelope)) {
            $this->giveUpUnhandled($envelope, $output);

            return null;
        }

        $failure = $this->handle($envelope, $handlers);
        if ($failure === null) {
            $this->acknowledgeHandled($envelope, $output);

            return null;
        }

        $this->settleFailure($envelope, $failure, $options, $output);

        return $failure;
    }

    /**
     * Hands the message to the handler of its class. A failure is returned
     * rather than thrown: whatever its class, it fails this delivery only, and
     * never stops the worker.
     *
     * @param array<string, MessageHandlerInterface> $handlers
     */
    private function handle(Envelope $envelope, array $handlers): ?Throwable
    {
        $class = $envelope->message::class;
        try {
            $handler = $handlers[$class] ?? throw new ConsoleException(sprintf(
                'No handler is registered for %s.',
                $class,
            ));
            $handler->handle($envelope->message, $envelope);
        } catch (Throwable $failure) {
            return $failure;
        }

        return null;
    }

    /**
     * Releases a failed delivery for another attempt, or dead-letters the
     * message once its attempts are spent.
     *
     * @throws QueueExceptionInterface When the queue or the dead-letter store cannot take it.
     */
    private function settleFailure(
        Envelope $envelope,
        Throwable $failure,
        WorkerOptions $options,
        OutputInterface $output,
    ): void {
        $reason = sprintf('%s: %s', $failure::class, $failure->getMessage());
        $context = [
            'id' => $envelope->id,
            'message' => $envelope->message::class,
            'queue' => $envelope->queue,
            'attempt' => $envelope->attempts + 1,
            'exception' => $failure,
        ];

        if ($options->exhausts($envelope)) {
            // Kept as it would be delivered again, so that its attempts count every failed delivery,
            // this one included. Stored before it is acknowledged: if the store fails, the message
            // stays on the queue.
            $this->failed->store($envelope->withNextAttempt($this->clock->now()), $reason);
            if (!$this->acknowledgeStored($envelope, $context, $output)) {
                return;
            }

            $this->logger->error('queue:work gave up on a message: it is in the dead-letter store.', $context);
            self::line($output, sprintf(
                '  failed   %s %s after %d attempt(s): %s',
                $envelope->id,
                $envelope->message::class,
                $envelope->attempts + 1,
                $reason,
            ));

            return;
        }

        $delay = $options->retryDelay($envelope);
        if (!$this->consumer->release($envelope, $options->retryAt($envelope, $this->clock->now()))) {
            // Another worker reclaimed the delivery after the claim idle time and settled it: nothing was queued.
            $this->logger->warning(
                'queue:work did not release a failed message: another worker had already settled it.',
                $context,
            );
            $this->printSettledElsewhere($envelope, $output);

            return;
        }

        $this->logger->warning(
            'queue:work released a failed message for another attempt.',
            $context
            + [
                'retry_in_s' => $delay,
            ],
        );
        self::line($output, sprintf(
            '  retry    %s %s in %d s: %s',
            $envelope->id,
            $envelope->message::class,
            $delay,
            $reason,
        ));
    }

    /**
     * Dead-letters, without handling it again, a delivery that comes back with its attempts spent: its last
     * delivery was never settled, because a worker stopped while holding it or held it longer than the claim
     * idle time. Handled again, a message that kills its worker would stop every next one, for ever.
     *
     * @throws QueueExceptionInterface When the queue or the dead-letter store cannot take it.
     */
    private function giveUpUnhandled(Envelope $envelope, OutputInterface $output): void
    {
        $reason = sprintf(
            'Its %d allowed deliveries are spent and the last was never settled: a worker stopped while holding it (a crash, a kill, memory exhaustion) or held it longer than the claim idle time. Given up without handling it again.',
            $envelope->attempts,
        );
        $context = [
            'id' => $envelope->id,
            'message' => $envelope->message::class,
            'queue' => $envelope->queue,
            'attempt' => $envelope->attempts,
        ];
        // Stored before it is acknowledged: if the store fails, the message stays on the queue.
        $this->failed->store($envelope, $reason);
        if (!$this->acknowledgeStored($envelope, $context, $output)) {
            return;
        }

        $this->logger->error('queue:work gave up on a message: it is in the dead-letter store.', $context);
        self::line($output, sprintf(
            '  failed   %s %s after %d attempt(s): %s',
            $envelope->id,
            $envelope->message::class,
            $envelope->attempts,
            $reason,
        ));
    }

    /**
     * Acknowledges a handled delivery. When another worker settled it first, having reclaimed it after the claim
     * idle time, the message may have been handled twice: that is logged, and printed instead of `handled`.
     *
     * @throws QueueExceptionInterface When the queue cannot record the settlement.
     */
    private function acknowledgeHandled(Envelope $envelope, OutputInterface $output): void
    {
        if (!$this->consumer->acknowledge($envelope)) {
            $this->logger->warning('queue:work handled a message another worker had already settled: it may have been handled twice.', [
                'id' => $envelope->id,
                'message' => $envelope->message::class,
                'queue' => $envelope->queue,
            ]);
            $this->printSettledElsewhere($envelope, $output);

            return;
        }

        self::line($output, sprintf('  handled  %s %s', $envelope->id, $envelope->message::class), Verbosity::VERBOSE);
    }

    /**
     * Acknowledges a delivery whose message the dead-letter store has just taken. When another worker settled it
     * first, the stored record may duplicate a message handled or dead-lettered there. The record is kept, never
     * removed: it may as well be the only one left.
     *
     * @param array<string, string|int|Throwable> $context
     *
     * @return bool Whether this call settled the delivery.
     *
     * @throws QueueExceptionInterface When the queue cannot record the settlement.
     */
    private function acknowledgeStored(Envelope $envelope, array $context, OutputInterface $output): bool
    {
        if ($this->consumer->acknowledge($envelope)) {
            return true;
        }

        $this->logger->warning(
            'queue:work dead-lettered a message another worker had already settled: the dead-letter record may be a duplicate, and it is kept.',
            $context,
        );
        $this->printSettledElsewhere($envelope, $output);

        return false;
    }

    private function printSettledElsewhere(Envelope $envelope, OutputInterface $output): void
    {
        self::line($output, sprintf('  settled elsewhere %s %s', $envelope->id, $envelope->message::class));
    }

    /** One line about a delivery: its id and a failure's message can repeat what the job carried. */
    private static function line(OutputInterface $output, string $text, Verbosity $threshold = Verbosity::NORMAL): void
    {
        $output->writeLine(Printable::text($text), $threshold);
    }
}
