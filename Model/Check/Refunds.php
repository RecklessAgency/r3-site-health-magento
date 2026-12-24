<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Model\Check;

use DateTimeImmutable;
use Reckless\SiteHealth\Api\CheckInterface;
use Reckless\SiteHealth\Model\Db;
use Reckless\SiteHealth\Model\Result;

class Refunds implements CheckInterface
{
    public function __construct(private readonly Db $db)
    {
    }

    public function name(): string
    {
        return 'refunds';
    }

    public function description(): string
    {
        return 'Credit memos created in the window: count, base currency total and the order IDs.';
    }

    public function run(DateTimeImmutable $since): Result
    {
        if (!$this->db->hasTable('sales_creditmemo')) {
            return Result::skipped('sales tables not found');
        }

        $memos = $this->db->table('sales_creditmemo');
        $from = Db::utc($since);

        $totals = $this->db->rows(
            'SELECT COUNT(*) AS memos, COUNT(DISTINCT order_id) AS orders,'
            . ' COALESCE(SUM(base_grand_total), 0) AS total, COALESCE(MAX(base_grand_total), 0) AS largest'
            . " FROM {$memos} WHERE created_at >= ?",
            [$from]
        )[0];

        [$orderIds, $more] = $this->db->ids(
            "SELECT DISTINCT order_id FROM {$memos} WHERE created_at >= ? ORDER BY order_id",
            [$from]
        );

        return new Result(
            count: (int) $totals['memos'],
            // Order IDs, not credit memo IDs: one order can be refunded more than once.
            ids: $orderIds,
            meta: [
                'orders' => (int) $totals['orders'],
                'base_total' => round((float) $totals['total'], 2),
                'largest_base_total' => round((float) $totals['largest'], 2),
            ],
            idsIncomplete: $more,
        );
    }
}
