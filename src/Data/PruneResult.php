<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Data;

final class PruneResult
{
    /**
     * @param list<int> $duplicateIds
     * @param list<int> $expiredIds
     */
    public function __construct(
        public readonly bool $dryRun,
        public readonly int $prunedCount,
        public readonly int $duplicateCount,
        public readonly int $expiredCount,
        public readonly array $duplicateIds,
        public readonly array $expiredIds,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'dry_run' => $this->dryRun,
            'pruned_count' => $this->prunedCount,
            'duplicate_count' => $this->duplicateCount,
            'expired_count' => $this->expiredCount,
            'duplicate_ids' => $this->duplicateIds,
            'expired_ids' => $this->expiredIds,
        ];
    }
}
