<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Model;

use Reckless\SiteHealth\Api\CheckInterface;

/**
 * The checks r3:health can run, injected as an array through di.xml.
 */
class CheckPool
{
    /** @var array<string, CheckInterface> */
    private array $checks = [];

    /**
     * @param array<string, mixed> $checks Anything that is not a check is ignored, so a project
     *                                     can switch one off with xsi:type="null".
     */
    public function __construct(array $checks = [])
    {
        foreach ($checks as $check) {
            if ($check instanceof CheckInterface) {
                $this->checks[$check->name()] = $check;
            }
        }
    }

    /**
     * @return array<string, CheckInterface> Keyed by check name.
     */
    public function all(): array
    {
        return $this->checks;
    }
}
