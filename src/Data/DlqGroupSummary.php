<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Data;

use Carbon\CarbonImmutable;

final class DlqGroupSummary
{
    /**
     * @param list<string> $reasons
     */
    public function __construct(
        public readonly string $jobClass,
        public readonly string $exceptionClass,
        public readonly string $signatureHash,
        public readonly string $queue,
        public readonly string $connection,
        public readonly int $count,
        public readonly CarbonImmutable $oldestFailedAt,
        public readonly CarbonImmutable $newestFailedAt,
        public readonly string $riskLevel,
        public readonly bool $isPoison,
        public readonly array $reasons,
        public readonly string $sampleMessage,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'job_class' => $this->jobClass,
            'exception_class' => $this->exceptionClass,
            'signature_hash' => $this->signatureHash,
            'queue' => $this->queue,
            'connection' => $this->connection,
            'count' => $this->count,
            'oldest_failed_at' => $this->oldestFailedAt->toIso8601String(),
            'newest_failed_at' => $this->newestFailedAt->toIso8601String(),
            'risk_level' => $this->riskLevel,
            'is_poison' => $this->isPoison,
            'reasons' => $this->reasons,
            'sample_message' => $this->sampleMessage,
        ];
    }
}
