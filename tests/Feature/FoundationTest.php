<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class FoundationTest extends TestCase
{
    public function test_health_route_responds_without_application_tables(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_two_independent_sessions_share_the_postgresql_18_test_database(): void
    {
        $first = DB::connection();
        $second = DB::build(config()->array('database.connections.pgsql'));

        $this->assertSame('reservation_test', $first->scalar('select current_database()'));
        $this->assertSame('reservation_test', $second->scalar('select current_database()'));
        $this->assertSame(18, $first->scalar("select current_setting('server_version_num')::int / 10000"));
        $this->assertNotSame(
            $first->scalar('select pg_backend_pid()'),
            $second->scalar('select pg_backend_pid()'),
        );
    }
}
