<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Console\Commands;

use AdamBlansett\QueueDlqGuard\Services\SafePruner;
use Illuminate\Console\Command;

final class PruneSafeDlqCommand extends Command
{
    protected $signature = 'queue:dlq:prune-safe
        {--older-than= : Prune failed jobs older than N hours (default from config)}
        {--duplicates-only : Prune duplicate failed jobs only}
        {--expired-only : Prune expired failed jobs only}
        {--dry-run : Preview prune counts without deleting}
        {--force : Skip interactive confirmation}
        {--json : Output machine-readable JSON}';

    protected $description = 'Safely prune verified duplicate or expired dead-letter jobs';

    public function handle(SafePruner $pruner): int
    {
        $olderThanOpt = $this->option('older-than');
        $olderThanHours = $olderThanOpt !== null && $olderThanOpt !== ''
            ? max(0, (int) $olderThanOpt)
            : (int) config('queue-dlq-guard.prune.default_older_than_hours', 168);

        $duplicatesOnly = (bool) $this->option('duplicates-only');
        $expiredOnly = (bool) $this->option('expired-only');
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');

        $preview = $pruner->prune(
            olderThanHours: $olderThanHours,
            duplicatesOnly: $duplicatesOnly,
            expiredOnly: $expiredOnly,
            dryRun: true,
        );

        if ($dryRun || $preview->prunedCount === 0) {
            if ((bool) $this->option('json')) {
                $this->line((string) json_encode($preview->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            } else {
                $prefix = $dryRun ? '[DRY-RUN] ' : '';
                $this->info("{$prefix}Would prune {$preview->prunedCount} failed job(s) ({$preview->duplicateCount} duplicate, {$preview->expiredCount} expired).");
            }

            return self::SUCCESS;
        }

        if (!$force && !$this->confirm("Prune {$preview->prunedCount} failed job(s) ({$preview->duplicateCount} duplicate, {$preview->expiredCount} expired)?")) {
            $this->warn('Prune aborted.');

            return self::SUCCESS;
        }

        $result = $pruner->prune(
            olderThanHours: $olderThanHours,
            duplicatesOnly: $duplicatesOnly,
            expiredOnly: $expiredOnly,
            dryRun: false,
        );

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($result->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info("Pruned {$result->prunedCount} failed job(s) ({$result->duplicateCount} duplicate, {$result->expiredCount} expired).");

        return self::SUCCESS;
    }
}
