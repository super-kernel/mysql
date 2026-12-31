<?php

declare(strict_types=1);

namespace SuperKernel\Mysql\Exception;

use Throwable;

use function count;
use function sprintf;

/**
 * Reports the afterCommit or afterRollBack callbacks of a transaction that failed, and how the transaction ended. It is
 * no MysqlQueryException, so code that retries a failed statement or transaction never runs a committed one again.
 */
final class TransactionCallbackException extends MysqlException
{
    /**
     * @param bool                      $committed Whether the transaction committed, true for afterCommit callbacks,
     *                                             false for afterRollBack callbacks
     * @param non-empty-list<Throwable> $failures  Every callback failure, in the order the callbacks ran; the first is
     *                                             also the previous exception
     */
    public function __construct(public readonly bool $committed, public readonly array $failures)
    {
        $count = count($failures);

        parent::__construct(sprintf(
            $committed
                ? 'The MySQL transaction committed, but %d afterCommit %s; the first failed with: %s'
                : 'The MySQL transaction ended without a commit here, and %d afterRollBack %s; the first failed'
                    . ' with: %s',
            $count,
            1 === $count ? 'callback failed' : 'callbacks failed',
            $failures[0]->getMessage(),
        ), 0, $failures[0]);
    }
}
