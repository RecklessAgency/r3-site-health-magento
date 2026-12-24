<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Model;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The current time in UTC, which is how Magento stores timestamps.
 */
class Clock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
