<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Console\Commands;

use AdamBlansett\QueueDlqGuard\Data\ReplayFilter;
use AdamBlansett\QueueDlqGuard\Services\SafeReplayEngine;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

final class ReplayDlqCommand extends Command
{
    protected $signature = 'queue:dlq:replay
        {--queue= : Filter by queue name}
        {--connection= : Filter by queue connection}
        {--job= : Filter by job class substring}
        {--exception= : Filter by exception class substring}
        {--since= : Filter failures at or after timestamp}
        {--until= : Filter failures at or before timestamp}
        {--limit= : Maximum jobs to replay}
        {--delay-ms= : Delay between replayed jobs in milliseconds}
        {--rate= : Replay rate limit, e.g. 50/s or 120/m}
        {--dry-run : Preview replay without dispatching or deleting}
        {--exclude-poison : Skip and quarantine poison jobs (default)}
        {--include-poison : Allow replaying jobs classified as poison}
        {--json : Output machine-readable JSON}';

    protected $description = 'Safely replay filtered dead-letter jobs with poison quarantine, deduplication, dry-run, and rate limiting';

    public function handle(SafeReplayEngine $engine): int
    {
        $rateOpt = $this->option('rate');
        $delayOpt = $this->option('delay-ms');

        $delayMs = (int) config('queue-dlq-guard.replay.default_delay_ms', 20);
        if (is_string($rateOpt) && $rateOpt !== '') {
            $delayMs = ReplayFilter::parseRateToDelayMs($rateOpt) ?? $delayMs;
        } elseif ($delayOpt !== null && $delayOpt !== '') {
            $delayMs = max(0, (int) $delayOpt);
        }

        $limitOpt = $this->option('limit');
        $limit = $limitOpt !== null && $limitOpt !== ''
            ? max(1, (int) $limitOpt)
            : (int) config('queue-dlq-guard.replay.default_limit', 500);

        $excludePoison = (bool) config('queue-dlq-guard.replay.exclude_poison_by_default', true);
        if ((bool) $this->option('exclude-poison')) {
            $excludePoison = true;
        }
        if ((bool) $this->option('include-poison')) {
            $excludePoison = false;
        }

        $sinceOpt = $this->option('since');
        $untilOpt = $this->option('until');

        $filter = new ReplayFilter(
            queue: is_string($this->option('queue')) && $this->option('queue') !== '' ? $this->option('queue') : null,
            connection: is_string($this->option('connection')) && $this->option('connection') !== '' ? $this->option('connection') : null,
            jobClass: is_string($this->option('job')) && $this->option('job') !== '' ? $this->option('job') : null,
            exceptionClass: is_string($this->option('exception')) && $this->option('exception') !== '' ? $this->option('exception') : null,
            since: is_string($sinceOpt) && $sinceOpt !== '' ? CarbonImmutable::parse($sinceOpt) : null,
            until: is_string($untilOpt) && $untilOpt !== '' ? CarbonImmutable::parse($untilOpt) : null,
            limit: $limit,
            delayMs: $delayMs,
            dryRun: (bool) $this->option('dry-run'),
            excludePoison: $excludePoison,
        );

        $result = $engine->replay($filter);

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($result->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $mode = $result->dryRun ? '[DRY-RUN] ' : '';
        $this->info(
            "{$mode}Matched {$result->matchedCount} job(s): replayed {$result->replayedCount}, quarantined {$result->quarantinedCount} poison, skipped {$result->deduplicatedCount} duplicate(s) (delay {$result->delayMsApplied}ms).",
        );

        return self::SUCCESS;
    }
}
