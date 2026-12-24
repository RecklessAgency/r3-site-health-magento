<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Test\Unit;

use PHPUnit\Framework\TestCase;
use Reckless\SiteHealth\Model\CheckPool;
use Reckless\SiteHealth\Test\Support\FailingCheck;
use Reckless\SiteHealth\Test\Support\FixedCheck;
use stdClass;

class CheckPoolTest extends TestCase
{
    public function testKeysChecksByTheirOwnNameAndIgnoresAnythingElse(): void
    {
        $fixed = new FixedCheck('fixed');
        $pool = new CheckPool([
            'some-di-item-name' => $fixed,
            'switched-off' => null,
            'not-a-check' => new stdClass(),
            'failing' => new FailingCheck('failing'),
        ]);

        $this->assertSame(['fixed', 'failing'], array_keys($pool->all()));
        $this->assertSame($fixed, $pool->all()['fixed']);
    }

    public function testALaterCheckOfTheSameNameReplacesAnEarlierOne(): void
    {
        $replacement = new FixedCheck('accounts-created');
        $pool = new CheckPool([
            'accounts-created' => new FailingCheck('accounts-created'),
            'project' => $replacement,
        ]);

        $this->assertSame($replacement, $pool->all()['accounts-created']);
    }
}
