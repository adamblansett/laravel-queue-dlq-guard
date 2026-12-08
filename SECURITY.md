# Security Policy

## Supported Versions

| Version | Supported |
| --- | --- |
| 0.1.x | Yes |

## Reporting a Vulnerability

If you discover a security vulnerability in `adamblansett/laravel-queue-dlq-guard`, please **do not** open a public GitHub issue.

Instead, report it privately via GitHub Security Advisories on [adamblansett/laravel-queue-dlq-guard](https://github.com/adamblansett/laravel-queue-dlq-guard/security/advisories/new) or contact the maintainer directly through the repository's GitHub profile.

Please include:

- A description of the vulnerability and potential impact (e.g., payload injection, unserialize handling, SQL injection in `failed_jobs` queries, or sensitive payload leakage in exports/logs).
- Steps to reproduce or a minimal proof of concept.
- The affected PHP and Laravel versions.

We aim to acknowledge reports within 72 hours and coordinate a fix before public disclosure.

## Operational Security Notes

- **Job Payloads & Exports:** `failed_jobs` payloads and exception messages may contain PII, tenant identifiers, or secrets. Treat JSON/CSV exports from `queue:dlq:quarantine --export` as sensitive operational artifacts and store them in access-controlled locations.
- **Health & Metrics Endpoints:** Do not expose `/metrics` or detailed DLQ health diagnostics publicly without authentication, IP allowlisting, or internal network isolation.
