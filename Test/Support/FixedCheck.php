<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Test\Support;

use DateTimeImmutable;
use Reckless\SiteHealth\Model\Result;

class FixedCheck extends NamedCheck
{
    public function run(DateTimeImmutable $since): Result
    {
        return new Result(3, [7, 8, 9], ['since' => $since->format('Y-m-d H:i:s')]);
    }
}
