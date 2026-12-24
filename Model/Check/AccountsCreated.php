<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Model\Check;

use DateTimeImmutable;
use Reckless\SiteHealth\Api\CheckInterface;
use Reckless\SiteHealth\Model\Db;
use Reckless\SiteHealth\Model\Result;

class AccountsCreated implements CheckInterface
{
    public function __construct(private readonly Db $db)
    {
    }

    public function name(): string
    {
        return 'accounts-created';
    }

    public function description(): string
    {
        return 'Customer accounts created in the window, with the busiest hour.';
    }

    public function run(DateTimeImmutable $since): Result
    {
        if (!$this->db->hasTable('customer_entity')) {
            return Result::skipped('customer tables not found');
        }

        $customers = $this->db->table('customer_entity');
        $from = Db::utc($since);

        [$ids, $more] = $this->db->ids(
            "SELECT entity_id FROM {$customers} WHERE created_at >= ? ORDER BY entity_id",
            [$from]
        );

        $busiest = $this->db->rows(
            "SELECT DATE_FORMAT(created_at, ?) AS hour, COUNT(*) AS accounts FROM {$customers}"
            . ' WHERE created_at >= ? GROUP BY hour ORDER BY accounts DESC, hour ASC LIMIT 1',
            ['%Y-%m-%d %H:00', $from]
        );

        return new Result(
            count: $this->db->int("SELECT COUNT(*) FROM {$customers} WHERE created_at >= ?", [$from]),
            ids: $ids,
            meta: [
                // UTC, like every time in the report.
                'busiest_hour' => $busiest === [] ? null : (string) $busiest[0]['hour'],
                'busiest_hour_count' => $busiest === [] ? 0 : (int) $busiest[0]['accounts'],
            ],
            idsIncomplete: $more,
        );
    }
}
