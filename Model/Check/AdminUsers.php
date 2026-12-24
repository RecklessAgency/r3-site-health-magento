<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Model\Check;

use DateTimeImmutable;
use Magento\Framework\Module\ModuleListInterface;
use Reckless\SiteHealth\Api\CheckInterface;
use Reckless\SiteHealth\Model\Db;
use Reckless\SiteHealth\Model\Result;

/**
 * Who can sign in to the admin right now, and with which role (snapshot).
 */
class AdminUsers implements CheckInterface
{
    /** authorization_role.user_type for admin users (UserContextInterface::USER_TYPE_ADMIN). */
    private const USER_TYPE_ADMIN = '2';

    public function __construct(
        private readonly Db $db,
        private readonly ModuleListInterface $modules,
    ) {
    }

    public function name(): string
    {
        return 'admin-users';
    }

    public function description(): string
    {
        return 'Current admin users, their role assignments and two-factor coverage (snapshot).';
    }

    public function run(DateTimeImmutable $since): Result
    {
        if (!$this->db->hasTables('admin_user', 'authorization_role')) {
            return Result::skipped('admin tables not found');
        }

        $users = $this->db->table('admin_user');
        $roles = $this->db->table('authorization_role');
        $from = Db::utc($since);

        [$ids, $more] = $this->db->ids("SELECT user_id FROM {$users} ORDER BY user_id");

        // One "user:role" pair per assignment; a user with no role counts as role 0.
        $pairs = [];
        $perRole = [];
        $assignments = $this->db->rows(
            "SELECT u.user_id, COALESCE(r.parent_id, 0) AS role_id FROM {$users} u"
            . " LEFT JOIN {$roles} r ON r.user_id = u.user_id AND r.user_type = ? AND r.role_type = ?"
            . ' ORDER BY u.user_id, role_id',
            [self::USER_TYPE_ADMIN, 'U']
        );
        foreach ($assignments as $row) {
            $role = (int) $row['role_id'];
            $pairs[] = (int) $row['user_id'] . ':' . $role;
            $perRole[$role] = ($perRole[$role] ?? 0) + 1;
        }
        ksort($perRole);

        return new Result(
            count: $this->db->int("SELECT COUNT(*) FROM {$users}"),
            ids: $ids,
            meta: [
                'active' => $this->db->int("SELECT COUNT(*) FROM {$users} WHERE is_active = 1"),
                // Changes when a user is added or removed, or moves to another role.
                'hash' => hash('sha256', implode(',', $pairs)),
                'role_counts' => (object) $perRole,
                'roles' => $this->db->int("SELECT COUNT(*) FROM {$roles} WHERE role_type = ?", ['G']),
                // Changes when what any role may do changes.
                'rules_hash' => $this->rulesHash(),
                'created_in_window' => $this->db->metaIds(
                    "SELECT user_id FROM {$users} WHERE created >= ? ORDER BY user_id",
                    [$from]
                ),
                // Any change to the row, which includes each sign-in.
                'modified_in_window' => $this->db->metaIds(
                    "SELECT user_id FROM {$users} WHERE modified >= ? ORDER BY user_id",
                    [$from]
                ),
                'two_factor' => $this->twoFactor($users),
            ],
            snapshot: true,
            idsIncomplete: $more,
        );
    }

    private function rulesHash(): ?string
    {
        if (!$this->db->hasTable('authorization_rule')) {
            return null;
        }

        $hash = hash_init('sha256');
        $rules = $this->db->connection()->query(
            'SELECT role_id, resource_id, permission FROM ' . $this->db->table('authorization_rule')
            . ' ORDER BY role_id, resource_id, permission, rule_id'
        );
        while ($row = $rules->fetch()) {
            hash_update($hash, $row['role_id'] . "\t" . $row['resource_id'] . "\t" . $row['permission'] . "\n");
        }

        return hash_final($hash);
    }

    /**
     * @return array<string, mixed>
     */
    private function twoFactor(string $users): array
    {
        $facts = [
            'module_enabled' => $this->modules->has('Magento_TwoFactorAuth'),
            'tables_present' => $this->db->hasTable('tfa_user_config'),
            'without_config' => null,
            'without_config_ids' => [],
        ];

        if ($facts['tables_present']) {
            // Active admin users with no stored second factor. The configuration itself is never read.
            $where = "FROM {$users} u WHERE u.is_active = 1 AND NOT EXISTS (SELECT 1 FROM "
                . $this->db->table('tfa_user_config')
                . ' t WHERE t.user_id = u.user_id AND t.encoded_config IS NOT NULL AND t.encoded_config <> ?)';
            $facts['without_config'] = $this->db->int('SELECT COUNT(*) ' . $where, ['']);
            $facts['without_config_ids'] = $this->db->metaIds('SELECT u.user_id ' . $where . ' ORDER BY u.user_id', ['']);
        }

        return $facts;
    }
}
