<?php

namespace Tests\Unit;

use App\Domain\Migration\TargetGuard;
use Illuminate\Database\MySqlConnection;
use PHPUnit\Framework\TestCase;

class TargetGuardTest extends TestCase
{
    public function test_source_database_is_refused_even_when_it_is_reachable(): void
    {
        $connection = $this->createMock(MySqlConnection::class);
        $connection->method('getConfig')->with('host')->willReturn('127.0.0.1');
        $connection->method('selectOne')->willReturn((object) ['name' => 'petsmartinn_recovered']);
        $this->expectException(\RuntimeException::class);
        (new TargetGuard)->assertMigrationTarget($connection, false, false, null);
    }

    public function test_remote_hosts_are_refused_before_opening_a_database_transaction(): void
    {
        $connection = $this->createMock(MySqlConnection::class);
        $connection->method('getConfig')->with('host')->willReturn('production.example');
        $connection->expects($this->never())->method('selectOne');
        $this->expectException(\RuntimeException::class);
        (new TargetGuard)->assertIsolated($connection);
    }

    public function test_named_isolated_mysql_database_is_accepted(): void
    {
        $connection = $this->createMock(MySqlConnection::class);
        $connection->method('getConfig')->with('host')->willReturn('127.0.0.1');
        $connection->method('selectOne')->willReturn((object) ['name' => 'petsmartinn_laravel_test_import']);
        $connection->method('getDriverName')->willReturn('mysql');
        (new TargetGuard)->assertMigrationTarget($connection, false, false, null);
        $this->addToAssertionCount(1);
    }

    public function test_production_migrations_require_explicit_opt_in_and_exact_database_name(): void
    {
        $connection = $this->productionConnection('petsmartinn_production');
        $this->expectException(\RuntimeException::class);
        (new TargetGuard)->assertMigrationTarget($connection, true, false, 'petsmartinn_production');
    }

    public function test_production_data_imports_require_their_own_opt_in(): void
    {
        $guard = new TargetGuard;
        $connection = $this->productionConnection('petsmartinn_production');
        $this->expectException(\RuntimeException::class);
        $guard->assertImportTarget($connection, true, false, 'petsmartinn_production');
    }

    public function test_opted_in_production_imports_accept_only_the_configured_database(): void
    {
        $guard = new TargetGuard;
        $guard->assertImportTarget($this->productionConnection('petsmartinn_production'), true, true, 'petsmartinn_production');
        $this->expectException(\RuntimeException::class);
        $guard->assertImportTarget($this->productionConnection('petsmartinn_other'), true, true, 'petsmartinn_production');
    }

    public function test_opted_in_production_migrations_accept_only_the_configured_database(): void
    {
        $guard = new TargetGuard;
        $guard->assertMigrationTarget($this->productionConnection('petsmartinn_production'), true, true, 'petsmartinn_production');
        $this->expectException(\RuntimeException::class);
        $guard->assertMigrationTarget($this->productionConnection('petsmartinn_other'), true, true, 'petsmartinn_production');
    }

    private function productionConnection(string $database): MySqlConnection
    {
        $connection = $this->createMock(MySqlConnection::class);
        $connection->method('getDriverName')->willReturn('mysql');
        $connection->method('selectOne')->willReturn((object) ['name' => $database]);

        return $connection;
    }
}
