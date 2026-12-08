<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Tests;

use AdamBlansett\QueueDlqGuard\Data\ReplayFilter;
use AdamBlansett\QueueDlqGuard\Events\PoisonJobQuarantined;
use AdamBlansett\QueueDlqGuard\Services\DlqRepository;
use AdamBlansett\QueueDlqGuard\Services\SafeReplayEngine;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Support\Facades\Event;

final class SafeReplayEngineTest extends TestCase
{
    public function test_dry_run_previews_without_dispatching_or_deleting(): void
    {
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\SendReceipt',
            exception: 'RuntimeException: Transient timeout',
            queue: 'emails',
            connection: 'redis',
        );
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\SyncModel',
            exception: 'Illuminate\\Database\\Eloquent\\ModelNotFoundException: Missing model 5',
            queue: 'emails',
            connection: 'redis',
        );

        $pushed = [];
        $this->mockQueueConnections($pushed);

        $engine = $this->app->make(SafeReplayEngine::class);
        $result = $engine->replay(new ReplayFilter(
            queue: 'emails',
            dryRun: true,
            excludePoison: true,
        ));

        $this->assertTrue($result->dryRun);
        $this->assertSame(2, $result->matchedCount);
        $this->assertSame(1, $result->replayedCount);
        $this->assertSame(1, $result->quarantinedCount);
        $this->assertSame([], $pushed);
        $this->assertSame(2, $this->app->make(DlqRepository::class)->count());
    }

    public function test_live_replay_quarantines_poison_deduplicates_uuids_and_throttles_rate(): void
    {
        Event::fake([PoisonJobQuarantined::class]);

        $now = CarbonImmutable::parse('2026-12-08T12:00:00Z');
        $transient1 = $this->insertFailedJob(
            jobClass: 'App\\Jobs\\ChargeCard',
            exception: 'RuntimeException: Gateway 502',
            queue: 'payments',
            connection: 'sqs',
            uuid: 'dup-uuid-1',
            failedAt: $now->subMinutes(10),
        );
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\ChargeCard',
            exception: 'RuntimeException: Gateway 502',
            queue: 'payments',
            connection: 'sqs',
            uuid: 'dup-uuid-1',
            failedAt: $now->subMinutes(9),
        );
        $transient2 = $this->insertFailedJob(
            jobClass: 'App\\Jobs\\SendEmail',
            exception: 'RuntimeException: Temporary DNS failure',
            queue: 'payments',
            connection: 'database',
            uuid: 'unique-uuid-2',
            failedAt: $now->subMinutes(8),
        );
        $poisonId = $this->insertFailedJob(
            jobClass: 'App\\Jobs\\BrokenPayload',
            exception: 'Illuminate\\Validation\\ValidationException: The given data was invalid',
            queue: 'payments',
            connection: 'redis',
            uuid: 'poison-uuid-3',
            failedAt: $now->subMinutes(7),
        );

        $pushed = [];
        $this->mockQueueConnections($pushed);

        $sleeps = [];
        $engine = $this->app->make(SafeReplayEngine::class);
        $engine->setSleeper(static function (int $ms) use (&$sleeps): void {
            $sleeps[] = $ms;
        });

        $delayMs = ReplayFilter::parseRateToDelayMs('50/s');
        $this->assertSame(20, $delayMs);

        $result = $engine->replay(new ReplayFilter(
            queue: 'payments',
            delayMs: $delayMs ?? 0,
            dryRun: false,
            excludePoison: true,
        ), $now);

        $this->assertSame(4, $result->matchedCount);
        $this->assertSame(2, $result->replayedCount);
        $this->assertSame(1, $result->quarantinedCount);
        $this->assertSame(1, $result->deduplicatedCount);
        $this->assertSame([$transient1, $transient2], $result->replayedIds);
        $this->assertSame([$poisonId], $result->quarantinedIds);

        // Throttled only between replayed jobs (1 sleep for 2 jobs)
        $this->assertSame([20], $sleeps);

        // Replayed across sqs + database connections
        $this->assertCount(2, $pushed);
        $this->assertSame('sqs', $pushed[0]['connection']);
        $this->assertSame('database', $pushed[1]['connection']);

        // Quarantined poison job + deduplicated row remain in failed_jobs
        $this->assertSame(2, $this->app->make(DlqRepository::class)->count());

        Event::assertDispatched(PoisonJobQuarantined::class, static function (PoisonJobQuarantined $e) use ($poisonId): bool {
            return $e->job->id === $poisonId && $e->classification->isPoison;
        });
    }

    public function test_filters_by_job_exception_and_time_window(): void
    {
        $t1 = CarbonImmutable::parse('2026-12-08T10:00:00Z');
        $t2 = CarbonImmutable::parse('2026-12-08T11:30:00Z');

        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\OldJob',
            exception: 'RuntimeException: timeout',
            failedAt: $t1,
        );
        $targetId = $this->insertFailedJob(
            jobClass: 'App\\Jobs\\ReportExport',
            exception: 'RuntimeException: socket closed',
            failedAt: $t2,
        );

        $pushed = [];
        $this->mockQueueConnections($pushed);

        $engine = $this->app->make(SafeReplayEngine::class);
        $result = $engine->replay(new ReplayFilter(
            jobClass: 'ReportExport',
            exceptionClass: 'RuntimeException',
            since: CarbonImmutable::parse('2026-12-08T11:00:00Z'),
            until: CarbonImmutable::parse('2026-12-08T12:00:00Z'),
        ), $t2);

        $this->assertSame([$targetId], $result->replayedIds);
        $this->assertCount(1, $pushed);
    }

    /**
     * @param list<array{connection: string, queue: ?string, payload: string}> $pushed
     */
    private function mockQueueConnections(array &$pushed): void
    {
        $factory = new class ($pushed) implements QueueFactory {
            /** @param list<array{connection: string, queue: ?string, payload: string}> $pushed */
            public function __construct(private array &$pushed)
            {
            }

            public function connection($name = null): Queue
            {
                $conn = (string) ($name ?? 'default');
                $pushed = &$this->pushed;

                return new class ($conn, $pushed) implements Queue {
                    /** @param list<array{connection: string, queue: ?string, payload: string}> $pushed */
                    public function __construct(
                        private readonly string $connectionName,
                        private array &$pushed,
                    ) {
                    }

                    public function size($queue = null) { return 0; }
                    public function push($job, $data = '', $queue = null) { return null; }
                    public function pushOn($queue, $job, $data = '') { return null; }
                    public function pushRaw($payload, $queue = null, array $options = [])
                    {
                        $this->pushed[] = [
                            'connection' => $this->connectionName,
                            'queue' => $queue,
                            'payload' => $payload,
                        ];

                        return 'mock-id';
                    }
                    public function later($delay, $job, $data = '', $queue = null) { return null; }
                    public function laterOn($queue, $delay, $job, $data = '') { return null; }
                    public function bulk($jobs, $data = '', $queue = null) { return null; }
                    public function pop($queue = null) { return null; }
                    public function getConnectionName() { return $this->connectionName; }
                    public function setConnectionName($name) { return $this; }
                };
            }
        };

        $this->app->instance(QueueFactory::class, $factory);
        $this->app->forgetInstance(SafeReplayEngine::class);
    }
}
