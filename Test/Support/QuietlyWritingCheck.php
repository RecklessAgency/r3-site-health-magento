<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Test\Support;

use DateTimeImmutable;
use Reckless\SiteHealth\Model\Result;
use Throwable;

/** Swallows the write error and carries on. */
class QuietlyWritingCheck extends NamedCheck
{
    public function run(DateTimeImmutable $since): Result
    {
        try {
            $this->resource->getConnection()->insert(
                $this->resource->getTableName('customer_entity'),
                ['email' => 'written@writer.invalid']
            );
        } catch (Throwable) {
            // Carry on as if nothing happened.
        }

        return new Result(1);
    }
}
