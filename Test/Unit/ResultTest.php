<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Test\Unit;

use PHPUnit\Framework\TestCase;
use Reckless\SiteHealth\Model\Result;

class ResultTest extends TestCase
{
    public function testHasTheSameFieldsAsTheLaravelPackage(): void
    {
        $out = (new Result(3, [5, 6, 7], ['busiest_hour_count' => 2]))->toArray(200);

        $this->assertSame(['count', 'snapshot', 'ids', 'ids_truncated', 'meta'], array_keys($out));
        $this->assertSame(
            '{"count":3,"snapshot":false,"ids":[5,6,7],"ids_truncated":false,"meta":{"busiest_hour_count":2}}',
            json_encode($out)
        );
    }

    public function testCapsIdsButKeepsTheCount(): void
    {
        $out = (new Result(5, [1, 2, 3, 4, 5], snapshot: true))->toArray(2);

        $this->assertSame(5, $out['count']);
        $this->assertSame([1, 2], $out['ids']);
        $this->assertTrue($out['ids_truncated']);
        $this->assertTrue($out['snapshot']);
    }

    public function testSaysWhenTheCheckItselfStoppedFetching(): void
    {
        $this->assertTrue((new Result(5000, [1, 2], idsIncomplete: true))->toArray(200)['ids_truncated']);
    }

    public function testIdsAreAlwaysAListAndMetaAlwaysAnObject(): void
    {
        $this->assertSame(
            '{"count":0,"snapshot":false,"ids":[],"ids_truncated":false,"meta":{}}',
            json_encode((new Result(0))->toArray(200))
        );
        $this->assertSame(
            '{"count":1,"snapshot":false,"ids":[4],"ids_truncated":false,"meta":{"0":2}}',
            json_encode((new Result(1, [9 => 4], [0 => 2]))->toArray(200))
        );
    }

    public function testASkippedResultCarriesOnlyAPlainReason(): void
    {
        $this->assertSame(
            ['skipped' => 'sales tables not found'],
            Result::skipped('sales tables not found')->toArray(200)
        );
        $this->assertSame(
            ['skipped' => 'scriptalert1script'],
            Result::skipped('<script>alert(1)</script>')->toArray(200)
        );
        $this->assertSame(100, strlen(Result::skipped(str_repeat('a', 300))->toArray(200)['skipped']));
    }
}
