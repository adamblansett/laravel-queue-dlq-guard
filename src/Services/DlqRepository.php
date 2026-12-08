<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Services;

use AdamBlansett\QueueDlqGuard\Data\FailedJobRecord;
use AdamBlansett\QueueDlqGuard\Data\ReplayFilter;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;

final class DlqRepository
{
    public function __construct(
        private readonly DatabaseManager $db,
        private readonly string $table = 'failed_jobs',
        private readonly ?string $connection = null,
    ) {
    }

    /**
     * @return list<FailedJobRecord>
     */
    public function fetchAll(?ReplayFilter $filter = null): array
    {
        $query = $this->baseQuery();

        if ($filter !== null) {
            if ($filter->queue !== null) {
                $query->where('queue', $filter->queue);
            }
            if ($filter->connection !== null) {
                $query->where('connection', $filter->connection);
            }
            if ($filter->since !== null) {
                $query->where('failed_at', '>=', $filter->since->toDateTimeString());
            }
            if ($filter->until !== null) {
                $query->where('failed_at', '<=', $filter->until->toDateTimeString());
            }
        }

        $rows = $query->orderBy('id')->get();
        $records = [];
        foreach ($rows as $row) {
            $record = FailedJobRecord::fromRow($row);
            if ($filter !== null && !$this->matchesInMemoryFilters($record, $filter)) {
                continue;
            }
            $records[] = $record;
        }

        return $records;
    }

    /**
     * @param list<int> $ids
     */
    public function deleteByIds(array $ids): int
    {
        if ($ids === []) {
            return 0;
        }

        $deleted = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $deleted += $this->baseQuery()->whereIn('id', $chunk)->delete();
        }

        return $deleted;
    }

    public function count(): int
    {
        return $this->baseQuery()->count();
    }

    private function matchesInMemoryFilters(FailedJobRecord $record, ReplayFilter $filter): bool
    {
        if ($filter->jobClass !== null && !str_contains($record->jobClass, $filter->jobClass)) {
            return false;
        }

        if ($filter->exceptionClass !== null && !str_contains($record->exceptionClass, $filter->exceptionClass)) {
            return false;
        }

        return true;
    }

    private function baseQuery(): Builder
    {
        return $this->connection()->table($this->table);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->connection);
    }
}
