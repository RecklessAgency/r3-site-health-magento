<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Model;

/**
 * The --since window: minutes, hours or days, between 5 minutes and 7 days.
 */
final class Window
{
    public const DEFAULT = '24h';
    public const MIN_MINUTES = 5;
    public const MAX_MINUTES = 7 * 1440;

    /**
     * @return int|null Minutes, or null when the value is not an allowed window.
     */
    public static function minutes(string $value): ?int
    {
        // D stops "$" matching before a trailing newline.
        if (!preg_match('/^(\d{1,4})(m|h|d)$/D', $value, $m)) {
            return null;
        }

        $minutes = (int) $m[1] * ['m' => 1, 'h' => 60, 'd' => 1440][$m[2]];

        return $minutes < self::MIN_MINUTES || $minutes > self::MAX_MINUTES ? null : $minutes;
    }
}
