<?php

declare(strict_types=1);

namespace Waffle\Commons\Console\Command;

use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use Throwable;
use Waffle\Commons\Console\Exception\InvalidArgumentException;
use Waffle\Commons\Contracts\Console\Enum\ExitCode;
use Waffle\Commons\Contracts\Console\InputInterface;
use Waffle\Commons\Contracts\Console\OutputInterface;
use Waffle\Commons\Contracts\Queue\FailedMessage;
use Waffle\Commons\Contracts\Queue\FailedMessageStoreInterface;

use function count;
use function filter_var;
use function in_array;
use function is_int;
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
 * reason is the handler's exception (class and message), so it shows whatever that message says.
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
    public const int DEFAULT_LIMIT = 50;

    public const int MAX_LIMIT = 1000;

    /**
     * The options the command reads, plus the verbosity flags the application reads before dispatch and
     * passes on to every command; any other is a usage error.
     */
    private const array OPTIONS = [
        'limit',
        'remove',
        'purge',
        'v',
        'vv',
        'vvv',
        'verbose',
        'very-verbose',
        'debug',
        'quiet',
    ];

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
            self::knownOptions($input);
            $limit = self::limit($input);
            $remove = self::remove($input);
            if ($remove !== null && $input->hasOption('purge')) {
                throw new InvalidArgumentException('Use --remove=<id> or --purge, not both.', 'purge');
            }
        } catch (InvalidArgumentException $invalid) {
            $output->writeError(sprintf('[queue:failed] %s', $invalid->getMessage()));

            return ExitCode::USAGE->value;
        }

        try {
            if ($remove !== null) {
                // The store's remove() says nothing about an id it never held: so neither does this.
                $this->failed->remove($remove);
                $output->writeLine(sprintf('Dead letter %s removed, if the store held it.', $remove));

                return ExitCode::SUCCESS->value;
            }

            $listed = $this->failed->list($limit);
            if ($input->hasOption('purge')) {
                foreach ($listed as $failed) {
                    $this->failed->remove($failed->envelope->id);
                }

                $output->writeLine(sprintf('%d dead letter(s) removed.', count($listed)));

                return ExitCode::SUCCESS->value;
            }
        } catch (Throwable $failure) {
            $output->writeError(sprintf('[queue:failed] %s', $failure->getMessage()));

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
            $output->writeLine(sprintf(
                '%s  %s  %s  %s  %s  %s',
                str_pad($failed->envelope->id, $widths['id']),
                str_pad($failed->envelope->queue, $widths['queue']),
                str_pad($failed->envelope->message::class, $widths['message']),
                str_pad((string) $failed->envelope->attempts, $widths['attempts']),
                str_pad($failed->failedAt->format(self::TIME_FORMAT), $widths['failed']),
                $failed->reason,
            ));
        }
    }

    /**
     * Only --limit, --remove and --purge: a typo such as `--purg` must not fall back to a listing, and
     * --purge takes no value (`--purge=no` would otherwise purge).
     *
     * @throws InvalidArgumentException When an option is unknown, or --purge carries a value.
     */
    private static function knownOptions(InputInterface $input): void
    {
        foreach ($input->getOptions() as $name => $value) {
            if (!in_array($name, self::OPTIONS, true)) {
                throw new InvalidArgumentException(
                    sprintf('Unknown option %s%s.', strlen($name) === 1 ? '-' : '--', $name),
                    $name,
                );
            }

            if ($name === 'purge' && $value !== true) {
                throw new InvalidArgumentException('--purge takes no value.', 'purge');
            }
        }
    }

    /**
     * @throws InvalidArgumentException When --limit is not a whole number between 1 and the maximum.
     */
    private static function limit(InputInterface $input): int
    {
        if ($input->hasOption('limit') && $input->getOption('limit') === null) {
            throw new InvalidArgumentException('--limit needs a value: --limit=<n>.', 'limit');
        }

        $value = $input->getOption('limit');
        if ($value === null) {
            return self::DEFAULT_LIMIT;
        }

        $limit = filter_var($value, FILTER_VALIDATE_INT);
        if (!is_int($limit)) {
            throw new InvalidArgumentException(sprintf('--limit expects a whole number, "%s" given.', $value), 'limit');
        }

        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException(
                sprintf('--limit must be between 1 and %d, %d given.', self::MAX_LIMIT, $limit),
                'limit',
            );
        }

        return $limit;
    }

    /**
     * @throws InvalidArgumentException When --remove is given without an id.
     */
    private static function remove(InputInterface $input): ?string
    {
        $value = $input->getOption('remove');
        if (($value === null || $value === '') && $input->hasOption('remove')) {
            throw new InvalidArgumentException('--remove needs a value: --remove=<id>.', 'remove');
        }

        return $value;
    }
}
