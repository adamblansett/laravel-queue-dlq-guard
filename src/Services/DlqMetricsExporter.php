<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Services;

use AdamBlansett\QueueDlqGuard\Data\ReplayFilter;
use Carbon\CarbonImmutable;

final class DlqMetricsExporter
{
    public function __construct(
        private readonly DlqInspector $inspector,
    ) {
    }

    public function toPrometheus(?ReplayFilter $filter = null, ?CarbonImmutable $referenceTime = null): string
    {
        $report = $this->inspector->inspect(
            filter: $filter,
            checkThresholds: false,
            referenceTime: $referenceTime,
        );

        $totalFailed = $report['total_failed'];
        $poisonCount = $report['poison_count'];
        $signatureGroups = count($report['groups']);

        $lines = [
            '# HELP laravel_dlq_failed_jobs_total Total number of failed jobs currently in the dead-letter queue.',
            '# TYPE laravel_dlq_failed_jobs_total gauge',
            "laravel_dlq_failed_jobs_total {$totalFailed}",
            '# HELP laravel_dlq_poison_jobs_total Total number of failed jobs classified as poison messages.',
            '# TYPE laravel_dlq_poison_jobs_total gauge',
            "laravel_dlq_poison_jobs_total {$poisonCount}",
            '# HELP laravel_dlq_signature_groups Number of distinct normalized failure signature groups in the dead-letter queue.',
            '# TYPE laravel_dlq_signature_groups gauge',
            "laravel_dlq_signature_groups {$signatureGroups}",
        ];

        return implode("\n", $lines) . "\n";
    }
}
