<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Services;

use AdamBlansett\QueueDlqGuard\Data\FailedJobRecord;
use AdamBlansett\QueueDlqGuard\Data\ReplayFilter;
use AdamBlansett\QueueDlqGuard\Data\ReplayResult;
use AdamBlansett\QueueDlqGuard\Events\PoisonJobQuarantined;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Factory as QueueFactory;

final class SafeReplayEngine
{
    /** @var Closure(int): void */
    private Closure $sleeper;

    /**
     * @param (Closure(int): void)|null $sleeper Receives delay in milliseconds
     */
    public function __construct(
        private readonly DlqRepository $repository,
        private readonly PoisonJobClassifier $classifier,
        private readonly QueueFactory $queues,
        private readonly Dispatcher $events,
        ?Closure $sleeper = null,
    ) {
        $this->sleeper = $sleeper ?? static function (int $delayMs): void {
            if ($delayMs > 0) {
                usleep($delayMs * 1000);
            }
        };
    }

    public function setSleeper(Closure $sleeper): void
    {
        $this->sleeper = $sleeper;
    }

    public function replay(ReplayFilter $filter, ?CarbonImmutable $referenceTime = null): ReplayResult
    {
        $records = $this->repository->fetchAll($filter);
        $classifications = $this->classifier->classifyBatch($records, $referenceTime);

        $seenKeys = [];
        $replayedIds = [];
        $quarantinedIds = [];
        $deduplicatedIds = [];
        $replayedSoFar = 0;

        foreach ($records as $record) {
            if ($filter->limit !== null && $replayedSoFar >= $filter->limit) {
                break;
            }

            $dedupKey = $this->dedupKey($record);
            if (isset($seenKeys[$dedupKey])) {
                $deduplicatedIds[] = $record->id;
                continue;
            }
            $seenKeys[$dedupKey] = true;

            $classification = $classifications[$record->id];
            if ($filter->excludePoison && $classification->isPoison) {
                $quarantinedIds[] = $record->id;
                if (!$filter->dryRun) {
                    $this->events->dispatch(new PoisonJobQuarantined($record, $classification));
                }
                continue;
            }

            if (!$filter->dryRun) {
                if ($replayedSoFar > 0 && $filter->delayMs > 0) {
                    ($this->sleeper)($filter->delayMs);
                }

                $this->queues
                    ->connection($record->connection)
                    ->pushRaw($record->payload, $record->queue);

                $this->repository->deleteByIds([$record->id]);
            }

            $replayedIds[] = $record->id;
            $replayedSoFar++;
        }

        return new ReplayResult(
            dryRun: $filter->dryRun,
            matchedCount: count($records),
            replayedCount: count($replayedIds),
            quarantinedCount: count($quarantinedIds),
            deduplicatedCount: count($deduplicatedIds),
            delayMsApplied: $filter->delayMs,
            replayedIds: $replayedIds,
            quarantinedIds: $quarantinedIds,
            deduplicatedIds: $deduplicatedIds,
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
