<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Test\Support;

use Magento\Framework\Module\ModuleListInterface;

class FakeModuleList implements ModuleListInterface
{
    /**
     * @param array<int, string> $enabled
     */
    public function __construct(private array $enabled = [])
    {
    }

    public function getAll()
    {
        return array_fill_keys($this->enabled, []);
    }

    public function getOne($name)
    {
        return $this->has($name) ? [] : null;
    }

    public function getNames()
    {
        return $this->enabled;
    }

    public function has($name)
    {
        return in_array($name, $this->enabled, true);
    }
}
