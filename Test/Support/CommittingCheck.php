<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Test\Support;

use DateTimeImmutable;
use Reckless\SiteHealth\Model\Result;

/** Tries to get round the read-only transaction by committing one of its own. */
class CommittingCheck extends NamedCheck
{
    public function run(DateTimeImmutable $since): Result
    {
        $connection = $this->resource->getConnection();
        // Silenced: Magento's adapter raises a PHP warning of its own while it handles the refusal.
        @$connection->beginTransaction();
        $connection->insert($this->resource->getTableName('customer_entity'), ['email' => 'written@writer.invalid']);
        $connection->commit();

        return new Result(1);
    }
}
