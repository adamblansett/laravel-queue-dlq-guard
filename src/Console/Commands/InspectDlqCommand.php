<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Console\Commands;

use AdamBlansett\QueueDlqGuard\Data\DlqGroupSummary;
use AdamBlansett\QueueDlqGuard\Data\ReplayFilter;
use AdamBlansett\QueueDlqGuard\Services\DlqInspector;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

final class InspectDlqCommand extends Command
{
    protected $signature = 'queue:dlq:inspect
        {--queue= : Filter by queue name}
        {--connection= : Filter by queue connection}
        {--since= : Filter failures at or after ISO/strtotime date}
        {--only-poison : Show only groups flagged as poison risk}
        {--check-thresholds : Dispatch DlqThresholdExceeded events when thresholds are breached}
        {--json : Output machine-readable JSON}';

    protected $description = 'Inspect dead-letter (failed) jobs grouped by job class, exception signature, age, and poison risk';

    public function handle(DlqInspector $inspector): int
    {
        $sinceRaw = $this->option('since');
        $since = is_string($sinceRaw) && $sinceRaw !== '' ? CarbonImmutable::parse($sinceRaw) : null;

        $filter = new ReplayFilter(
            queue: is_string($this->option('queue')) && $this->option('queue') !== '' ? $this->option('queue') : null,
            connection: is_string($this->option('connection')) && $this->option('connection') !== '' ? $this->option('connection') : null,
            since: $since,
        );

        $report = $inspector->inspect(
            filter: $filter,
            checkThresholds: (bool) $this->option('check-thresholds'),
        );

        $groups = $report['groups'];
        if ((bool) $this->option('only-poison')) {
            $groups = array_values(array_filter(
                $groups,
                static fn (DlqGroupSummary $g): bool => $g->isPoison,
            ));
        }

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode([
                'total_failed' => $report['total_failed'],
                'poison_count' => $report['poison_count'],
                'groups' => array_map(
                    static fn (DlqGroupSummary $g): array => $g->toArray(),
                    $groups,
                ),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info("DLQ Summary: {$report['total_failed']} failed job(s), {$report['poison_count']} poison-risk job(s).");

        if ($groups === []) {
            $this->comment('No failed jobs matched the current filter.');

            return self::SUCCESS;
        }

        $rows = array_map(static fn (DlqGroupSummary $g): array => [
            $g->signatureHash,
            $g->queue,
            $g->jobClass,
            $g->exceptionClass,
            (string) $g->count,
            $g->oldestFailedAt->diffForHumans(short: true),
            $g->isPoison ? strtoupper($g->riskLevel) . ' (POISON)' : strtoupper($g->riskLevel),
        ], $groups);

        $this->table(
            ['Signature', 'Queue', 'Job Class', 'Exception', 'Count', 'Oldest Age', 'Poison Risk'],
            $rows,
        );

        return self::SUCCESS;
    }
}
