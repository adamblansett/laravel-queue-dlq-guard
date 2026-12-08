# Contributing to Laravel Queue DLQ Guard

Thank you for considering contributing to `adamblansett/laravel-queue-dlq-guard`!

## Local Setup

1. Fork and clone the repository.
2. Install dependencies:

   ```bash
   composer install
   ```

3. Run syntax lint and the PHPUnit / Orchestra Testbench suite:

   ```bash
   find src tests config -name '*.php' -print0 | xargs -0 -n1 php -l
   vendor/bin/phpunit
   ```

4. Validate `composer.json`:

   ```bash
   composer validate --strict
   ```

## Coding Standards

- Target **PHP 8.2+** with `declare(strict_types=1);` in every PHP file.
- Maintain compatibility with **Laravel 11 and 12** (`illuminate/*: ^11.0|^12.0`).
- Keep replay and pruning operations safe by default: never alter `--dry-run` or poison quarantine safeguards without explicit opt-in flags and tests.
- Add Orchestra Testbench tests in `tests/` for every new service, Artisan command, event, or bug fix.

## Pull Request Process

1. Create a feature or fix branch from `main`.
2. Ensure all existing and new tests pass (`vendor/bin/phpunit --testdox`).
3. Update `README.md` and `CHANGELOG.md` if you add or change user-facing behavior or configuration options.
4. Keep commits focused and descriptive.
