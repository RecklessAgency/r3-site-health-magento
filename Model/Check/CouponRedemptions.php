<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Model\Check;

use DateTimeImmutable;
use Reckless\SiteHealth\Api\CheckInterface;
use Reckless\SiteHealth\Model\Db;
use Reckless\SiteHealth\Model\Result;

/**
 * Orders placed with a coupon. Reports the cart price rule behind each coupon,
 * never the coupon code.
 */
class CouponRedemptions implements CheckInterface
{
    public function __construct(private readonly Db $db)
    {
    }

    public function name(): string
    {
        return 'coupon-redemptions';
    }

    public function description(): string
    {
        return 'Orders placed with a coupon in the window, with the rule IDs used and the most used rule.';
    }

    public function run(DateTimeImmutable $since): Result
    {
        if (!$this->db->hasTable('sales_order')) {
            return Result::skipped('sales tables not found');
        }

        $orders = $this->db->table('sales_order');
        $where = "FROM {$orders} o WHERE o.created_at >= ? AND o.coupon_code IS NOT NULL AND o.coupon_code <> ?";
        $bind = [Db::utc($since), ''];

        [$ids, $more] = $this->db->ids('SELECT o.entity_id ' . $where . ' ORDER BY o.entity_id', $bind);

        $meta = [
            'distinct_rules' => null,
            'rule_ids' => [],
            'top_rule_id' => null,
            'top_rule_count' => 0,
            'unmatched' => null,
        ];

        if ($this->db->hasTable('salesrule_coupon')) {
            // The code is only compared inside the database to find its rule.
            $perRule = $this->db->rows(
                'SELECT c.rule_id, COUNT(*) AS orders ' . str_replace(
                    ' WHERE ',
                    ' LEFT JOIN ' . $this->db->table('salesrule_coupon') . ' c ON c.code = o.coupon_code WHERE ',
                    $where
                ) . ' GROUP BY c.rule_id ORDER BY orders DESC, c.rule_id ASC',
                $bind
            );

            $rules = [];
            $meta['unmatched'] = 0;
            foreach ($perRule as $row) {
                if ($row['rule_id'] === null) {
                    // The coupon has since been deleted.
                    $meta['unmatched'] = (int) $row['orders'];
                    continue;
                }
                $rules[(int) $row['rule_id']] = (int) $row['orders'];
            }

            $meta['distinct_rules'] = count($rules);
            $meta['top_rule_id'] = array_key_first($rules);
            $meta['top_rule_count'] = $rules === [] ? 0 : reset($rules);
            $ruleIds = array_keys($rules);
            sort($ruleIds);
            $meta['rule_ids'] = array_slice($ruleIds, 0, Db::META_ID_LIMIT);
        }

        return new Result(
            count: $this->db->int('SELECT COUNT(*) ' . $where, $bind),
            ids: $ids,
            meta: $meta,
            idsIncomplete: $more,
        );
    }
}
