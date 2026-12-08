<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Tests;

use AdamBlansett\QueueDlqGuard\QueueDlqGuardServiceProvider;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('failed_jobs');
        Schema::create('failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->nullable()->index();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
    }

    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            QueueDlqGuardServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
    }

    protected function insertFailedJob(
        string $jobClass = 'App\\Jobs\\ProcessInvoice',
        string $exception = "RuntimeException: Connection timed out in /app/Jobs/ProcessInvoice.php:42\nStack trace:\n#0 {main}",
        string $queue = 'default',
        string $connection = 'database',
        ?string $uuid = null,
        ?CarbonImmutable $failedAt = null,
    ): int {
        $uuid ??= 'job-' . bin2hex(random_bytes(8));
        $payload = (string) json_encode([
            'uuid' => $uuid,
            'displayName' => $jobClass,
            'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
            'data' => [
                'commandName' => $jobClass,
                'command' => 'O:26:"App\\Jobs\\ProcessInvoice":0:{}',
            ],
        ]);

        return (int) DB::table('failed_jobs')->insertGetId([
            'uuid' => $uuid,
            'connection' => $connection,
            'queue' => $queue,
            'payload' => $payload,
            'exception' => $exception,
            'failed_at' => ($failedAt ?? CarbonImmutable::now())->toDateTimeString(),
        ]);
    }
}
