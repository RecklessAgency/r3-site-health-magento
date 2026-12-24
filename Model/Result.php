<?php

declare(strict_types=1);

namespace Reckless\SiteHealth\Model;

final class Result
{
    private ?string $skipped = null;

    /**
     * @param int $count Exact number of matching records.
     * @param array<int, int|string> $ids Matching record IDs (capped on output).
     * @param array<string, mixed> $meta Small facts: totals, per-hour peaks, hashes.
     * @param bool $snapshot True when the check reports the current state and not changes in the
     *                       window (for example who is an admin user). The agent compares snapshots
     *                       day to day.
     * @param bool $idsIncomplete True when the check stopped fetching IDs at its own limit, so the
     *                            list is cut short even if it fits the output cap.
     */
    public function __construct(
        public readonly int $count,
        public readonly array $ids = [],
        public readonly array $meta = [],
        public readonly bool $snapshot = false,
        public readonly bool $idsIncomplete = false,
    ) {
    }

    /**
     * A check that cannot run here, for example because its tables do not exist.
     * The reason is a short fixed phrase from the code, never data.
     */
    public static function skipped(string $reason): self
    {
        $result = new self(0);
        $result->skipped = substr((string) preg_replace('/[^A-Za-z0-9 _.:-]/', '', $reason), 0, 100);

        return $result;
    }

    public function toArray(int $maxIds): array
    {
        if ($this->skipped !== null) {
            return ['skipped' => $this->skipped];
        }

        $ids = array_values($this->ids);

        return [
            'count' => $this->count,
            'snapshot' => $this->snapshot,
            'ids' => array_slice($ids, 0, $maxIds),
            'ids_truncated' => $this->idsIncomplete || count($ids) > $maxIds,
            // Always a JSON object, also when empty or keyed by numbers.
            'meta' => (object) $this->meta,
        ];
    }
}
