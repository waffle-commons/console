<?php

declare(strict_types=1);

namespace Waffle\Commons\Console\Command;

use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use RuntimeException;
use Waffle\Commons\Console\Exception\InvalidArgumentException;
use Waffle\Commons\Console\Output\Printable;
use Waffle\Commons\Console\Queue\FailedListOptions;
use Waffle\Commons\Contracts\Console\Enum\ExitCode;
use Waffle\Commons\Contracts\Console\InputInterface;
use Waffle\Commons\Contracts\Console\OutputInterface;
use Waffle\Commons\Contracts\Queue\Exception\QueueExceptionInterface;
use Waffle\Commons\Contracts\Queue\FailedMessage;
use Waffle\Commons\Contracts\Queue\FailedMessageStoreInterface;

use function count;
use function max;
use function sprintf;
use function str_pad;
use function strlen;

/**
 * `waffle queue:failed` — lists the dead letters, removes one, or purges those it lists ([QUEUE-02], S-B2-09).
 *
 * It receives the dead-letter store as a contract; the application wires the concrete
 * `waffle-commons/queue` store in its `bin/waffle`. A dead letter is shown by its id, queue, message class,
 * attempts, failure time and reason, never by its payload: the message contents stay in the store. The
 * reason is the handler's exception (class and message), so it shows whatever that message says, its control
 * characters as C escapes.
 *
 * --purge lists, then removes those ids one by one: a message that fails again in between loses its newer
 * record too. Run it with the workers stopped when that matters.
 */
#[WorkerSafe(
    scope: 'cli',
    reason: 'CLI-only: this class is constructed per `bin/waffle` invocation and is never registered in the FrankenPHP worker container, so its mutations cannot cross a request boundary',
)]
final readonly class QueueFailedCommand extends AbstractCommand
{
    public const int DEFAULT_LIMIT = FailedListOptions::DEFAULT_LIMIT;

    public const int MAX_LIMIT = FailedListOptions::MAX_LIMIT;

    private const string TIME_FORMAT = 'Y-m-d H:i:s';

    /** A time as TIME_FORMAT writes it, for the column width. */
    private const string TIME_FORMAT_SAMPLE = '2026-01-01 00:00:00';

    public function __construct(
        private FailedMessageStoreInterface $failed,
    ) {}

    #[\Override]
    public function getName(): string
    {
        return 'queue:failed';
    }

    #[\Override]
    public function getDescription(): string
    {
        return 'Lists the dead letters, oldest first; removes one, or purges those it lists.';
    }

    #[\Override]
    public function getHelp(): string
    {
        return (
            "Lists the dead letters, oldest first, at most --limit of them (50 by default):\n"
            . "their id, queue, message class, attempts, failure time and reason, never their payload.\n"
            . "The reason is the handler's exception message, so it shows whatever that message says.\n"
            . "--remove=<id> removes one dead letter; --purge removes those the listing would show.\n"
            . 'The store also trims dead letters past its retention window, each time a message fails.'
        );
    }

    #[\Override]
    public function getSynopsis(): string
    {
        return 'queue:failed [--limit=<n>] [--remove=<id> | --purge]';
    }

    #[\Override]
    public function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $options = FailedListOptions::from($input);
        } catch (InvalidArgumentException $invalid) {
            $output->writeError(sprintf('[queue:failed] %s', Printable::text($invalid->getMessage())));

            return ExitCode::USAGE->value;
        }

        try {
            if ($options->remove !== null) {
                // The store's remove() says nothing about an id it never held: so neither does this.
                $this->failed->remove($options->remove);
                $output->writeLine(sprintf('Dead letter %s removed, if the store held it.', $options->remove));

                return ExitCode::SUCCESS->value;
            }

            $listed = $this->failed->list($options->limit);
            if ($options->purge) {
                foreach ($listed as $failed) {
                    $this->failed->remove($failed->envelope->id);
                }

                $output->writeLine(sprintf('%d dead letter(s) removed.', count($listed)));

                return ExitCode::SUCCESS->value;
            }
        } catch (QueueExceptionInterface|RuntimeException $failure) {
            $output->writeError(sprintf('[queue:failed] %s', Printable::text($failure->getMessage())));

            return ExitCode::FAILURE->value;
        }

        if ($listed === []) {
            $output->writeLine('No dead letter.');

            return ExitCode::SUCCESS->value;
        }

        $this->renderTable($listed, $output);
        $output->writeLine(sprintf(
            '%d dead letter(s) listed. Remove one with --remove=<id>, or all of these with --purge.',
            count($listed),
        ));

        return ExitCode::SUCCESS->value;
    }

    /**
     * @param non-empty-list<FailedMessage> $listed
     */
    private function renderTable(array $listed, OutputInterface $output): void
    {
        $widths = [
            'id' => strlen('ID'),
            'queue' => strlen('QUEUE'),
            'message' => strlen('MESSAGE'),
            'attempts' => strlen('ATTEMPTS'),
            'failed' => strlen(self::TIME_FORMAT_SAMPLE),
        ];
        foreach ($listed as $failed) {
            $widths['id'] = max($widths['id'], strlen($failed->envelope->id));
            $widths['queue'] = max($widths['queue'], strlen($failed->envelope->queue));
            $widths['message'] = max($widths['message'], strlen($failed->envelope->message::class));
            $widths['attempts'] = max($widths['attempts'], strlen((string) $failed->envelope->attempts));
        }

        $output->writeLine(sprintf(
            '%s  %s  %s  %s  %s  %s',
            str_pad('ID', $widths['id']),
            str_pad('QUEUE', $widths['queue']),
            str_pad('MESSAGE', $widths['message']),
            str_pad('ATTEMPTS', $widths['attempts']),
            str_pad('FAILED AT', $widths['failed']),
            'REASON',
        ));

        foreach ($listed as $failed) {
            // A reason repeats an exception's message, which can repeat what the job carried.
            $output->writeLine(Printable::text(sprintf(
                '%s  %s  %s  %s  %s  %s',
                str_pad($failed->envelope->id, $widths['id']),
                str_pad($failed->envelope->queue, $widths['queue']),
                str_pad($failed->envelope->message::class, $widths['message']),
                str_pad((string) $failed->envelope->attempts, $widths['attempts']),
                str_pad($failed->failedAt->format(self::TIME_FORMAT), $widths['failed']),
                $failed->reason,
            )));
        }
    }
}
