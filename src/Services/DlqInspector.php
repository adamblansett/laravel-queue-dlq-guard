<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Services;

use AdamBlansett\QueueDlqGuard\Data\DlqGroupSummary;
use AdamBlansett\QueueDlqGuard\Data\FailedJobRecord;
use AdamBlansett\QueueDlqGuard\Data\PoisonClassification;
use AdamBlansett\QueueDlqGuard\Data\ReplayFilter;
use AdamBlansett\QueueDlqGuard\Events\DlqThresholdExceeded;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;

final class DlqInspector
{
    /**
     * @param array{total_failed?: int, signature_count?: int, poison_count?: int} $thresholds
     */
    public function __construct(
        private readonly DlqRepository $repository,
        private readonly PoisonJobClassifier $classifier,
        private readonly Dispatcher $events,
        private readonly array $thresholds = [],
    ) {
    }

    /**
     * @return array{
     *   total_failed: int,
     *   poison_count: int,
     *   groups: list<DlqGroupSummary>,
     *   records: list<FailedJobRecord>,
     *   classifications: array<int, PoisonClassification>
     * }
     */
    public function inspect(
        ?ReplayFilter $filter = null,
        bool $checkThresholds = true,
        ?CarbonImmutable $referenceTime = null,
    ): array {
        $records = $this->repository->fetchAll($filter);
        $classifications = $this->classifier->classifyBatch($records, $referenceTime);

        /** @var array<string, list<FailedJobRecord>> $grouped */
        $grouped = [];
        $poisonCount = 0;

        foreach ($records as $record) {
            $c = $classifications[$record->id];
            if ($c->isPoison) {
                $poisonCount++;
            }
            $groupKey = "{$record->connection}|{$record->queue}|{$c->signatureHash}";
            $grouped[$groupKey][] = $record;
        }

        $summaries = [];
        foreach ($grouped as $items) {
            $first = $items[0];
            $c = $classifications[$first->id];
            $oldest = $first->failedAt;
            $newest = $first->failedAt;

            foreach ($items as $item) {
                if ($item->failedAt->lessThan($oldest)) {
                    $oldest = $item->failedAt;
                }
                if ($item->failedAt->greaterThan($newest)) {
                    $newest = $item->failedAt;
                }
            }

            $summaries[] = new DlqGroupSummary(
                jobClass: $first->jobClass,
                exceptionClass: $first->exceptionClass,
                signatureHash: $c->signatureHash,
                queue: $first->queue,
                connection: $first->connection,
                count: count($items),
                oldestFailedAt: $oldest,
                newestFailedAt: $newest,
                riskLevel: $c->riskLevel,
                isPoison: $c->isPoison,
                reasons: $c->reasons,
                sampleMessage: $first->exceptionMessage,
            );
        }

        usort($summaries, static fn (DlqGroupSummary $a, DlqGroupSummary $b): int => $b->count <=> $a->count);

        if ($checkThresholds) {
            $this->evaluateThresholds(count($records), $poisonCount, $summaries);
        }

        return [
            'total_failed' => count($records),
            'poison_count' => $poisonCount,
            'groups' => $summaries,
            'records' => $records,
            'classifications' => $classifications,
        ];
    }

    /**
     * @param list<DlqGroupSummary> $summaries
     */
    private function evaluateThresholds(int $totalFailed, int $poisonCount, array $summaries): void
    {
        $totalLimit = $this->thresholds['total_failed'] ?? 0;
        if ($totalLimit > 0 && $totalFailed > $totalLimit) {
            $this->events->dispatch(new DlqThresholdExceeded(
                metric: 'total_failed',
                currentValue: $totalFailed,
                threshold: $totalLimit,
                context: ['groups' => count($summaries)],
            ));
        }

        $poisonLimit = $this->thresholds['poison_count'] ?? 0;
        if ($poisonLimit > 0 && $poisonCount > $poisonLimit) {
            $this->events->dispatch(new DlqThresholdExceeded(
                metric: 'poison_count',
                currentValue: $poisonCount,
                threshold: $poisonLimit,
                context: ['total_failed' => $totalFailed],
            ));
        }

        $sigLimit = $this->thresholds['signature_count'] ?? 0;
        if ($sigLimit > 0) {
            foreach ($summaries as $summary) {
                if ($summary->count > $sigLimit) {
                    $this->events->dispatch(new DlqThresholdExceeded(
                        metric: 'signature_count',
                        currentValue: $summary->count,
                        threshold: $sigLimit,
                        context: [
                            'signature_hash' => $summary->signatureHash,
                            'job_class' => $summary->jobClass,
                            'exception_class' => $summary->exceptionClass,
                        ],
                    ));
                }
            }
        }
    }
}
