<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Resource;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DatabaseTestCase;

final class DatabaseConstraintsTest extends DatabaseTestCase
{
    #[DataProvider('invalidRows')]
    public function test_postgresql_rejects_invalid_rows(string $column, int|string|null $value, string $sqlState): void
    {
        $id = Resource::create(['capacity' => 0])->id;
        $row = [
            'resource_id' => $id,
            'idempotency_key' => 'unique',
            'quantity' => 1,
            'status' => 'cancelled',
            'expires_at' => '2030-01-01 10:00:00+00',
        ];
        DB::table('reservations')->insert($row);

        try {
            if ($column === 'capacity') {
                DB::table('resources')->insert(['capacity' => $value]);
            } else {
                $row['idempotency_key'] = 'another';
                $row[$column] = $value;
                DB::table('reservations')->insert($row);
            }
            $this->fail("PostgreSQL accepted invalid $column");
        } catch (QueryException $e) {
            $this->assertSame($sqlState, (string) $e->getCode());
        }
    }

    /** @return iterable<string, array{string, int|string|null, string}> */
    public static function invalidRows(): iterable
    {
        yield 'negative capacity' => ['capacity', -1, '23514'];
        yield 'negative quantity' => ['quantity', -1, '23514'];
        yield 'zero quantity' => ['quantity', 0, '23514'];
        yield 'derived state' => ['status', 'expired', '23514'];
        yield 'unknown state' => ['status', 'unknown', '23514'];
        yield 'duplicate key' => ['idempotency_key', 'unique', '23505'];
        yield 'missing parent' => ['resource_id', -1, '23503'];

        foreach (['capacity', 'quantity', 'status', 'idempotency_key', 'resource_id', 'expires_at'] as $column) {
            yield "null $column" => [$column, null, '23502'];
        }
    }
}
