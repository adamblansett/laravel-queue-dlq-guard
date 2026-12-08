<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard;

use AdamBlansett\QueueDlqGuard\Console\Commands\InspectDlqCommand;
use AdamBlansett\QueueDlqGuard\Console\Commands\PruneSafeDlqCommand;
use AdamBlansett\QueueDlqGuard\Console\Commands\QuarantineDlqCommand;
use AdamBlansett\QueueDlqGuard\Console\Commands\ReplayDlqCommand;
use AdamBlansett\QueueDlqGuard\Services\DlqHealthEvaluator;
use AdamBlansett\QueueDlqGuard\Services\DlqInspector;
use AdamBlansett\QueueDlqGuard\Services\DlqMetricsExporter;
use AdamBlansett\QueueDlqGuard\Services\DlqRepository;
use AdamBlansett\QueueDlqGuard\Services\PoisonJobClassifier;
use AdamBlansett\QueueDlqGuard\Services\SafePruner;
use AdamBlansett\QueueDlqGuard\Services\SafeReplayEngine;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

final class QueueDlqGuardServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/queue-dlq-guard.php', 'queue-dlq-guard');

        $this->app->singleton(PoisonJobClassifier::class, function ($app): PoisonJobClassifier {
            /** @var array<string, mixed> $cfg */
            $cfg = $app['config']->get('queue-dlq-guard', []);
            /** @var list<string> $exceptions */
            $exceptions = is_array($cfg['poison_exceptions'] ?? null) ? array_values($cfg['poison_exceptions']) : [];

            return new PoisonJobClassifier(
                poisonExceptions: $exceptions,
                repeatThreshold: (int) ($cfg['poison_repeat_threshold'] ?? 3),
                windowMinutes: (int) ($cfg['poison_window_minutes'] ?? 60),
            );
        });

        $this->app->singleton(DlqRepository::class, function ($app): DlqRepository {
            /** @var array<string, mixed> $cfg */
            $cfg = $app['config']->get('queue-dlq-guard', []);
            $connection = isset($cfg['connection']) && is_string($cfg['connection']) && $cfg['connection'] !== ''
                ? $cfg['connection']
                : null;

            return new DlqRepository(
                db: $app->make(DatabaseManager::class),
                table: (string) ($cfg['failed_jobs_table'] ?? 'failed_jobs'),
                connection: $connection,
            );
        });

        $this->app->singleton(DlqInspector::class, function ($app): DlqInspector {
            /** @var array<string, mixed> $cfg */
            $cfg = $app['config']->get('queue-dlq-guard', []);
            /** @var array{total_failed?: int, signature_count?: int, poison_count?: int} $thresholds */
            $thresholds = is_array($cfg['alert_thresholds'] ?? null) ? $cfg['alert_thresholds'] : [];

            return new DlqInspector(
                repository: $app->make(DlqRepository::class),
                classifier: $app->make(PoisonJobClassifier::class),
                events: $app->make(Dispatcher::class),
                thresholds: $thresholds,
            );
        });

        $this->app->singleton(SafeReplayEngine::class, function ($app): SafeReplayEngine {
            return new SafeReplayEngine(
                repository: $app->make(DlqRepository::class),
                classifier: $app->make(PoisonJobClassifier::class),
                queues: $app->make(QueueFactory::class),
                events: $app->make(Dispatcher::class),
            );
        });

        $this->app->singleton(SafePruner::class, function ($app): SafePruner {
            return new SafePruner(
                repository: $app->make(DlqRepository::class),
            );
        });

        $this->app->singleton(DlqHealthEvaluator::class, function ($app): DlqHealthEvaluator {
            /** @var array<string, mixed> $cfg */
            $cfg = $app['config']->get('queue-dlq-guard', []);
            /** @var array{total_failed?: int, signature_count?: int, poison_count?: int} $thresholds */
            $thresholds = is_array($cfg['alert_thresholds'] ?? null) ? $cfg['alert_thresholds'] : [];

            return new DlqHealthEvaluator(
                inspector: $app->make(DlqInspector::class),
                thresholds: $thresholds,
            );
        });

        $this->app->singleton(DlqMetricsExporter::class, function ($app): DlqMetricsExporter {
            return new DlqMetricsExporter(
                inspector: $app->make(DlqInspector::class),
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/queue-dlq-guard.php' => config_path('queue-dlq-guard.php'),
            ], 'queue-dlq-guard-config');

            $this->commands([
                InspectDlqCommand::class,
                QuarantineDlqCommand::class,
                ReplayDlqCommand::class,
                PruneSafeDlqCommand::class,
            ]);
        }
    }
}
