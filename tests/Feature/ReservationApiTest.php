<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\Resource;
use App\Services\ResourceService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DatabaseTestCase;

final class ReservationApiTest extends DatabaseTestCase
{
    public function test_create_replay_and_resource_scoped_case_sensitive_keys(): void
    {
        $first = Resource::create(['capacity' => 3]);
        $second = Resource::create(['capacity' => 2]);
        $url = "/api/resources/{$first->id}/reservations";
        $key = ['Idempotency-Key' => 'Seat A'];

        $this->getJson("/api/resources/{$first->id}")->assertExactJson([
            'id' => $first->id, 'capacity' => 3, 'available' => 3,
        ]);

        $created = $this->postJson($url, ['quantity' => 2], ['Idempotency-Key' => ' Seat A '])->assertCreated();
        $row = Reservation::sole();
        $created->assertExactJson([
            'id' => $row->id, 'resource_id' => $first->id, 'quantity' => 2,
            'status' => 'pending', 'expires_at' => $row->expires_at->toISOString(),
        ]);

        $this->postJson($url, ['quantity' => 1], ['Idempotency-Key' => 'seat a'])->assertCreated();
        $this->postJson($url, ['quantity' => 2], $key)->assertOk()->assertContent((string) $created->getContent());
        $this->postJson($url, ['quantity' => 1], $key)->assertConflict();
        $this->getJson("/api/resources/{$first->id}")->assertJsonPath('available', 0);
        $this->postJson("/api/resources/{$second->id}/reservations", ['quantity' => 1], $key)->assertCreated();
        $this->getJson("/api/resources/{$second->id}")->assertJsonPath('available', 1);
        $this->assertDatabaseCount('reservations', 3);
    }

    public function test_insufficient_capacity_does_not_claim_the_key(): void
    {
        $resource = Resource::create(['capacity' => 1]);
        $url = "/api/resources/{$resource->id}/reservations";
        $key = ['Idempotency-Key' => str_repeat('x', 255)];

        $this->postJson($url, ['quantity' => 2], $key)->assertConflict();
        $this->assertDatabaseCount('reservations', 0);
        $this->postJson($url, ['quantity' => 1], $key)->assertCreated();
    }

    public function test_read_and_create_count_only_confirmed_and_active_units(): void
    {
        $resource = Resource::create(['capacity' => 10]);
        $url = "/api/resources/{$resource->id}";
        $past = '2000-01-01T00:00:00Z';
        $future = '2100-01-01T00:00:00Z';
        foreach ([
            ['confirmed', 2, $past],
            ['pending', 3, $future],
            ['cancelled', 1, $future],
            ['pending', 4, $past],
        ] as $index => [$status, $quantity, $deadline]) {
            Reservation::create([
                'resource_id' => $resource->id, 'idempotency_key' => "key-$index",
                'status' => $status, 'quantity' => $quantity, 'expires_at' => $deadline,
            ]);
        }

        $this->getJson($url)->assertJsonPath('available', 5);
        $this->postJson("$url/reservations", ['quantity' => 6], ['Idempotency-Key' => 'new'])->assertConflict();
        $this->postJson("$url/reservations", ['quantity' => 5], ['Idempotency-Key' => 'new'])->assertCreated();
        $this->getJson($url)->assertJsonPath('available', 0);
    }

    public function test_only_json_integer_quantity_and_valid_header_are_accepted(): void
    {
        $resource = Resource::create(['capacity' => 10]);
        $url = "/api/resources/{$resource->id}/reservations";
        $key = ['Idempotency-Key' => 'valid'];

        foreach ([null, 0, -1, 1.5, '2', true, [1]] as $quantity) {
            $this->postJson($url, ['quantity' => $quantity], $key)->assertUnprocessable();
        }

        $this->postJson($url.'?quantity=2', [], $key)->assertUnprocessable();
        $this->post($url, ['quantity' => 2], $key)->assertUnprocessable();
        $this->postJson($url, ['quantity' => 1, 'idempotency_key' => 'body'])->assertUnprocessable();

        foreach (['', " \t ", "a\tb", 'ключ', str_repeat('k', 256)] as $invalid) {
            $this->postJson($url, ['quantity' => 1], ['Idempotency-Key' => $invalid])->assertUnprocessable();
        }

        $this->assertDatabaseCount('reservations', 0);
    }

    public function test_oversized_json_integers_conflict_without_claiming_the_key(): void
    {
        $resource = Resource::create(['capacity' => 2147483647]);
        $url = "/api/resources/{$resource->id}/reservations";
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_IDEMPOTENCY_KEY' => 'limit',
        ];

        // Keep the original JSON tokens, including integers too large for a finite float.
        foreach (['2147483648', '9223372036854775807', '9223372036854775808', str_repeat('9', 400)] as $token) {
            $this->call('POST', $url, server: $server, content: '{"quantity":'.$token.'}')
                ->assertConflict()->assertJsonPath('message', 'Insufficient capacity.');
        }

        foreach (['"9223372036854775808"', '-9223372036854775809', '1.0', '9223372036854775808.0', '1e0', '1e999'] as $token) {
            $this->call('POST', $url, server: $server, content: '{"quantity":'.$token.'}')
                ->assertUnprocessable()->assertJsonValidationErrors('quantity');
        }

        $this->assertDatabaseCount('reservations', 0);
        $this->postJson($url, ['quantity' => 2147483647], ['Idempotency-Key' => 'limit'])->assertCreated();
        $this->call('POST', $url, server: $server, content: '{"quantity":9223372036854775808}')
            ->assertConflict()->assertJsonPath('message', 'This key was used with a different quantity.');
    }

    public function test_each_write_uses_read_committed_without_changing_the_session_default(): void
    {
        $resource = Resource::create(['capacity' => 2]);
        $url = "/api/resources/{$resource->id}/reservations";
        $pending = Reservation::pending($resource->id, 'initial', 1, CarbonImmutable::now());
        $pending->save();

        $levels = [];
        Reservation::saving(static function () use (&$levels): void {
            $levels[] = DB::scalar('SHOW transaction_isolation');
        });

        DB::statement("SET default_transaction_isolation = 'repeatable read'");
        try {
            $created = $this->postJson($url, ['quantity' => 1], ['Idempotency-Key' => 'new'])->assertCreated();
            $this->assertSame('repeatable read', DB::scalar('SHOW transaction_isolation'));

            $id = $created->json('id');
            $this->assertIsInt($id);
            $this->postJson("/api/reservations/$id/confirm")->assertOk();
            $this->assertSame('repeatable read', DB::scalar('SHOW transaction_isolation'));

            $this->deleteJson("/api/reservations/{$pending->id}")->assertNoContent();
            $this->assertSame('repeatable read', DB::scalar('SHOW transaction_isolation'));
            $this->assertSame(['read committed', 'read committed', 'read committed'], $levels);
        } finally {
            DB::statement('RESET default_transaction_isolation');
        }
    }

    public function test_malformed_ids_cannot_read_or_change_existing_rows(): void
    {
        $resource = Resource::create(['capacity' => 3]);
        $reservation = Reservation::pending($resource->id, 'initial', 1, CarbonImmutable::now());
        $reservation->save();
        $id = $resource->id;

        foreach (['not-an-id', '1.5', '0', '-1', "0$id", "%2B$id", "%20$id%20", '9223372036854775808'] as $invalid) {
            $this->getJson("/api/resources/$invalid")->assertUnprocessable()->assertJsonValidationErrors('id');
        }

        $this->postJson("/api/resources/%20{$id}%20/reservations", ['quantity' => 1], ['Idempotency-Key' => 'new'])
            ->assertUnprocessable()->assertJsonValidationErrors('id');
        $this->postJson("/api/reservations/%20{$reservation->id}%20/confirm")
            ->assertUnprocessable()->assertJsonValidationErrors('id');
        $this->deleteJson("/api/reservations/%2B{$reservation->id}")
            ->assertUnprocessable()->assertJsonValidationErrors('id');
        $this->assertSame('pending', Reservation::sole()->status);
    }

    public function test_missing_resources_and_reservations_return_json_errors(): void
    {
        $this->getJson('/api/resources/42')->assertNotFound();
        $this->getJson('/api/resources/9223372036854775807')->assertNotFound();
        $this->postJson('/api/resources/42/reservations', ['quantity' => 1], ['Idempotency-Key' => 'x'])->assertNotFound();
        $this->postJson('/api/reservations/42/confirm')->assertNotFound();
        $this->deleteJson('/api/reservations/42')->assertNotFound();
    }

    #[DataProvider('terminalStates')]
    public function test_transitions_and_replay_after_the_original_deadline(string $state, int $available): void
    {
        $resource = Resource::create(['capacity' => 3]);
        $url = "/api/resources/{$resource->id}/reservations";
        $key = ['Idempotency-Key' => 'A'];
        $this->postJson($url, ['quantity' => 2], $key)->assertCreated();
        $reservation = Reservation::sole();
        $path = "/api/reservations/{$reservation->id}";

        if ($state === 'confirmed') {
            $this->postJson("$path/confirm")->assertOk()
                ->assertJsonPath('status', 'confirmed')
                ->assertJsonPath('expires_at', $reservation->expires_at->toISOString());
        } elseif ($state === 'cancelled') {
            $this->deleteJson($path)->assertNoContent();
        }

        $past = CarbonImmutable::parse('2000-01-01T00:00:00.123456Z');
        $reservation->update(['expires_at' => $past]);

        $this->postJson("$path/confirm")->assertStatus($state === 'confirmed' ? 200 : 409);
        $this->deleteJson($path)->assertStatus($state === 'cancelled' ? 204 : 409);
        $this->postJson($url, ['quantity' => 2], $key)->assertOk()
            ->assertJsonPath('id', $reservation->id)
            ->assertJsonPath('status', $state)
            ->assertJsonPath('expires_at', $past->toISOString());
        $this->postJson($url, ['quantity' => 1], $key)->assertConflict();
        $this->getJson("/api/resources/{$resource->id}")->assertJsonPath('available', $available);
        $this->assertSame($state === 'expired' ? 'pending' : $state, Reservation::sole()->status);
    }

    /** @return iterable<string, array{string, int}> */
    public static function terminalStates(): iterable
    {
        yield 'confirmed' => ['confirmed', 1];
        yield 'cancelled' => ['cancelled', 3];
        yield 'expired' => ['expired', 3];
    }

    public function test_expiry_boundary_matches_the_availability_query_to_the_microsecond(): void
    {
        $resource = Resource::create(['capacity' => 3]);
        $deadline = CarbonImmutable::parse('2030-10-10T12:34:56.123456Z');
        $decision = CarbonImmutable::parse('2030-10-10T12:19:56.123456Z');
        $reservation = Reservation::pending($resource->id, 'exact', 2, $decision);
        $reservation->save();
        $this->assertTrue($reservation->refresh()->expires_at->equalTo($deadline));

        $this->assertSame('pending', $reservation->statusAt($deadline->subMicrosecond()));
        $this->assertSame(1, app(ResourceService::class)->withAvailability($resource->id, $deadline->subMicrosecond())->available);

        foreach ([$deadline, $deadline->addMicrosecond()] as $at) {
            $this->assertSame('expired', $reservation->statusAt($at));
            $this->assertSame(3, app(ResourceService::class)->withAvailability($resource->id, $at)->available);
        }

        $this->assertSame('pending', $reservation->refresh()->status);
    }
}
