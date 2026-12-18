<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\Resource;
use App\Services\ResourceService;
use Carbon\CarbonImmutable;
use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Psr7\Request;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Laravel\Octane\Swoole\ServerStateFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\DatabaseTestCase;

final class OctaneReservationTest extends DatabaseTestCase
{
    private CurlMultiHandler $handler;

    private Client $client;

    private string $applicationName;

    private function availablePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new RuntimeException('Could not allocate a loopback port.');
        }

        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->assertIsString($address);

        return (int) explode(':', $address)[1];
    }

    private function startOctane(int $workers = 2, ?int $port = null): int
    {
        $port ??= $this->availablePort();
        $this->applicationName = 'reservation-test-'.bin2hex(random_bytes(12));
        $state = new ServerStateFile(sys_get_temp_dir()."/{$this->applicationName}.json");
        $server = new Process([
            PHP_BINARY, 'artisan', 'octane:start', '--host=127.0.0.1', "--port=$port", "--workers=$workers",
        ], base_path(), [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'DB_DATABASE' => 'reservation_test',
            'DB_URL' => '',
            'PGAPPNAME' => $this->applicationName,
            // Each write must set READ COMMITTED even when the session default differs.
            'PGOPTIONS' => '-c default_transaction_isolation=repeatable\ read',
            'OCTANE_STATE_FILE' => $state->path(),
        ]);
        $server->start();
        $this->beforeApplicationDestroyed(static function () use ($server, $state): void {
            $server->stop();
            $state->delete();
        });

        $this->handler = new CurlMultiHandler(['select_timeout' => 0.01]);
        $this->client = new Client([
            'base_uri' => "http://127.0.0.1:$port",
            'handler' => $this->handler,
            'proxy' => '',
            'http_errors' => false,
            'timeout' => 20,
        ]);

        $deadline = microtime(true) + 10;
        do {
            if (! $server->isRunning()) {
                throw new RuntimeException($server->getOutput().$server->getErrorOutput());
            }

            // Only our Swoole master writes its PID after binding the port.
            $master = $state->read()['masterProcessId'];
            if (is_int($master)) {
                $parent = $server->getPid();
                $this->assertNotNull($parent);
                $this->assertStringContainsString("\nPPid:\t$parent\n", (string) file_get_contents("/proc/$master/status"));

                try {
                    if ($this->client->request('GET', '/up', ['timeout' => 1])->getStatusCode() === 200) {
                        return $port;
                    }
                } catch (ConnectException) {
                    // The worker is still starting.
                }
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);

        $this->fail('Octane did not start. '.$server->getOutput().$server->getErrorOutput());
    }

    public function test_a_healthy_server_on_the_requested_port_cannot_pass_as_our_child(): void
    {
        $port = $this->startOctane(workers: 1);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Port $port is already in use");
        $this->startOctane(workers: 1, port: $port);
    }

    private function createRequest(Resource $resource, string $key, int $quantity = 1): Request
    {
        return new Request('POST', "/api/resources/{$resource->id}/reservations", [
            'Content-Type' => 'application/json',
            'Idempotency-Key' => $key,
        ], json_encode(['quantity' => $quantity], JSON_THROW_ON_ERROR));
    }

    private function assertPendingResponse(ResponseInterface $response, Reservation $row): void
    {
        $this->assertSame('pending', $row->status);
        $this->assertSame([
            'id' => $row->id,
            'resource_id' => $row->resource_id,
            'quantity' => $row->quantity,
            'status' => $row->status,
            'expires_at' => $row->expires_at->toISOString(),
        ], json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * Hold the resource until distinct HTTP workers are blocked in PostgreSQL.
     * The default connection observes fresh snapshots outside the lock transaction.
     *
     * @param  list<Request>  $requests
     * @param  (Closure(ConnectionInterface): void)|null  $beforeRelease
     * @return array<int, ResponseInterface>
     */
    private function race(Resource $resource, array $requests, ?Closure $beforeRelease = null): array
    {
        $this->startOctane();
        $locker = DB::build(config()->array('database.connections.pgsql'));
        $promises = $locker->transaction(function () use ($locker, $resource, $requests, $beforeRelease) {
            $locker->table('resources')->where('id', $resource->id)->lockForUpdate()->firstOrFail();

            $pending = array_map(fn (Request $request) => $this->client->sendAsync($request), $requests);
            $required = min(2, count($requests));
            $deadline = microtime(true) + 10;
            do {
                $this->handler->tick();
                $waiting = DB::scalar(<<<'SQL'
                    SELECT count(DISTINCT pid)
                    FROM pg_stat_activity
                    WHERE datname = current_database() AND application_name = ?
                      AND wait_event_type = 'Lock' AND query ILIKE '%resources%for update%'
                    SQL, [$this->applicationName]);
                if ($waiting === $required) {
                    $beforeRelease?->__invoke($locker);

                    return $pending;
                }
            } while (microtime(true) < $deadline);

            $this->fail("Expected $required blocked PostgreSQL sessions. Found ".var_export($waiting, true));
        });

        $responses = [];
        foreach ($promises as $promise) {
            $responses[] = $promise->wait();
        }
        $this->assertContainsOnlyInstancesOf(ResponseInterface::class, $responses);

        return $responses;
    }

    public function test_one_hundred_requests_cannot_oversell_ten_units(): void
    {
        $resource = Resource::create(['capacity' => 10]);
        $requests = [];
        for ($i = 0; $i < 100; $i++) {
            $requests[] = $this->createRequest($resource, "key-$i");
        }

        $responses = $this->race($resource, $requests);
        $codes = array_count_values(array_map(fn (ResponseInterface $r) => $r->getStatusCode(), $responses));

        $this->assertSame(10, $codes[201] ?? 0);
        $this->assertSame(90, $codes[409] ?? 0);
        $this->assertDatabaseCount('reservations', 10);
        $this->assertSame(0, app(ResourceService::class)->withAvailability($resource->id)->available);
    }

    public function test_concurrent_retries_share_one_reservation_and_deadline(): void
    {
        $resource = Resource::create(['capacity' => 2]);
        $request = $this->createRequest($resource, 'same', 2);
        $responses = $this->race($resource, array_fill(0, 10, $request));
        $row = Reservation::sole();
        $this->assertSame($resource->id, $row->resource_id);
        $this->assertSame(2, $row->quantity);
        $codes = [];
        foreach ($responses as $response) {
            $codes[] = $response->getStatusCode();
            $this->assertPendingResponse($response, $row);
        }
        sort($codes);
        $this->assertSame([...array_fill(0, 9, 200), 201], $codes);
        $this->assertSame(0, app(ResourceService::class)->withAvailability($resource->id)->available);
    }

    public function test_competing_quantities_cannot_reuse_a_key(): void
    {
        $resource = Resource::create(['capacity' => 10]);
        [$two, $three] = $this->race($resource, [
            $this->createRequest($resource, 'same', 2),
            $this->createRequest($resource, 'same', 3),
        ]);

        $winner = Reservation::sole();
        $this->assertContains($winner->quantity, [2, 3]);
        $this->assertSame($winner->quantity === 2 ? [201, 409] : [409, 201], [
            $two->getStatusCode(), $three->getStatusCode(),
        ]);
        $this->assertSame(10 - $winner->quantity, app(ResourceService::class)->withAvailability($resource->id)->available);
    }

    public function test_confirm_and_cancel_have_one_winner(): void
    {
        $resource = Resource::create(['capacity' => 1]);
        $reservation = $this->pending($resource);
        $path = "/api/reservations/{$reservation->id}";
        [$confirm, $cancel] = $this->race($resource, [
            new Request('POST', "$path/confirm"),
            new Request('DELETE', $path),
        ]);

        $state = $reservation->refresh()->status;
        $this->assertContains($state, ['confirmed', 'cancelled']);
        $this->assertSame($state === 'confirmed' ? [200, 409] : [409, 204], [
            $confirm->getStatusCode(), $cancel->getStatusCode(),
        ]);
        $this->assertSame($state === 'confirmed' ? 0 : 1, app(ResourceService::class)->withAvailability($resource->id)->available);
    }

    /** @param  'confirm'|'cancel'|'create'  $operation */
    #[DataProvider('blockedWrites')]
    public function test_writes_check_expiry_after_the_lock_wait(string $operation, int $code, int $available): void
    {
        $resource = Resource::create(['capacity' => 1]);
        $reservation = $this->pending($resource);
        $request = match ($operation) {
            'confirm' => new Request('POST', "/api/reservations/{$reservation->id}/confirm"),
            'cancel' => new Request('DELETE', "/api/reservations/{$reservation->id}"),
            'create' => $this->createRequest($resource, 'replacement'),
        };
        [$response] = $this->race($resource, [$request], function (ConnectionInterface $locker) use ($reservation): void {
            $locker->table('reservations')->where('id', $reservation->id)
                ->update(['expires_at' => DB::raw('clock_timestamp()')]);
        });

        $this->assertSame($code, $response->getStatusCode());
        $this->assertSame('pending', $reservation->refresh()->status);
        $this->assertSame($available, app(ResourceService::class)->withAvailability($resource->id)->available);
    }

    /** @return iterable<string, array{'confirm'|'cancel'|'create', int, int}> */
    public static function blockedWrites(): iterable
    {
        yield 'confirm' => ['confirm', 409, 1];
        yield 'cancel' => ['cancel', 409, 1];
        yield 'create' => ['create', 201, 0];
    }

    private function pending(Resource $resource): Reservation
    {
        $reservation = Reservation::pending($resource->id, 'race', 1, CarbonImmutable::now());
        $reservation->save();

        return $reservation;
    }

    public function test_rollback_releases_capacity_and_key_for_another_connection(): void
    {
        $resource = Resource::create(['capacity' => 1]);
        Reservation::created(function (): never {
            $this->assertSame(1, DB::transactionLevel());
            $this->assertDatabaseCount('reservations', 1);
            throw new RuntimeException('Failure after insert');
        });

        $this->withoutExceptionHandling();
        try {
            $this->postJson("/api/resources/{$resource->id}/reservations", ['quantity' => 1], ['Idempotency-Key' => 'retry']);
            $this->fail('Expected the insert to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Failure after insert', $exception->getMessage());
        }

        $this->assertSame(0, DB::transactionLevel());
        $this->assertDatabaseCount('reservations', 0);
        $this->assertSame(1, app(ResourceService::class)->withAvailability($resource->id)->available);
        $this->startOctane();
        $this->assertSame(201, $this->client->send($this->createRequest($resource, 'retry'))->getStatusCode());
        $this->assertSame('retry', Reservation::sole()->idempotency_key);
    }

    public function test_a_single_worker_keeps_no_input_or_transaction_from_previous_requests(): void
    {
        $a = Resource::create(['capacity' => 2]);
        $b = Resource::create(['capacity' => 4]);
        $this->startOctane(workers: 1);

        $created = $this->client->send($this->createRequest($a, 'first'));
        $this->assertSame(201, $created->getStatusCode());
        $pid = $this->idleBackend();
        $first = Reservation::sole();
        $this->assertDatabaseHas('reservations', ['resource_id' => $a->id, 'quantity' => 1, 'idempotency_key' => 'first']);
        $this->assertPendingResponse($created, $first);

        $conflict = $this->client->send($this->createRequest($a, 'first', 2));
        $this->assertSame(409, $conflict->getStatusCode());
        $this->assertSame($pid, $this->idleBackend());
        $this->assertSame(['message' => 'This key was used with a different quantity.'],
            json_decode((string) $conflict->getBody(), true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame($first->getRawOriginal(), Reservation::sole()->getRawOriginal());

        $missing = $this->createRequest($b, 'ignored', 3)->withoutHeader('Idempotency-Key');
        $invalid = $this->client->send($missing);
        $this->assertSame(422, $invalid->getStatusCode());
        $this->assertSame($pid, $this->idleBackend());
        $message = 'The idempotency key field is required.';
        $this->assertSame(['message' => $message, 'errors' => ['idempotency_key' => [$message]]],
            json_decode((string) $invalid->getBody(), true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame($first->getRawOriginal(), Reservation::sole()->getRawOriginal());

        $next = $this->client->send($this->createRequest($b, 'second', 3));
        $this->assertSame(201, $next->getStatusCode());
        $this->assertSame($pid, $this->idleBackend());
        $this->assertDatabaseCount('reservations', 2);
        $this->assertSame($first->getRawOriginal(), $first->fresh()?->getRawOriginal());
        $this->assertDatabaseHas('reservations', ['resource_id' => $b->id, 'quantity' => 3, 'idempotency_key' => 'second']);
        $this->assertPendingResponse($next, Reservation::where('resource_id', $b->id)->sole());
    }

    private function idleBackend(): int
    {
        $pid = DB::scalar(<<<'SQL'
            SELECT CASE WHEN count(*) = 1 AND bool_and(state = 'idle' AND xact_start IS NULL)
                        THEN min(pid) END
            FROM pg_stat_activity
            WHERE datname = current_database() AND application_name = ?
            SQL, [$this->applicationName]);
        $this->assertIsInt($pid);

        return $pid;
    }
}
