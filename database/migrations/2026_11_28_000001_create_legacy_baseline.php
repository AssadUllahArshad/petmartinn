<?php

use App\Domain\Migration\TargetGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        app(TargetGuard::class)->assertMigrationTarget(
            DB::connection(),
            app()->isProduction(),
            (bool) config('migration.allow_production_migrations'),
            config('migration.production_database'),
        );
        $existingTables = DB::selectOne("SELECT COUNT(*) AS count FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name <> 'migrations'");
        if ((int) $existingTables->count > 0) {
            throw new RuntimeException('Legacy baseline requires an empty target; existing business tables will not be overwritten.');
        }
        DB::unprepared(file_get_contents(database_path('schema/legacy-mysql.sql')));
        DB::statement('CREATE TABLE `_prisma_migrations` (id varchar(36) PRIMARY KEY, checksum varchar(64) NOT NULL, finished_at datetime(3), migration_name varchar(255) NOT NULL, logs text, rolled_back_at datetime(3), started_at datetime(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3), applied_steps_count integer NOT NULL DEFAULT 0)');
    }

    public function down(): void
    {
        throw new RuntimeException('The imported business baseline cannot be rolled back destructively. Restore an isolated backup instead.');
    }
};
