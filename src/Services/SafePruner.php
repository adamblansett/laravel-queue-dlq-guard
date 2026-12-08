<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Services;

use AdamBlansett\QueueDlqGuard\Data\FailedJobRecord;
use AdamBlansett\QueueDlqGuard\Data\PruneResult;
use Carbon\CarbonImmutable;

final class SafePruner
{
    public function __construct(
        private readonly DlqRepository $repository,
    ) {
    }

    public function prune(
        int $olderThanHours = 168,
        bool $duplicatesOnly = false,
        bool $expiredOnly = false,
        bool $dryRun = false,
        ?CarbonImmutable $referenceTime = null,
    ): PruneResult {
        $now = $referenceTime ?? CarbonImmutable::now();
        $cutoff = $now->subHours(max(0, $olderThanHours));
        $records = $this->repository->fetchAll();

        $duplicateIds = [];
        $expiredIds = [];

        if (!$expiredOnly) {
            // Keep the newest failed job per dedup key; mark older duplicates for pruning.
            $byKey = [];
            foreach ($records as $record) {
                $key = $this->dedupKey($record);
                $byKey[$key][] = $record;
            }
            foreach ($byKey as $group) {
                if (count($group) <= 1) {
                    continue;
                }
                usort($group, static fn (FailedJobRecord $a, FailedJobRecord $b): int => $b->id <=> $a->id);
                // Keep index 0 (newest), prune the rest
                foreach (array_slice($group, 1) as $dup) {
                    $duplicateIds[] = $dup->id;
                }
            }
        }

        if (!$duplicatesOnly) {
            $dupLookup = array_flip($duplicateIds);
            foreach ($records as $record) {
                if (isset($dupLookup[$record->id])) {
                    continue;
                }
                if ($record->failedAt->lessThanOrEqualTo($cutoff)) {
                    $expiredIds[] = $record->id;
                }
            }
        }

        $allIds = array_values(array_unique(array_merge($duplicateIds, $expiredIds)));
        if (!$dryRun && $allIds !== []) {
            $this->repository->deleteByIds($allIds);
        }

        return new PruneResult(
            dryRun: $dryRun,
            prunedCount: count($allIds),
            duplicateCount: count($duplicateIds),
            expiredCount: count($expiredIds),
            duplicateIds: $duplicateIds,
            expiredIds: $expiredIds,
        );
    }

    private function dedupKey(FailedJobRecord $record): string
    {
        if ($record->uuid !== null && $record->uuid !== '') {
            return 'uuid:' . $record->uuid;
        }

        return 'payload:' . hash('sha256', "{$record->connection}|{$record->queue}|{$record->payload}");
    }
}
