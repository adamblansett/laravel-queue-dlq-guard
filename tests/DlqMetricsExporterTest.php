<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Tests;

use AdamBlansett\QueueDlqGuard\Data\ReplayFilter;
use AdamBlansett\QueueDlqGuard\Services\DlqMetricsExporter;

final class DlqMetricsExporterTest extends TestCase
{
    public function test_exports_valid_prometheus_exposition_format_for_empty_dlq(): void
    {
        $output = $this->app->make(DlqMetricsExporter::class)->toPrometheus();

        $this->assertStringEndsWith("\n", $output);
        $this->assertStringContainsString('# HELP laravel_dlq_failed_jobs_total ', $output);
        $this->assertStringContainsString('# TYPE laravel_dlq_failed_jobs_total gauge', $output);
        $this->assertStringContainsString("laravel_dlq_failed_jobs_total 0\n", $output);

        $this->assertStringContainsString('# HELP laravel_dlq_poison_jobs_total ', $output);
        $this->assertStringContainsString('# TYPE laravel_dlq_poison_jobs_total gauge', $output);
        $this->assertStringContainsString("laravel_dlq_poison_jobs_total 0\n", $output);

        $this->assertStringContainsString('# HELP laravel_dlq_signature_groups ', $output);
        $this->assertStringContainsString('# TYPE laravel_dlq_signature_groups gauge', $output);
        $this->assertStringContainsString("laravel_dlq_signature_groups 0\n", $output);
    }

    public function test_exports_accurate_prometheus_metrics_for_mixed_failed_jobs(): void
    {
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\SyncOrder',
            exception: 'Illuminate\\Database\\Eloquent\\ModelNotFoundException: Order 1 not found',
            queue: 'orders',
        );
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\SyncOrder',
            exception: 'Illuminate\\Database\\Eloquent\\ModelNotFoundException: Order 2 not found',
            queue: 'orders',
        );
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\SendEmail',
            exception: 'RuntimeException: SMTP reset',
            queue: 'emails',
        );

        $output = $this->app->make(DlqMetricsExporter::class)->toPrometheus();

        $this->assertMatchesRegularExpression('/^laravel_dlq_failed_jobs_total 3$/m', $output);
        $this->assertMatchesRegularExpression('/^laravel_dlq_poison_jobs_total 2$/m', $output);
        $this->assertMatchesRegularExpression('/^laravel_dlq_signature_groups 2$/m', $output);
    }

    public function test_supports_filtering_by_queue_when_exporting_prometheus_metrics(): void
    {
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\ChargeCard',
            exception: 'InvalidArgumentException: Missing currency',
            queue: 'payments',
        );
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\SendEmail',
            exception: 'RuntimeException: Timeout',
            queue: 'emails',
        );

        $output = $this->app->make(DlqMetricsExporter::class)
            ->toPrometheus(new ReplayFilter(queue: 'payments'));

        $this->assertMatchesRegularExpression('/^laravel_dlq_failed_jobs_total 1$/m', $output);
        $this->assertMatchesRegularExpression('/^laravel_dlq_poison_jobs_total 1$/m', $output);
        $this->assertMatchesRegularExpression('/^laravel_dlq_signature_groups 1$/m', $output);
    }
}
