<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Model\Check;

use DateTimeImmutable;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Reckless\SiteHealth\Api\CheckInterface;
use Reckless\SiteHealth\Model\Db;
use Reckless\SiteHealth\Model\Result;
use Throwable;

/**
 * Orders that count as paid (processing or complete) without the money to
 * show for it.
 *
 * Magento keeps no time for a change of state, so "moved in the window" means
 * the order row was updated in the window and is now processing or complete.
 */
class OrdersPaidUnpaid implements CheckInterface
{
    private const PAID_STATES = ['processing', 'complete'];

    /** Pennies of rounding allowed between paid and total. */
    private const TOLERANCE = '0.01';

    /** @var array<int, string> */
    private array $offlineMethods;

    /**
     * @param array<int|string, string> $offlineMethods Payment method codes that take no money at
     *     checkout. An order on one of them is flagged when the method is switched off for the
     *     order's store, because the storefront should not have offered it.
     */
    public function __construct(
        private readonly Db $db,
        private readonly ScopeConfigInterface $config,
        array $offlineMethods = ['checkmo'],
    ) {
        $this->offlineMethods = array_values(array_filter(
            array_map('strval', $offlineMethods),
            static fn (string $code): bool => preg_match('/^[a-z0-9_]{1,64}$/D', $code) === 1
        ));
    }

    public function name(): string
    {
        return 'orders-paid-unpaid';
    }

    public function description(): string
    {
        return 'Orders now processing or complete that have a zero total, no payment record, less paid'
            . ' than the total, or an unexpected free or offline payment method.';
    }

    public function run(DateTimeImmutable $since): Result
    {
        if (!$this->db->hasTables('sales_order', 'sales_order_payment')) {
            return Result::skipped('sales tables not found');
        }

        $orders = $this->db->table('sales_order');
        $payments = $this->db->table('sales_order_payment');
        $latest = "FROM {$payments} p WHERE p.parent_id = o.entity_id ORDER BY p.entity_id DESC LIMIT 1";

        // One row per order, with its latest payment record.
        $base = 'SELECT o.entity_id, o.store_id, COALESCE(o.grand_total, 0) AS grand_total,'
            . ' COALESCE(o.total_paid, 0) AS paid,'
            . ' (o.coupon_code IS NOT NULL AND o.coupon_code <> ?) AS has_coupon,'
            . " (SELECT COUNT(*) FROM {$payments} p WHERE p.parent_id = o.entity_id) AS payments,"
            . " (SELECT p.method {$latest}) AS method,"
            . " (SELECT COALESCE(p.amount_authorized, 0) {$latest}) AS authorised"
            . " FROM {$orders} o WHERE o.updated_at >= ? AND o.state IN (?, ?)";
        $baseBind = ['', Db::utc($since), ...self::PAID_STATES];

        // The free method only exists for zero totals; an offline method only where it is switched on.
        $method = '(b.method = ? AND b.grand_total > ' . self::TOLERANCE . ')';
        $methodBind = ['free'];
        foreach ($this->disabledOfflineMethods($base, $baseBind) as [$code, $storeId]) {
            $method .= $storeId === null
                ? ' OR (b.method = ? AND b.store_id IS NULL)'
                : ' OR (b.method = ? AND b.store_id = ?)';
            array_push($methodBind, $code, ...($storeId === null ? [] : [$storeId]));
        }

        $underpaid = 'b.paid < b.grand_total - ' . self::TOLERANCE;

        // One row per order with a 0 or 1 for each reason.
        $flags = 'SELECT b.entity_id, b.has_coupon,'
            . ' (b.grand_total <= 0) AS zero_total,'
            . ' (b.payments = 0) AS no_payment,'
            . " ({$underpaid}) AS underpaid,"
            . " ({$underpaid} AND b.authorised >= b.grand_total - " . self::TOLERANCE . ') AS underpaid_authorised,'
            . " COALESCE(({$method}), 0) AS unexpected_method"
            . " FROM ({$base}) b";
        // Binds follow the placeholders: the select list first, then the derived table.
        $bind = [...$methodBind, ...$baseBind];
        $flagged = '(f.zero_total OR f.no_payment OR f.underpaid OR f.unexpected_method)';

        $totals = $this->db->rows(
            'SELECT COUNT(*) AS examined,'
            . " COALESCE(SUM({$flagged}), 0) AS flagged,"
            . ' COALESCE(SUM(f.zero_total), 0) AS zero_total,'
            . ' COALESCE(SUM(f.no_payment), 0) AS no_payment,'
            . ' COALESCE(SUM(f.underpaid), 0) AS underpaid,'
            . ' COALESCE(SUM(f.underpaid_authorised), 0) AS underpaid_authorised,'
            . ' COALESCE(SUM(f.unexpected_method), 0) AS unexpected_method,'
            . " COALESCE(SUM({$flagged} AND f.has_coupon), 0) AS flagged_with_coupon"
            . " FROM ({$flags}) f",
            $bind
        )[0];

        [$ids, $more] = $this->db->ids(
            "SELECT f.entity_id FROM ({$flags}) f WHERE {$flagged} ORDER BY f.entity_id",
            $bind
        );

        return new Result(
            count: (int) $totals['flagged'],
            ids: $ids,
            meta: [
                'examined' => (int) $totals['examined'],
                'zero_total' => (int) $totals['zero_total'],
                'no_payment' => (int) $totals['no_payment'],
                'underpaid' => (int) $totals['underpaid'],
                // Part of underpaid: the payment record holds an authorisation for the full total,
                // which is normal for methods that capture on shipment.
                'underpaid_authorised' => (int) $totals['underpaid_authorised'],
                'unexpected_method' => (int) $totals['unexpected_method'],
                'flagged_with_coupon' => (int) $totals['flagged_with_coupon'],
            ],
            idsIncomplete: $more,
        );
    }

    /**
     * Offline methods used by orders in the window that the store's configuration has switched off.
     *
     * @return array<int, array{0: string, 1: int|null}> Method code and store ID pairs.
     */
    private function disabledOfflineMethods(string $base, array $baseBind): array
    {
        if ($this->offlineMethods === []) {
            return [];
        }

        $marks = implode(', ', array_fill(0, count($this->offlineMethods), '?'));
        $used = $this->db->rows(
            "SELECT DISTINCT b.method, b.store_id FROM ({$base}) b WHERE b.method IN ({$marks})",
            [...$baseBind, ...$this->offlineMethods]
        );

        $disabled = [];
        foreach ($used as $row) {
            // Take the code from the configured list, not from the row.
            $index = array_search(strtolower((string) $row['method']), $this->offlineMethods, true);
            if ($index === false) {
                continue;
            }
            $code = $this->offlineMethods[$index];
            $storeId = $row['store_id'] === null ? null : (int) $row['store_id'];

            if (!$this->isActive($code, $storeId)) {
                $disabled[] = [$code, $storeId];
            }
        }

        return $disabled;
    }

    private function isActive(string $code, ?int $storeId): bool
    {
        $path = 'payment/' . $code . '/active';

        try {
            return $storeId === null
                ? $this->config->isSetFlag($path)
                : $this->config->isSetFlag($path, 'store', $storeId);
        } catch (Throwable) {
            // The store no longer exists: fall back to the default scope.
            return $this->config->isSetFlag($path);
        }
    }
}
