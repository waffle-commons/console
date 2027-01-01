<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Console\Queue;

use PHPUnit\Framework\Attributes\CoversClass;
use Waffle\Commons\Console\Command\QueueFailedCommand;
use Waffle\Commons\Console\Exception\InvalidArgumentException;
use Waffle\Commons\Console\Input\ArgvInput;
use Waffle\Commons\Console\Queue\FailedListOptions;
use WaffleTests\Commons\Console\AbstractTestCase;

/**
 * M-console-ops-12: `queue:failed` reads its options through its own helper; the command keeps the store calls
 * and the table.
 */
#[CoversClass(FailedListOptions::class)]
final class FailedListOptionsTest extends AbstractTestCase
{
    public function testNoOptionListsTheDefaultNumber(): void
    {
        $options = FailedListOptions::from(new ArgvInput([]));

        static::assertSame(FailedListOptions::DEFAULT_LIMIT, $options->limit);
        static::assertNull($options->remove);
        static::assertFalse($options->purge);
    }

    public function testReadsTheLimitTheRemoveAndThePurge(): void
    {
        static::assertSame(7, FailedListOptions::from(new ArgvInput(['--limit=7', '-v']))->limit);
        static::assertSame('msg-1', FailedListOptions::from(new ArgvInput(['--remove=msg-1']))->remove);
        static::assertTrue(FailedListOptions::from(new ArgvInput(['--purge', '--limit=2']))->purge);
    }

    public function testRefusesRemoveAndPurgeTogether(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Use --remove=<id> or --purge, not both.');

        FailedListOptions::from(new ArgvInput(['--remove=msg-1', '--purge']));
    }

    public function testTheCommandKeepsItsPublicLimits(): void
    {
        static::assertSame(50, QueueFailedCommand::DEFAULT_LIMIT);
        static::assertSame(1000, QueueFailedCommand::MAX_LIMIT);
    }
}
