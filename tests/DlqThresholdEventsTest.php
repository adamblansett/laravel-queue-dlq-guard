<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Tests;

use AdamBlansett\QueueDlqGuard\Events\DlqThresholdExceeded;
use AdamBlansett\QueueDlqGuard\Services\DlqInspector;
use Illuminate\Support\Facades\Event;

final class DlqThresholdEventsTest extends TestCase
{
    public function test_dispatches_dlq_threshold_exceeded_events_when_thresholds_breached(): void
    {
        $this->app['config']->set('queue-dlq-guard.alert_thresholds', [
            'total_failed' => 2,
            'signature_count' => 1,
            'poison_count' => 1,
        ]);
        $this->app->forgetInstance(DlqInspector::class);

        Event::fake([DlqThresholdExceeded::class]);

        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\SyncUser',
            exception: 'Illuminate\\Database\\Eloquent\\ModelNotFoundException: User 1',
        );
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\SyncUser',
            exception: 'Illuminate\\Database\\Eloquent\\ModelNotFoundException: User 2',
        );
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\SendNotification',
            exception: 'RuntimeException: Network error',
        );

        $inspector = $this->app->make(DlqInspector::class);
        $inspector->inspect(checkThresholds: true);

        Event::assertDispatched(DlqThresholdExceeded::class, static fn (DlqThresholdExceeded $e): bool => $e->metric === 'total_failed' && $e->currentValue === 3);
        Event::assertDispatched(DlqThresholdExceeded::class, static fn (DlqThresholdExceeded $e): bool => $e->metric === 'poison_count' && $e->currentValue === 2);
        Event::assertDispatched(DlqThresholdExceeded::class, static fn (DlqThresholdExceeded $e): bool => $e->metric === 'signature_count' && $e->currentValue === 2);
    }
}
