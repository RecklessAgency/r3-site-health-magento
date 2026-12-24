<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Runs a callback so that it cannot change data on the default connection.
 */
class ReadOnlyRunner
{
    private const SAVEPOINT = 'r3_site_health';

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Run inside a read-only transaction that is always rolled back. The
     * server itself refuses any write (error 1792), whatever the check does.
     */
    public function run(callable $callback): mixed
    {
        $connection = $this->resource->getConnection();

        // MySQL cannot start a read-only transaction inside another one. When a
        // caller already holds a transaction (an integration test, for example)
        // a savepoint that is always rolled back still undoes any write.
        if ($connection->getTransactionLevel() > 0) {
            $connection->query('SAVEPOINT ' . self::SAVEPOINT);
            try {
                return $callback();
            } finally {
                $connection->query('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
            }
        }

        $connection->query('START TRANSACTION READ ONLY');
        try {
            return $callback();
        } finally {
            $connection->query('ROLLBACK');
        }
    }
}
