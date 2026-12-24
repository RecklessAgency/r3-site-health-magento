<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Api;

use DateTimeImmutable;
use Reckless\SiteHealth\Model\Result;

interface CheckInterface
{
    /**
     * Short kebab-case name the agent passes as --check.
     */
    public function name(): string;

    /**
     * One line saying what the check counts, shown by --list.
     */
    public function description(): string;

    /**
     * Count what happened since the given time (UTC). Must only read: the
     * command runs every check inside a read-only transaction on the default
     * connection that is always rolled back.
     *
     * Return counts, IDs and small numeric or status facts only. Never names,
     * emails, addresses, configuration values or any other text a visitor or
     * an administrator could have typed.
     */
    public function run(DateTimeImmutable $since): Result;
}
