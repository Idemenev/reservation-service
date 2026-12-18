# Reservation Service

A Laravel API for reserving a limited number of units. A pending reservation
holds capacity for 15 minutes. Confirmation makes the allocation permanent.
Cancelling or letting a hold expire releases its units. The
[MVP specification](docs/mvp.md) defines the HTTP contract and concurrency rules.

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
from `composer.lock` and generates the Laravel key. It applies the database
migrations and waits for Octane to become healthy. Expect HTTP `200` from `/up`.

The app runs PHP 8.5, Laravel 13 and Octane with two Swoole workers. The source
directory is mounted into the container. After editing PHP files, run
`docker compose exec app php artisan octane:reload` to refresh the workers.

PostgreSQL 18 initializes `reservation` for development and `reservation_test` for
PHPUnit on the first start of the data volume. Keep the generated `.env` with
that volume. PostgreSQL is accessible only inside the Compose network.

## Use the API

Provision a resource directly in the development database. The commands below
use the default Compose database and role.

```sh
id=$(docker compose exec -T postgres psql -U reservation -d reservation -qAt \
    -c 'INSERT INTO resources (capacity) VALUES (10) RETURNING id')
base=http://127.0.0.1:8000/api
curl --noproxy 127.0.0.1 "$base/resources/$id"
curl --noproxy 127.0.0.1 "$base/resources/$id/reservations" \
    -H 'Idempotency-Key: demo-1' -H 'Content-Type: application/json' \
    -d '{"quantity":2}'
```

Repeat the POST with the same key and quantity to retrieve the current state
without extending the hold. A different quantity returns `409`. Use the returned
reservation ID for one of the following operations.

| Request | Successful response |
| --- | --- |
| `POST /api/reservations/{id}/confirm` | `200` with the confirmed reservation |
| `DELETE /api/reservations/{id}` | `204` with no body |

Each write sets `READ COMMITTED` at the start of its transaction, then locks
the resource row before sampling PostgreSQL time. The service computes
availability from committed reservations without storing a counter.

## Verify

GitHub Actions runs the setup and these checks on native AMD64 and ARM64
runners for pushes and pull requests.

```sh
test "$(curl --noproxy 127.0.0.1 --max-time 5 -fsS -o /dev/null -w '%{http_code}' http://127.0.0.1:8000/up)" = 200
docker compose exec -T app composer check
```

`composer check` verifies the installed PHP platform requirements, runs PHPUnit,
analyzes the application and tests with Larastan at `max`, then runs Pint in
check mode. PHPUnit rebuilds the schema and clears fixtures in
`reservation_test`. Reserve that database for tests and run one suite at a time.

The HTTP tests start Octane on an ephemeral loopback port inside the app
container. Each server has its own state file and PostgreSQL application name.
The tests verify the Swoole master's parent PID before sending requests.
Test workers start with a `REPEATABLE READ` default to verify that each write
sets its own isolation level. Races hold a resource lock until two distinct
PostgreSQL sessions are waiting. A single-worker test checks response bodies,
committed rows and transaction state after each request. Run only these tests with
`docker compose exec -T app vendor/bin/phpunit --filter OctaneReservationTest`.

## Stop and restart

Run `docker compose down` to stop the services and keep the database volume.
Run `docker compose up --wait` to start them again. To rebuild the image and
reinstall dependencies after pulling changes, rerun `bin/setup`.
