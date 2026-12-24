<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Test\Support;

use Magento\Framework\App\ResourceConnection;
use Reckless\SiteHealth\Api\CheckInterface;

/**
 * Base for the misbehaving checks the contract tests use.
 */
abstract class NamedCheck implements CheckInterface
{
    public function __construct(protected string $name, protected ?ResourceConnection $resource = null)
    {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function description(): string
    {
        return 'Test check.';
    }
}
