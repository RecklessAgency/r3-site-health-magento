<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Model\Check;

use DateTimeImmutable;
use Reckless\SiteHealth\Api\CheckInterface;
use Reckless\SiteHealth\Model\Clock;
use Reckless\SiteHealth\Model\Db;
use Reckless\SiteHealth\Model\Result;

/**
 * Which cron jobs Magento has scheduled in the last day, as a count and one
 * hash, so a job nobody recognises shows as a change (snapshot). Job codes
 * themselves are never returned.
 */
class CronIntegrity implements CheckInterface
{
    /** Always the last day, whatever window was asked for. */
    private const LOOK_BACK = '-1 day';

    /** Cron jobs can also be defined in stored configuration, which needs no file change. */
    private const CONFIG_JOBS_LIKE = 'crontab/%/jobs/%';

    public function __construct(
        private readonly Db $db,
        private readonly Clock $clock,
    ) {
    }

    public function name(): string
    {
        return 'cron-integrity';
    }

    public function description(): string
    {
        return 'Distinct cron job codes scheduled in the last day and a hash of them, plus cron jobs'
            . ' defined in stored configuration (snapshot).';
    }

    public function run(DateTimeImmutable $since): Result
    {
        if (!$this->db->hasTable('cron_schedule')) {
            return Result::skipped('cron table not found');
        }

        $codes = $this->db->connection()->fetchCol(
            'SELECT DISTINCT job_code FROM ' . $this->db->table('cron_schedule')
            . ' WHERE scheduled_at >= ? ORDER BY job_code',
            [Db::utc($this->clock->now()->modify(self::LOOK_BACK))]
        );
        $codes = array_map('strval', $codes);
        sort($codes, SORT_STRING);

        $meta = [
            'hash' => hash('sha256', implode("\n", $codes)),
            'config_defined' => null,
            'config_defined_hash' => null,
            'config_defined_ids' => [],
        ];

        if ($this->db->hasTable('core_config_data')) {
            $config = $this->db->table('core_config_data');
            $where = "FROM {$config} WHERE path LIKE ?";
            $bind = [self::CONFIG_JOBS_LIKE];

            $hash = hash_init('sha256');
            foreach ($this->db->rows("SELECT scope, scope_id, path, value {$where} ORDER BY path, scope, scope_id", $bind) as $row) {
                hash_update($hash, $row['scope'] . "\t" . $row['scope_id'] . "\t" . $row['path'] . "\t" . $row['value'] . "\n");
            }

            $meta['config_defined'] = $this->db->int("SELECT COUNT(*) {$where}", $bind);
            $meta['config_defined_hash'] = hash_final($hash);
            $meta['config_defined_ids'] = $this->db->metaIds("SELECT config_id {$where} ORDER BY config_id", $bind);
        }

        return new Result(count: count($codes), meta: $meta, snapshot: true);
    }
}
