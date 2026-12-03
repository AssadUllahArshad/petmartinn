<?php

namespace Tests\Unit;

use App\Domain\Migration\TargetGuard;
use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\TestCase;

class TargetGuardTest extends TestCase
{
    public function test_source_database_is_refused_even_when_it_is_reachable(): void
    {
        $connection = $this->createMock(PostgresConnection::class);
        $connection->method('getConfig')->with('host')->willReturn('127.0.0.1');
        $connection->method('selectOne')->willReturn((object) ['name' => 'petsmartinn_recovered']);
        $this->expectException(\RuntimeException::class);
        (new TargetGuard)->assertIsolated($connection);
    }

    public function test_remote_hosts_are_refused_before_opening_a_database_transaction(): void
    {
        $connection = $this->createMock(PostgresConnection::class);
        $connection->method('getConfig')->with('host')->willReturn('production.example');
        $connection->expects($this->never())->method('selectOne');
        $this->expectException(\RuntimeException::class);
        (new TargetGuard)->assertIsolated($connection);
    }

    public function test_named_isolated_postgres_database_is_accepted(): void
    {
        $connection = $this->createMock(PostgresConnection::class);
        $connection->method('getConfig')->with('host')->willReturn('127.0.0.1');
        $connection->method('selectOne')->willReturn((object) ['name' => 'petsmartinn_laravel_test_import']);
        $connection->method('getDriverName')->willReturn('pgsql');
        (new TargetGuard)->assertIsolated($connection);
        $this->addToAssertionCount(1);
    }
}
