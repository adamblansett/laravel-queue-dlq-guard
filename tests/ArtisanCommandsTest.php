<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Tests;

use AdamBlansett\QueueDlqGuard\Services\DlqRepository;
use AdamBlansett\QueueDlqGuard\Services\SafeReplayEngine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;

final class ArtisanCommandsTest extends TestCase
{
    public function test_inspect_command_outputs_valid_json_summary(): void
    {
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\ImportOrders',
            exception: 'Illuminate\\Database\\Eloquent\\ModelNotFoundException: Order 12 not found',
            queue: 'imports',
        );
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\SendEmail',
            exception: 'RuntimeException: Connection refused',
            queue: 'emails',
        );

        $exitCode = Artisan::call('queue:dlq:inspect', ['--json' => true]);
        $this->assertSame(0, $exitCode);

        $decoded = json_decode(Artisan::output(), true);
        $this->assertIsArray($decoded);
        $this->assertSame(2, $decoded['total_failed']);
        $this->assertSame(1, $decoded['poison_count']);
        $this->assertCount(2, $decoded['groups']);
    }

    public function test_inspect_command_renders_table_for_humans(): void
    {
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\WebhookDispatch',
            exception: 'RuntimeException: 504 Gateway Timeout',
            queue: 'webhooks',
        );

        $this->artisan('queue:dlq:inspect')
            ->expectsOutputToContain('DLQ Summary: 1 failed job(s), 0 poison-risk job(s).')
            ->expectsOutputToContain('App\\Jobs\\WebhookDispatch')
            ->assertExitCode(0);
    }

    public function test_replay_command_supports_dry_run_exclude_poison_and_rate_json(): void
    {
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\SendEmail',
            exception: 'RuntimeException: Timeout',
            queue: 'default',
        );
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\BadInput',
            exception: 'InvalidArgumentException: Missing tenant',
            queue: 'default',
        );

        $this->app->make(SafeReplayEngine::class)->setSleeper(static function (): void {});

        $exitCode = Artisan::call('queue:dlq:replay', [
            '--dry-run' => true,
            '--exclude-poison' => true,
            '--rate' => '50/s',
            '--json' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $decoded = json_decode(Artisan::output(), true);
        $this->assertTrue($decoded['dry_run']);
        $this->assertSame(1, $decoded['replayed_count']);
        $this->assertSame(1, $decoded['quarantined_count']);
        $this->assertSame(20, $decoded['delay_ms_applied']);
    }

    public function test_prune_safe_command_prunes_duplicates_and_expired_jobs_with_force(): void
    {
        $now = CarbonImmutable::now();

        // Duplicate UUID pair -> 1 pruned
        $this->insertFailedJob(uuid: 'same-uuid', failedAt: $now->subHours(2));
        $this->insertFailedJob(uuid: 'same-uuid', failedAt: $now->subHours(1));

        // Expired job -> 1 pruned
        $this->insertFailedJob(uuid: 'old-uuid', failedAt: $now->subHours(240));

        // Fresh job -> kept
        $this->insertFailedJob(uuid: 'fresh-uuid', failedAt: $now->subHours(1));

        $exitCode = Artisan::call('queue:dlq:prune-safe', [
            '--older-than' => 168,
            '--force' => true,
            '--json' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $decoded = json_decode(Artisan::output(), true);
        $this->assertFalse($decoded['dry_run']);
        $this->assertSame(2, $decoded['pruned_count']);
        $this->assertSame(1, $decoded['duplicate_count']);
        $this->assertSame(1, $decoded['expired_count']);
        $this->assertSame(2, $this->app->make(DlqRepository::class)->count());
    }

    public function test_prune_safe_command_aborts_when_confirmation_is_declined(): void
    {
        $this->insertFailedJob(uuid: 'dup-confirm');
        $this->insertFailedJob(uuid: 'dup-confirm');

        $this->artisan('queue:dlq:prune-safe')
            ->expectsConfirmation('Prune 1 failed job(s) (1 duplicate, 0 expired)?', 'no')
            ->expectsOutputToContain('Prune aborted.')
            ->assertExitCode(0);

        $this->assertSame(2, $this->app->make(DlqRepository::class)->count());
    }
}
