<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Data;

final class ReplayResult
{
    /**
     * @param list<int> $replayedIds
     * @param list<int> $quarantinedIds
     * @param list<int> $deduplicatedIds
     */
    public function __construct(
        public readonly bool $dryRun,
        public readonly int $matchedCount,
        public readonly int $replayedCount,
        public readonly int $quarantinedCount,
        public readonly int $deduplicatedCount,
        public readonly int $delayMsApplied,
        public readonly array $replayedIds,
        public readonly array $quarantinedIds,
        public readonly array $deduplicatedIds,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'dry_run' => $this->dryRun,
            'matched_count' => $this->matchedCount,
            'replayed_count' => $this->replayedCount,
            'quarantined_count' => $this->quarantinedCount,
            'deduplicated_count' => $this->deduplicatedCount,
            'delay_ms_applied' => $this->delayMsApplied,
            'replayed_ids' => $this->replayedIds,
            'quarantined_ids' => $this->quarantinedIds,
            'deduplicated_ids' => $this->deduplicatedIds,
        ];
    }
}
