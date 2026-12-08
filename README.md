# `adamblansett/laravel-queue-dlq-guard`

Dead-letter queue (DLQ) inspection, poison-message quarantine, rate-limited safe replay, and failure-spike alerting for Laravel 11 & 12 queues (`database`, `redis`, `sqs`).

---

## 60-Second Quickstart

```bash
composer require adamblansett/laravel-queue-dlq-guard
```

Publish the optional configuration file:

```bash
php artisan vendor:publish --tag=queue-dlq-guard-config
```

Inspect your failed jobs safely:

```bash
php artisan queue:dlq:inspect
php artisan queue:dlq:replay --dry-run --exclude-poison --rate=50/s
```

---

## Core Capabilities

1. **Poison Job Classifier (`PoisonJobClassifier`):**
   - Groups `failed_jobs` rows by normalized `(jobClass, exceptionClass, normalizedMessage)` signature hash (stripping numeric IDs, UUIDs, and timestamps).
   - Flags deterministic exceptions (`ModelNotFoundException`, `ValidationException`, `InvalidArgumentException`, `TypeError`, `JsonException`, `DecryptException`, deserialization failures) and high-frequency poison loops within a configurable window.
2. **Safe Replay Engine (`SafeReplayEngine`):**
   - Supports filtering by `--queue`, `--connection`, `--job`, `--exception`, `--since`, `--until`, and `--limit`.
   - Excludes and quarantines poison jobs by default (`--exclude-poison`), deduplicates by `uuid` (or payload signature), enforces rate limits (`--rate=50/s` or `--delay-ms`), and previews safely via `--dry-run`.
3. **Failure-Spike Alerting (`Events`):**
   - Dispatches `PoisonJobQuarantined` and `DlqThresholdExceeded` so applications can wire Slack, email, PagerDuty, or webhook alerts.

---

## Artisan Commands

### 1. Inspect DLQ (`queue:dlq:inspect`)

```bash
# Human-readable grouped table
php artisan queue:dlq:inspect

# Filter by queue and emit JSON for CI / monitoring
php artisan queue:dlq:inspect --queue=payments --only-poison --check-thresholds --json
```

### 2. Safe Replay (`queue:dlq:replay`)

```bash
# Always preview first with --dry-run
php artisan queue:dlq:replay --queue=emails --dry-run --exclude-poison --rate=50/s

# Replay up to 200 transient failures at 50 jobs/sec
php artisan queue:dlq:replay --queue=emails --limit=200 --rate=50/s --exclude-poison
```

### 3. Safe Prune (`queue:dlq:prune-safe`)

```bash
# Preview pruning duplicate UUIDs and rows older than 7 days (168h)
php artisan queue:dlq:prune-safe --older-than=168 --dry-run

# Execute non-interactively in scheduled maintenance
php artisan queue:dlq:prune-safe --older-than=168 --force
```

---

## Wiring Alert Events (`EventServiceProvider` / `AppServiceProvider`)

```php
use AdamBlansett\QueueDlqGuard\Events\DlqThresholdExceeded;
use AdamBlansett\QueueDlqGuard\Events\PoisonJobQuarantined;
use Illuminate\Support\Facades\Event;

Event::listen(PoisonJobQuarantined::class, function (PoisonJobQuarantined $event): void {
    logger()->warning('Poison job quarantined from DLQ replay', [
        'job' => $event->job->jobClass,
        'signature' => $event->classification->signatureHash,
        'reasons' => $event->classification->reasons,
    ]);
});

Event::listen(DlqThresholdExceeded::class, function (DlqThresholdExceeded $event): void {
    // Dispatch Slack / PagerDuty / webhook alert
    logger()->error("DLQ threshold exceeded: {$event->metric}", [
        'current' => $event->currentValue,
        'threshold' => $event->threshold,
    ]);
});
```

---

## Production Runbook Tips

1. **Always dry-run first:** Run `queue:dlq:replay --dry-run` to confirm `matched_count`, `quarantined_count`, and `deduplicated_count` before dispatching anything back to production workers.
2. **Throttle downstream recovery:** Use `--rate=25/s` or `--rate=50/s` when recovering from third-party API outages so replayed bursts don't immediately re-trip rate limits or connection pools.
3. **Never blindly run `queue:retry all`:** Let `PoisonJobClassifier` quarantine deterministic exceptions (`ModelNotFoundException`, payload deserialization errors) while you ship a code fix or data backfill.
4. **Schedule periodic inspection:** Run `php artisan queue:dlq:inspect --check-thresholds --json` on a 5-minute scheduler hook to trigger `DlqThresholdExceeded` early.

## License

MIT © 2026 [Adam Blansett](https://github.com/adamblansett)
