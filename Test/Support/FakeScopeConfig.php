<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Test\Support;

use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * Flags keyed "path" for the default scope or "path@<store id>" for a store.
 */
class FakeScopeConfig implements ScopeConfigInterface
{
    /**
     * @param array<string, bool> $flags
     */
    public function __construct(public array $flags = [])
    {
    }

    public function getValue($path, $scopeType = ScopeConfigInterface::SCOPE_TYPE_DEFAULT, $scopeCode = null)
    {
        return $this->isSetFlag($path, $scopeType, $scopeCode) ? '1' : '0';
    }

    public function isSetFlag($path, $scopeType = ScopeConfigInterface::SCOPE_TYPE_DEFAULT, $scopeCode = null)
    {
        return $this->flags[$scopeCode === null ? $path : $path . '@' . $scopeCode] ?? $this->flags[$path] ?? false;
    }
}
