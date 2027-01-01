<?php

declare(strict_types=1);

namespace Waffle\Commons\Console\Queue;

use Waffle\Commons\Console\Exception\InvalidArgumentException;
use Waffle\Commons\Contracts\Console\InputInterface;

use function filter_var;
use function in_array;
use function is_int;
use function sprintf;
use function strlen;

/**
 * The options of `queue:failed` ([QUEUE-02], S-B2-09), read and checked once: how many dead letters to list,
 * the one to remove, or whether to purge those listed.
 *
 * @internal The option parsing of {@see \Waffle\Commons\Console\Command\QueueFailedCommand}, split out of it.
 */
final readonly class FailedListOptions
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

    private function __construct(
        public int $limit,
        public ?string $remove,
        public bool $purge,
    ) {}

    /**
     * @throws InvalidArgumentException When an option is unknown or malformed, or --remove and --purge are both given.
     */
    public static function from(InputInterface $input): self
    {
        self::knownOptions($input);
        $limit = self::limit($input);
        $remove = self::remove($input);
        $purge = $input->hasOption('purge');
        if ($remove !== null && $purge) {
            throw new InvalidArgumentException('Use --remove=<id> or --purge, not both.', 'purge');
        }

        return new self($limit, $remove, $purge);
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
