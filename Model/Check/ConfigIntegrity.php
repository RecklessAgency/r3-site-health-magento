<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Model\Check;

use DateTimeImmutable;
use Reckless\SiteHealth\Api\CheckInterface;
use Reckless\SiteHealth\Model\Db;
use Reckless\SiteHealth\Model\Result;

/**
 * Fingerprints of the stored configuration that attackers change, and the
 * places injected card skimmers live (snapshot). Hashes, counts and row IDs
 * only: a configuration value is never returned.
 *
 * It reads core_config_data, so values set in env.php, config.php or the
 * modules' XML defaults are not covered: those are files, which the server
 * agent watches itself.
 */
class ConfigIntegrity implements CheckInterface
{
    /** Exact paths: one hash per scope. */
    private const PATHS = [
        'web/unsecure/base_url',
        'web/secure/base_url',
        'design/head/includes',
        'design/footer/absolute_footer',
        'admin/url/custom',
        'admin/security/session_lifetime',
        'dev/template/allow_symlink',
    ];

    /** Order email copy addresses, as "sales_email/<type>/copy_to": hashes only. */
    private const COPY_TO_LIKE = 'sales\_email/%/copy\_to';
    private const COPY_TO_PATTERN = '#^sales_email/[a-z0-9_]{1,64}/copy_to$#D';

    /** Payment method switches, as "payment/<method>/active". */
    private const PAYMENT_LIKE = 'payment/%/active';

    /** What an injected script or PHP payload tends to contain, matched in lower case. */
    private const MARKERS = [
        'script' => '%<script%',
        'eval' => '%eval(%',
        'base64_decode' => '%base64\_decode%',
    ];

    private const SCOPES = ['default', 'websites', 'stores'];

    public function __construct(private readonly Db $db)
    {
    }

    public function name(): string
    {
        return 'config-integrity';
    }

    public function description(): string
    {
        return 'Hashes of security-sensitive stored configuration, and configuration rows and CMS content'
            . ' that contain script or encoded code (snapshot).';
    }

    public function run(DateTimeImmutable $since): Result
    {
        if (!$this->db->hasTable('core_config_data')) {
            return Result::skipped('configuration table not found');
        }

        $config = $this->db->table('core_config_data');
        $from = Db::utc($since);

        $suspect = [];
        $suspectBind = [];
        $markerCounts = [];
        foreach (self::MARKERS as $marker => $like) {
            $suspect[] = 'LOWER(value) LIKE ?';
            $suspectBind[] = $like;
            $markerCounts[$marker] = $this->db->int("SELECT COUNT(*) FROM {$config} WHERE LOWER(value) LIKE ?", [$like]);
        }
        $suspect = '(' . implode(' OR ', $suspect) . ')';

        [$ids, $more] = $this->db->ids(
            "SELECT config_id FROM {$config} WHERE {$suspect} ORDER BY config_id",
            $suspectBind
        );

        return new Result(
            // Rows holding script or encoded code. Some are legitimate (analytics snippets), so
            // the signal is a change in this list from one day to the next.
            count: $this->db->int("SELECT COUNT(*) FROM {$config} WHERE {$suspect}", $suspectBind),
            ids: $ids,
            meta: [
                'markers' => $markerCounts,
                'rows' => $this->db->int("SELECT COUNT(*) FROM {$config}"),
                'changed_in_window' => $this->db->metaIds(
                    "SELECT config_id FROM {$config} WHERE updated_at >= ? ORDER BY config_id",
                    [$from]
                ),
                'hashes' => (object) $this->pathHashes($config),
                'copy_to_hashes' => (object) $this->copyToHashes($config),
                'payment_methods_active' => $this->db->int(
                    "SELECT COUNT(DISTINCT path) FROM {$config} WHERE path LIKE ? AND value = ?",
                    [self::PAYMENT_LIKE, '1']
                ),
                'payment_methods_hash' => $this->paymentHash($config),
                'cms_blocks_with_script' => $this->cmsWithScript('cms_block', 'block_id', $from),
                'cms_pages_with_script' => $this->cmsWithScript('cms_page', 'page_id', $from),
            ],
            snapshot: true,
            idsIncomplete: $more,
        );
    }

    /**
     * @return array<string, object> Path to scope to sha256 of the value.
     */
    private function pathHashes(string $config): array
    {
        $marks = implode(', ', array_fill(0, count(self::PATHS), '?'));
        $rows = $this->db->rows(
            "SELECT scope, scope_id, path, value FROM {$config} WHERE path IN ({$marks}) ORDER BY path, scope, scope_id",
            self::PATHS
        );

        $hashes = [];
        foreach ($rows as $row) {
            // Key by the constant, not by what the row says (the comparison ignores case).
            $index = array_search(strtolower((string) $row['path']), self::PATHS, true);
            if ($index !== false) {
                $hashes[self::PATHS[$index]][$this->scopeKey($row)] = $this->fingerprint($row['value']);
            }
        }

        return array_map(static fn (array $scopes): object => (object) $scopes, $hashes);
    }

    /**
     * @return array<string, object> Path to scope to sha256 of the value.
     */
    private function copyToHashes(string $config): array
    {
        $rows = $this->db->rows(
            "SELECT scope, scope_id, path, value FROM {$config} WHERE path LIKE ? ORDER BY path, scope, scope_id",
            [self::COPY_TO_LIKE]
        );

        $hashes = [];
        foreach ($rows as $row) {
            // A path is stored text too: only one shaped like a real path is used as a key.
            $path = preg_match(self::COPY_TO_PATTERN, (string) $row['path']) === 1 ? (string) $row['path'] : 'other';
            $key = $this->scopeKey($row);
            $hashes[$path][$key] = isset($hashes[$path][$key])
                ? hash('sha256', $hashes[$path][$key] . $this->fingerprint($row['value']))
                : $this->fingerprint($row['value']);
        }

        return array_map(static fn (array $scopes): object => (object) $scopes, $hashes);
    }

    /**
     * One hash over every stored payment method switch, so any method turned on or off shows.
     */
    private function paymentHash(string $config): string
    {
        $hash = hash_init('sha256');
        $rows = $this->db->rows(
            "SELECT scope, scope_id, path, value FROM {$config} WHERE path LIKE ? ORDER BY path, scope, scope_id",
            [self::PAYMENT_LIKE]
        );
        foreach ($rows as $row) {
            hash_update($hash, $row['scope'] . "\t" . $row['scope_id'] . "\t" . $row['path'] . "\t" . $row['value'] . "\n");
        }

        return hash_final($hash);
    }

    /**
     * CMS rows changed in the window whose content holds a script tag.
     *
     * @return array<string, mixed>|null Null when the CMS tables are not installed.
     */
    private function cmsWithScript(string $table, string $idColumn, string $from): ?array
    {
        if (!$this->db->hasTable($table)) {
            return null;
        }

        $where = 'FROM ' . $this->db->table($table) . ' WHERE update_time >= ? AND LOWER(content) LIKE ?';
        $bind = [$from, self::MARKERS['script']];

        return [
            'count' => $this->db->int('SELECT COUNT(*) ' . $where, $bind),
            'ids' => $this->db->metaIds("SELECT {$idColumn} " . $where . " ORDER BY {$idColumn}", $bind),
        ];
    }

    private function scopeKey(array $row): string
    {
        $scope = in_array($row['scope'], self::SCOPES, true) ? $row['scope'] : 'other';

        return $scope . ':' . (int) $row['scope_id'];
    }

    private function fingerprint(mixed $value): string
    {
        return $value === null ? 'null' : hash('sha256', (string) $value);
    }
}
