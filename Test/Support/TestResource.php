<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Test\Support;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * Magento's resource connection without the application: one real adapter and
 * an optional table prefix.
 */
class TestResource extends ResourceConnection
{
    // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod
    public function __construct(private AdapterInterface $adapter, private string $prefix = '')
    {
        // The parent needs the object manager; nothing of it is used here.
    }

    public function getConnection($resourceName = self::DEFAULT_CONNECTION)
    {
        return $this->adapter;
    }

    public function getTableName($modelEntity, $connectionName = self::DEFAULT_CONNECTION)
    {
        return $this->prefix . $modelEntity;
    }
}
