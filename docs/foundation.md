# Foundation

**Status** — Approved on 2026-12-18.

Foundation → Reservation API → Final Review

Foundation delivers a reproducible Laravel runtime and a working test environment.
The [MVP specification](mvp.md) defines the schema, business rules, endpoints and
acceptance scenarios for the Reservation API stage.

## Plan

1. Start from Laravel 13. Keep the API runtime and built-in health route. Remove
   sample migrations and unused frontend, auth and background job setup.
2. Run Octane with Swoole and PostgreSQL 18 in Docker Compose. Build the PHP 8.5
   image for both CPU architectures. Isolate the test database from development.
3. Add PHPUnit smoke tests, Larastan at `max`, Pint and GitHub Actions. Document
   setup, checks and shutdown in the README. Use the same commands locally and in CI.

## Acceptance criteria

- [ ] A clean checkout builds and starts with Docker Compose on both
      `linux/arm64` and `linux/amd64`. No host PHP, Composer or Node.js is required.
- [ ] Composer installs from the committed lock file and passes
      `composer check-platform-reqs`. PHP 8.5 loads the pinned Swoole extension
      and `pdo_pgsql`. Laravel reports version 13.x.
- [ ] An HTTP request to `GET /up` through the running Octane Swoole server returns
      `200` on both architectures. This is an operational probe outside `/api`.
- [ ] PHPUnit boots Laravel and queries PostgreSQL 18 in the test database.
      Two simultaneously open connections report different `pg_backend_pid()`
      values against that same database. No application tables are required.
- [ ] PHPUnit, Larastan at `max` and `pint --test` pass locally. GitHub Actions
      runs all checks and the HTTP probe on both ARM64 and AMD64 on pushes
      and pull requests.
- [ ] The README reproduces these checks from a clean checkout. No credentials,
      reservation code or domain migrations are committed in this stage.

## Compatibility check · 2026-12-18

Published requirements overlap. Composer resolution, image builds and runtime
checks remain part of Foundation.

| Component | Evidence |
| --- | --- |
| PHP 8.5 and Laravel 13 | [Laravel 13](https://laravel.com/docs/13.x/releases) supports PHP 8.5. [Octane 2.28.0](https://packagist.org/packages/laravel/octane#v2.28.0) requires `^13.30.0` on this Laravel branch. |
| Swoole | [Octane](https://laravel.com/docs/13.x/octane#swoole) supports Swoole. The [PECL changelog](https://pecl.php.net/package-changelog.php?package=swoole) lists PHP 8.5 support in 6.2.0. Choose a stable compatible patch during the build. |
| PostgreSQL and Docker | [Laravel](https://laravel.com/docs/13.x/database#introduction) supports PostgreSQL 18. The official [PHP CLI](https://github.com/docker-library/official-images/blob/master/library/php) and [PostgreSQL](https://github.com/docker-library/official-images/blob/master/library/postgres) manifests list both target architectures for `php:8.5-cli` and `postgres:18`. |
| Quality tools | The [Laravel 13 skeleton](https://github.com/laravel/laravel/blob/13.x/composer.json) uses [PHPUnit 12.5](https://phpunit.de/supported-versions.html) and [Pint 1.x](https://packagist.org/packages/laravel/pint). [Larastan 3.16](https://packagist.org/packages/larastan/larastan#v3.16.0) accepts Illuminate 13 and requires PHPStan `^2.4`. |
