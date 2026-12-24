<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Model\Check;

use DateTimeImmutable;
use Reckless\SiteHealth\Api\CheckInterface;
use Reckless\SiteHealth\Model\Db;
use Reckless\SiteHealth\Model\Result;

class AdminCreated implements CheckInterface
{
    public function __construct(private readonly Db $db)
    {
    }

    public function name(): string
    {
        return 'admin-created';
    }

    public function description(): string
    {
        return 'Admin users created in the window.';
    }

    public function run(DateTimeImmutable $since): Result
    {
        if (!$this->db->hasTable('admin_user')) {
            return Result::skipped('admin tables not found');
        }

        $users = $this->db->table('admin_user');
        $from = Db::utc($since);

        [$ids, $more] = $this->db->ids("SELECT user_id FROM {$users} WHERE created >= ? ORDER BY user_id", [$from]);

        return new Result(
            count: $this->db->int("SELECT COUNT(*) FROM {$users} WHERE created >= ?", [$from]),
            ids: $ids,
            meta: [
                'active' => $this->db->int(
                    "SELECT COUNT(*) FROM {$users} WHERE created >= ? AND is_active = 1",
                    [$from]
                ),
            ],
            idsIncomplete: $more,
        );
    }
}
