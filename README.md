# Reservation Service

A Laravel API for reserving a limited number of units. The current stage is
[Foundation](docs/foundation.md). Only the built-in health route is available.
The [MVP specification](docs/mvp.md) describes the next stage.

## Start locally

Use Docker with Compose v2 or newer, a POSIX shell, OpenSSL and curl. The same
setup runs on ARM64 and AMD64. PHP, Composer and PostgreSQL run in containers.

From the repository root, run

```sh
bin/setup
curl --noproxy 127.0.0.1 -i http://127.0.0.1:8000/up
```

On first use, the script creates a local `.env` with a random database password,
records the host user and group IDs, builds the PHP image, installs dependencies
from `composer.lock` and generates the Laravel key. It waits for PostgreSQL and
Octane to become healthy. Expect HTTP `200` from `/up`.

The app runs PHP 8.5, Laravel 13 and Octane with two Swoole workers. The source
directory is mounted into the container. After editing PHP files, run
`docker compose exec app php artisan octane:reload` to refresh the workers.

PostgreSQL 18 initializes `reservation` for development and `reservation_test` for
PHPUnit on the first start of the data volume. Keep the generated `.env` with
that volume. PostgreSQL is accessible only inside the Compose network.

## Verify

GitHub Actions runs the setup and these checks on native AMD64 and ARM64
runners for pushes and pull requests.

```sh
test "$(curl --noproxy 127.0.0.1 --max-time 5 -fsS -o /dev/null -w '%{http_code}' http://127.0.0.1:8000/up)" = 200
docker compose exec -T app composer check
```

`composer check` verifies the installed PHP platform requirements, runs PHPUnit,
analyzes the application and tests with Larastan at `max`, then runs Pint in
check mode. The database test opens two independent sessions in the same test
database and compares their PostgreSQL backend IDs.

## Stop and restart

Run `docker compose down` to stop the services and keep the database volume.
Run `docker compose up --wait` to start them again. To rebuild the image and
reinstall dependencies after pulling changes, rerun `bin/setup`.
