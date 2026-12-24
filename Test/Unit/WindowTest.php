<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Test\Unit;

use PHPUnit\Framework\TestCase;
use Reckless\SiteHealth\Model\Window;

class WindowTest extends TestCase
{
    public function testAcceptsMinutesHoursAndDaysWithinTheLimits(): void
    {
        $this->assertSame(5, Window::minutes('5m'));
        $this->assertSame(30, Window::minutes('30m'));
        $this->assertSame(120, Window::minutes('2h'));
        $this->assertSame(1440, Window::minutes('24h'));
        $this->assertSame(10080, Window::minutes('7d'));
        $this->assertSame(10080, Window::minutes('168h'));
        $this->assertSame(1440, Window::minutes(Window::DEFAULT));
    }

    /**
     * @dataProvider refused
     */
    public function testRefusesEverythingElse(string $value): void
    {
        $this->assertNull(Window::minutes($value));
    }

    public static function refused(): array
    {
        return array_map(static fn (string $value): array => [$value], [
            'too short' => '4m',
            'zero' => '0h',
            'too long' => '8d',
            'just too long' => '10081m',
            'five digits' => '10000m',
            'weeks' => '2w',
            'no unit' => '24',
            'no number' => 'h',
            'upper case' => '24H',
            'negative' => '-1h',
            'decimal' => '1.5h',
            'leading space' => ' 1h',
            'trailing space' => '1h ',
            'trailing newline' => "1h\n",
            'empty' => '',
            'shell separator' => '1h;id',
            'shell command' => '1h; touch /tmp/x',
            'substitution' => '$(id)',
            'sql' => "1h' OR '1'='1",
            'two windows' => '1h2h',
        ]);
    }
}
