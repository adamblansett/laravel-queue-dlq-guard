# `adamblansett/laravel-queue-dlq-guard`

Dead-letter queue (DLQ) inspection, poison-message quarantine, rate-limited safe replay, and failure-spike alerting for Laravel 11 & 12 queues (`database`, `redis`, `sqs`).

> **Important Queue Replay Disclaimer (Prevent Duplicate Side Effects):**
> `laravel-queue-dlq-guard` is an open-source DLQ inspection and replay aid provided **"as is"**, without warranty of any kind, under the MIT License. Verify quarantine filters, idempotency guarantees, and DLQ replay rate limits in staging before replaying jobs to avoid duplicate side effects or unintended load.
> **AI & Automated Output Notice:** AI models and automated tools can make mistakes—outputs may be inaccurate, incomplete, outdated, or hallucinated and do not constitute financial, investment, accounting, tax, legal, or other professional advice. Always verify results independently with a qualified professional before acting or relying on them.
> **No Liability (Use at Your Own Risk):** Neither the author nor any contributors shall be held liable for any direct, indirect, incidental, consequential, financial, or other damages, losses, penalties, or decisions arising from the use of or reliance on this software or its outputs.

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
4. **Health Checks & Prometheus Metrics (`DlqHealthEvaluator`, `DlqMetricsExporter`):**
   - Exposes `ok` / `degraded` / `critical` DLQ health status for `/health` endpoints and Prometheus exposition text metrics (`laravel_dlq_failed_jobs_total`, `laravel_dlq_poison_jobs_total`, `laravel_dlq_signature_groups`).

---

## Artisan Commands

### 1. Inspect DLQ (`queue:dlq:inspect`)

```bash
# Human-readable grouped table
php artisan queue:dlq:inspect

# Filter by queue and emit JSON for CI / monitoring
php artisan queue:dlq:inspect --queue=payments --only-poison --check-thresholds --json
```

### 2. List & Export Quarantined Poison Jobs (`queue:dlq:quarantine`)

```bash
# List all quarantined poison jobs in a table
php artisan queue:dlq:quarantine

# Filter by queue and export to JSON or CSV for triage / incident response
php artisan queue:dlq:quarantine --queue=payments --export=storage/app/dlq-quarantine.json --format=json
php artisan queue:dlq:quarantine --queue=payments --export=storage/app/dlq-quarantine.csv --format=csv
```

### 3. Safe Replay (`queue:dlq:replay`)

```bash
# Always preview first with --dry-run
php artisan queue:dlq:replay --queue=emails --dry-run --exclude-poison --rate=50/s

# Replay up to 200 transient failures at 50 jobs/sec
php artisan queue:dlq:replay --queue=emails --limit=200 --rate=50/s --exclude-poison
```

### 4. Safe Prune (`queue:dlq:prune-safe`)

```bash
# Preview pruning duplicate UUIDs and rows older than 7 days (168h)
php artisan queue:dlq:prune-safe --older-than=168 --dry-run

# Execute non-interactively in scheduled maintenance
php artisan queue:dlq:prune-safe --older-than=168 --force
```

---

## Health Check & Prometheus Metrics Endpoints

### Laravel `/health` Endpoint (`DlqHealthEvaluator`)

```php
use AdamBlansett\QueueDlqGuard\Services\DlqHealthEvaluator;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;

Route::get('/health/dlq', function (DlqHealthEvaluator $evaluator): JsonResponse {
    $health = $evaluator->evaluate();

    return response()->json(
        $health,
        $health['status'] === 'critical' ? 503 : 200,
    );
});
```

Example JSON payload:

```json
{
  "status": "degraded",
  "total_failed": 4,
  "poison_count": 1,
  "signature_groups": 2,
  "reasons": [
    "failed_jobs_present:4",
    "poison_jobs_present:1"
  ]
}
```

### Prometheus Metrics Endpoint (`DlqMetricsExporter`)

```php
use AdamBlansett\QueueDlqGuard\Services\DlqMetricsExporter;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;

Route::get('/metrics/dlq', function (DlqMetricsExporter $exporter): Response {
    return response($exporter->toPrometheus(), 200, [
        'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
    ]);
});
```

Example Prometheus exposition output:

```text
# HELP laravel_dlq_failed_jobs_total Total number of failed jobs currently in the dead-letter queue.
# TYPE laravel_dlq_failed_jobs_total gauge
laravel_dlq_failed_jobs_total 4
# HELP laravel_dlq_poison_jobs_total Total number of failed jobs classified as poison messages.
# TYPE laravel_dlq_poison_jobs_total gauge
laravel_dlq_poison_jobs_total 1
# HELP laravel_dlq_signature_groups Number of distinct normalized failure signature groups in the dead-letter queue.
# TYPE laravel_dlq_signature_groups gauge
laravel_dlq_signature_groups 2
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
