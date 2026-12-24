<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Model;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * What the checks need from the database: the default connection, prefixed
 * table names and a few select helpers. Select statements only, with every
 * value bound.
 */
class Db
{
    /** Most IDs a check fetches. The count is always exact. */
    public const ID_LIMIT = 1000;

    /** Most IDs in any one list inside meta. */
    public const META_ID_LIMIT = 200;

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    /**
     * The table's real name (with the install's prefix), quoted for use in SQL.
     */
    public function table(string $name): string
    {
        return $this->connection()->quoteIdentifier($this->resource->getTableName($name));
    }

    /**
     * Asks information_schema, so nothing is cached and no SHOW statement runs.
     */
    public function hasTable(string $name): bool
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            [$this->resource->getTableName($name)]
        ) > 0;
    }

    public function hasTables(string ...$names): bool
    {
        foreach ($names as $name) {
            if (!$this->hasTable($name)) {
                return false;
            }
        }

        return true;
    }

    public function int(string $sql, array $bind = []): int
    {
        return (int) $this->connection()->fetchOne($sql, $bind);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function rows(string $sql, array $bind = []): array
    {
        return $this->connection()->fetchAll($sql, $bind);
    }

    /**
     * The first column of a select as integers, fetched up to ID_LIMIT.
     *
     * @return array{0: array<int, int>, 1: bool} The IDs, and whether more exist.
     */
    public function ids(string $sql, array $bind = []): array
    {
        $ids = array_map('intval', $this->connection()->fetchCol($sql . ' LIMIT ' . (self::ID_LIMIT + 1), $bind));

        return [array_slice($ids, 0, self::ID_LIMIT), count($ids) > self::ID_LIMIT];
    }

    /**
     * A short ID list for meta.
     *
     * @return array<int, int>
     */
    public function metaIds(string $sql, array $bind = []): array
    {
        return array_map('intval', $this->connection()->fetchCol($sql . ' LIMIT ' . self::META_ID_LIMIT, $bind));
    }

    /**
     * Magento stores timestamps in UTC and its connection runs in UTC.
     */
    public static function utc(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
