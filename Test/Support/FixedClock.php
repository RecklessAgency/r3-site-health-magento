<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Test\Support;

use DateTimeImmutable;
use DateTimeZone;
use Reckless\SiteHealth\Model\Clock;

class FixedClock extends Clock
{
    public function __construct(private string $now)
    {
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable($this->now, new DateTimeZone('UTC'));
    }
}
