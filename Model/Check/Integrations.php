<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Model\Check;

use DateTimeImmutable;
use Reckless\SiteHealth\Api\CheckInterface;
use Reckless\SiteHealth\Model\Db;
use Reckless\SiteHealth\Model\Result;

/**
 * API access: integrations and OAuth tokens (snapshot). Never the tokens.
 */
class Integrations implements CheckInterface
{
    /** integration.status for an activated integration. */
    private const STATUS_ACTIVE = 1;

    public function __construct(private readonly Db $db)
    {
    }

    public function name(): string
    {
        return 'integrations';
    }

    public function description(): string
    {
        return 'Integrations, OAuth token counts and admin tokens issued in the window (snapshot).';
    }

    public function run(DateTimeImmutable $since): Result
    {
        if (!$this->db->hasTables('integration', 'oauth_token')) {
            return Result::skipped('integration tables not found');
        }

        $integrations = $this->db->table('integration');
        $tokens = $this->db->table('oauth_token');
        $from = Db::utc($since);

        [$active, $more] = $this->db->ids(
            "SELECT integration_id FROM {$integrations} WHERE status = ? ORDER BY integration_id",
            [self::STATUS_ACTIVE]
        );

        $states = [];
        $rows = $this->db->rows("SELECT integration_id, status FROM {$integrations} ORDER BY integration_id");
        foreach ($rows as $row) {
            $states[] = (int) $row['integration_id'] . ':' . (int) $row['status'];
        }

        $adminIssued = "FROM {$tokens} WHERE admin_id IS NOT NULL AND created_at >= ?";

        return new Result(
            count: count($rows),
            ids: $active,
            meta: [
                'active' => $this->db->int("SELECT COUNT(*) FROM {$integrations} WHERE status = ?", [self::STATUS_ACTIVE]),
                // Changes when an integration is added, removed, activated or deactivated.
                'hash' => hash('sha256', implode(',', $states)),
                'changed_in_window' => $this->db->metaIds(
                    "SELECT integration_id FROM {$integrations} WHERE created_at >= ? OR updated_at >= ?"
                    . ' ORDER BY integration_id',
                    [$from, $from]
                ),
                'oauth_tokens' => $this->db->int("SELECT COUNT(*) FROM {$tokens}"),
                'oauth_tokens_admin' => $this->db->int("SELECT COUNT(*) FROM {$tokens} WHERE admin_id IS NOT NULL"),
                'oauth_tokens_customer' => $this->db->int("SELECT COUNT(*) FROM {$tokens} WHERE customer_id IS NOT NULL"),
                'oauth_tokens_integration' => $this->db->int(
                    "SELECT COUNT(*) FROM {$tokens} WHERE admin_id IS NULL AND customer_id IS NULL"
                ),
                'admin_tokens_in_window' => $this->db->int('SELECT COUNT(*) ' . $adminIssued, [$from]),
                'admin_token_ids' => $this->db->metaIds('SELECT entity_id ' . $adminIssued . ' ORDER BY entity_id', [$from]),
            ],
            snapshot: true,
            idsIncomplete: $more,
        );
    }
}
