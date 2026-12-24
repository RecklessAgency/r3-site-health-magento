<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Test\Support;

use DateTimeImmutable;
use Reckless\SiteHealth\Model\Result;
use RuntimeException;

class FailingCheck extends NamedCheck
{
    public function run(DateTimeImmutable $since): Result
    {
        throw new RuntimeException('secret detail from request data');
    }
}
