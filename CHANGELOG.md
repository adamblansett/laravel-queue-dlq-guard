# Changelog

All notable changes to `adamblansett/laravel-queue-dlq-guard` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.2.0] - 2026-12-29

### Added

- Added `.github/workflows/release-verify.yml` to run strict `composer validate`, PHP syntax linting, and PHPUnit across PHP 8.2, 8.3, and 8.4 on published releases and manual dispatch.

### Changed

- Tagged `v0.2.0` release for Packagist version synchronization (no `version` key in `composer.json`).

## [0.1.0] - 2026-12-08

### Added

- **Poison Job Classification (`PoisonJobClassifier`):** Normalized failure signature hashing (stripping numeric IDs, UUIDs, and timestamps), deterministic poison exception detection, payload deserialization failure detection, and configurable poison-loop window detection.
- **DLQ Inspection (`DlqInspector` & `queue:dlq:inspect`):** Grouped DLQ summaries by `(connection, queue, signatureHash)` with `--queue`, `--connection`, `--since`, `--only-poison`, `--check-thresholds`, and `--json` output.
- **Quarantine Inspection & Export (`QuarantineDlqCommand` & `queue:dlq:quarantine`):** Dedicated Artisan command to list quarantined poison jobs and export them to JSON or CSV via `--export` and `--format`.
- **Safe Rate-Limited Replay (`SafeReplayEngine` & `queue:dlq:replay`):** Filtered replay with poison exclusion/quarantine by default, UUID/payload deduplication, `--dry-run` preview mode, and `--rate` / `--delay-ms` throttling.
- **Safe Pruning (`SafePruner` & `queue:dlq:prune-safe`):** Duplicate UUID and retention-based pruning with `--dry-run` and interactive confirmation (`--force` for scheduled runs).
- **Health Check Evaluator (`DlqHealthEvaluator`):** Structured `ok` / `degraded` / `critical` health payload suitable for Laravel `/health` endpoints.
- **Prometheus Metrics Exporter (`DlqMetricsExporter`):** Exposition text format output (`laravel_dlq_failed_jobs_total`, `laravel_dlq_poison_jobs_total`, `laravel_dlq_signature_groups`).
- **Alert Events:** `PoisonJobQuarantined` and `DlqThresholdExceeded` domain events for downstream Slack, email, PagerDuty, or webhook alerting.
