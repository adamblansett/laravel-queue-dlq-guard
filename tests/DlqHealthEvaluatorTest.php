<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Tests;

use AdamBlansett\QueueDlqGuard\Events\DlqThresholdExceeded;
use AdamBlansett\QueueDlqGuard\Services\DlqHealthEvaluator;
use Illuminate\Support\Facades\Event;

final class DlqHealthEvaluatorTest extends TestCase
{
    public function test_returns_ok_when_dlq_is_empty(): void
    {
        $evaluator = $this->app->make(DlqHealthEvaluator::class);
        $health = $evaluator->evaluate();

        $this->assertSame('ok', $health['status']);
        $this->assertSame(0, $health['total_failed']);
        $this->assertSame(0, $health['poison_count']);
        $this->assertSame(0, $health['signature_groups']);
        $this->assertSame([], $health['reasons']);
    }

    public function test_returns_degraded_when_failed_jobs_exist_below_thresholds(): void
    {
        $this->app['config']->set('queue-dlq-guard.alert_thresholds', [
            'total_failed' => 10,
            'signature_count' => 5,
            'poison_count' => 3,
        ]);
        $this->app->forgetInstance(DlqHealthEvaluator::class);

        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\SendEmail',
            exception: 'RuntimeException: SMTP timeout',
        );
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\ImportUser',
            exception: 'Illuminate\\Database\\Eloquent\\ModelNotFoundException: User 99 not found',
        );

        $health = $this->app->make(DlqHealthEvaluator::class)->evaluate();

        $this->assertSame('degraded', $health['status']);
        $this->assertSame(2, $health['total_failed']);
        $this->assertSame(1, $health['poison_count']);
        $this->assertSame(2, $health['signature_groups']);
        $this->assertSame(['failed_jobs_present:2', 'poison_jobs_present:1'], $health['reasons']);
    }

    public function test_returns_critical_when_total_failed_threshold_is_exceeded(): void
    {
        $this->app['config']->set('queue-dlq-guard.alert_thresholds', [
            'total_failed' => 2,
            'signature_count' => 10,
            'poison_count' => 10,
        ]);
        $this->app->forgetInstance(DlqHealthEvaluator::class);

        $this->insertFailedJob(jobClass: 'App\\Jobs\\JobOne', exception: 'RuntimeException: Error A');
        $this->insertFailedJob(jobClass: 'App\\Jobs\\JobTwo', exception: 'RuntimeException: Error B');
        $this->insertFailedJob(jobClass: 'App\\Jobs\\JobThree', exception: 'RuntimeException: Error C');

        $health = $this->app->make(DlqHealthEvaluator::class)->evaluate();

        $this->assertSame('critical', $health['status']);
        $this->assertSame(3, $health['total_failed']);
        $this->assertSame(0, $health['poison_count']);
        $this->assertSame(3, $health['signature_groups']);
        $this->assertContains('total_failed_threshold_exceeded:3>2', $health['reasons']);
    }

    public function test_returns_critical_when_poison_or_signature_thresholds_exceeded_without_dispatching_events(): void
    {
        $this->app['config']->set('queue-dlq-guard.alert_thresholds', [
            'total_failed' => 50,
            'signature_count' => 1,
            'poison_count' => 1,
        ]);
        $this->app->forgetInstance(DlqHealthEvaluator::class);

        Event::fake([DlqThresholdExceeded::class]);

        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\SyncCustomer',
            exception: 'Illuminate\\Database\\Eloquent\\ModelNotFoundException: Customer 10 not found',
        );
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\SyncCustomer',
            exception: 'Illuminate\\Database\\Eloquent\\ModelNotFoundException: Customer 20 not found',
        );

        $health = $this->app->make(DlqHealthEvaluator::class)->evaluate();

        $this->assertSame('critical', $health['status']);
        $this->assertSame(2, $health['total_failed']);
        $this->assertSame(2, $health['poison_count']);
        $this->assertSame(1, $health['signature_groups']);
        $this->assertContains('poison_count_threshold_exceeded:2>1', $health['reasons']);
        $this->assertCount(2, $health['reasons']);
        $this->assertStringStartsWith('signature_count_threshold_exceeded:', $health['reasons'][1]);

        Event::assertNotDispatched(DlqThresholdExceeded::class);
    }
}
