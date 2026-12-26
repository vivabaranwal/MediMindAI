<?php

namespace Tests\Unit;

use PDO;
use Tests\TestCase;

/** Neon's pooled URL (PgBouncer, transaction mode) needs emulated prepares, or queries fail with "prepared statement does not exist". */
class DatabasePoolerConfigTest extends TestCase
{
    public function test_pgsql_uses_emulated_prepares_by_default(): void
    {
        if (! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('pdo_pgsql not installed');
        }

        $this->assertTrue(config('database.connections.pgsql.options')[PDO::ATTR_EMULATE_PREPARES]);
    }
}
