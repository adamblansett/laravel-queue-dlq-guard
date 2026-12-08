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

    public function test_quarantine_command_renders_table_of_poison_jobs(): void
    {
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\ImportOrders',
            exception: 'Illuminate\\Database\\Eloquent\\ModelNotFoundException: Order 12 not found',
            queue: 'imports',
            uuid: 'poison-uuid-1',
        );
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\SendEmail',
            exception: 'RuntimeException: Connection refused',
            queue: 'emails',
            uuid: 'transient-uuid-1',
        );

        $exitCode = Artisan::call('queue:dlq:quarantine');
        $this->assertSame(0, $exitCode);

        $output = Artisan::output();
        $this->assertStringContainsString('Quarantined Poison Jobs: 1 job(s).', $output);
        $this->assertStringContainsString('poison-uuid-1', $output);
        $this->assertStringContainsString('imports', $output);
        $this->assertStringContainsString('App\\Jobs\\ImportOrders', $output);
        $this->assertStringContainsString('HIGH', $output);
        $this->assertStringNotContainsString('App\\Jobs\\SendEmail', $output);
    }

    public function test_quarantine_command_handles_empty_state_and_queue_filter(): void
    {
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\SendEmail',
            exception: 'RuntimeException: Connection refused',
            queue: 'emails',
        );

        $this->artisan('queue:dlq:quarantine', ['--queue' => 'payments'])
            ->expectsOutputToContain('Quarantined Poison Jobs: 0 job(s).')
            ->expectsOutputToContain('No quarantined poison jobs matched the current filter.')
            ->assertExitCode(0);
    }

    public function test_quarantine_command_exports_json_file(): void
    {
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\ChargeInvoice',
            exception: 'InvalidArgumentException: Missing customer ID',
            queue: 'payments',
            uuid: 'json-poison-1',
        );
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\SendReceipt',
            exception: 'RuntimeException: Gateway 502',
            queue: 'payments',
            uuid: 'json-transient-1',
        );

        $exportPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dlq_quarantine_' . bin2hex(random_bytes(6)) . '.json';

        try {
            $exitCode = Artisan::call('queue:dlq:quarantine', [
                '--queue' => 'payments',
                '--export' => $exportPath,
                '--format' => 'json',
            ]);

            $this->assertSame(0, $exitCode);
            $this->assertFileExists($exportPath);

            $decoded = json_decode((string) file_get_contents($exportPath), true);
            $this->assertIsArray($decoded);
            $this->assertCount(1, $decoded);
            $this->assertSame('json-poison-1', $decoded[0]['uuid']);
            $this->assertSame('payments', $decoded[0]['queue']);
            $this->assertSame('App\\Jobs\\ChargeInvoice', $decoded[0]['job_class']);
            $this->assertSame('InvalidArgumentException', $decoded[0]['exception_class']);
            $this->assertSame('high', $decoded[0]['risk_level']);
            $this->assertNotEmpty($decoded[0]['signature_hash']);
            $this->assertContains('deterministic_exception:InvalidArgumentException', $decoded[0]['reasons']);
        } finally {
            @unlink($exportPath);
        }
    }

    public function test_quarantine_command_exports_csv_file(): void
    {
        $this->insertFailedJob(
            jobClass: 'App\\Jobs\\ImportCatalog',
            exception: 'JsonException: Syntax error',
            queue: 'imports',
            uuid: 'csv-poison-1',
        );

        $exportPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dlq_quarantine_' . bin2hex(random_bytes(6)) . '.csv';

        try {
            $exitCode = Artisan::call('queue:dlq:quarantine', [
                '--export' => $exportPath,
                '--format' => 'csv',
            ]);

            $this->assertSame(0, $exitCode);
            $this->assertFileExists($exportPath);

            $handle = fopen($exportPath, 'rb');
            $this->assertNotFalse($handle);

            try {
                $header = fgetcsv($handle, 0, ',', '"', '\\');
                $row = fgetcsv($handle, 0, ',', '"', '\\');
                $eof = fgetcsv($handle, 0, ',', '"', '\\');
            } finally {
                fclose($handle);
            }

            $this->assertSame(
                ['id', 'uuid', 'connection', 'queue', 'job_class', 'exception_class', 'signature_hash', 'risk_level', 'reasons', 'failed_at', 'exception_message'],
                $header,
            );
            $this->assertIsArray($row);
            $this->assertSame('csv-poison-1', $row[1]);
            $this->assertSame('imports', $row[3]);
            $this->assertSame('App\\Jobs\\ImportCatalog', $row[4]);
            $this->assertSame('JsonException', $row[5]);
            $this->assertFalse($eof);
        } finally {
            @unlink($exportPath);
        }
    }

    public function test_quarantine_command_rejects_unsupported_export_format(): void
    {
        $this->artisan('queue:dlq:quarantine', ['--format' => 'xml'])
            ->expectsOutputToContain('Unsupported export format "xml".')
            ->assertExitCode(1);
    }
}
