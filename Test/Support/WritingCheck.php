<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Test\Support;

use DateTimeImmutable;
use Reckless\SiteHealth\Model\Result;

/** Inserts a customer the plain way. */
class WritingCheck extends NamedCheck
{
    public function run(DateTimeImmutable $since): Result
    {
        $this->resource->getConnection()->insert(
            $this->resource->getTableName('customer_entity'),
            ['email' => 'written@writer.invalid']
        );

        return new Result(1);
    }
}
