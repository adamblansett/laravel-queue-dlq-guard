<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Services;

use AdamBlansett\QueueDlqGuard\Data\ReplayFilter;
use Carbon\CarbonImmutable;

final class DlqHealthEvaluator
{
    /**
     * @param array{total_failed?: int, signature_count?: int, poison_count?: int} $thresholds
     */
    public function __construct(
        private readonly DlqInspector $inspector,
        private readonly array $thresholds = [],
    ) {
    }

    /**
     * @return array{
     *   status: 'ok'|'degraded'|'critical',
     *   total_failed: int,
     *   poison_count: int,
     *   signature_groups: int,
     *   reasons: list<string>
     * }
     */
    public function evaluate(?ReplayFilter $filter = null, ?CarbonImmutable $referenceTime = null): array
    {
        $report = $this->inspector->inspect(
            filter: $filter,
            checkThresholds: false,
            referenceTime: $referenceTime,
        );

        $totalFailed = $report['total_failed'];
        $poisonCount = $report['poison_count'];
        $groups = $report['groups'];
        $signatureGroups = count($groups);

        $reasons = [];
        $isCritical = false;

        $totalLimit = $this->thresholds['total_failed'] ?? 0;
        if ($totalLimit > 0 && $totalFailed > $totalLimit) {
            $isCritical = true;
            $reasons[] = "total_failed_threshold_exceeded:{$totalFailed}>{$totalLimit}";
        }

        $poisonLimit = $this->thresholds['poison_count'] ?? 0;
        if ($poisonLimit > 0 && $poisonCount > $poisonLimit) {
            $isCritical = true;
            $reasons[] = "poison_count_threshold_exceeded:{$poisonCount}>{$poisonLimit}";
        }

        $sigLimit = $this->thresholds['signature_count'] ?? 0;
        if ($sigLimit > 0) {
            foreach ($groups as $group) {
                if ($group->count > $sigLimit) {
                    $isCritical = true;
                    $reasons[] = "signature_count_threshold_exceeded:{$group->signatureHash}:{$group->count}>{$sigLimit}";
                }
            }
        }

        if ($isCritical) {
            $status = 'critical';
        } elseif ($totalFailed > 0 || $poisonCount > 0) {
            $status = 'degraded';
            if ($totalFailed > 0) {
                $reasons[] = "failed_jobs_present:{$totalFailed}";
            }
            if ($poisonCount > 0) {
                $reasons[] = "poison_jobs_present:{$poisonCount}";
            }
        } else {
            $status = 'ok';
        }

        return [
            'status' => $status,
            'total_failed' => $totalFailed,
            'poison_count' => $poisonCount,
            'signature_groups' => $signatureGroups,
            'reasons' => $reasons,
        ];
    }
}
