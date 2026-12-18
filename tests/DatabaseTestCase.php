<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;

abstract class DatabaseTestCase extends TestCase
{
    // HTTP workers need committed fixtures, including when a test runs by itself.
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        $this->assertSame('reservation_test', DB::scalar('SELECT current_database()'));
        $this->withoutMockingConsoleOutput();
    }
}
