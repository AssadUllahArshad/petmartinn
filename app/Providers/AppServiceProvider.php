<?php

namespace App\Providers;

use App\Domain\Migration\TargetGuard;
use App\Http\Middleware\ActiveAdministrator;
use App\Models\AdminUser;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        Livewire::addPersistentMiddleware([ActiveAdministrator::class]);
        Gate::define('owner', fn (AdminUser $admin) => $admin->active && $admin->role === 'OWNER');
        Gate::define('editor', fn (AdminUser $admin) => $admin->active && in_array($admin->role, ['OWNER', 'EDITOR'], true));
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if (in_array($event->command, ['migrate:fresh', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'db:wipe'], true)) {
                throw new RuntimeException('Destructive database commands are disabled during migration. Use a new isolated database.');
            }
            if (in_array($event->command, ['migrate', 'migrate:install'], true)) {
                app(TargetGuard::class)->assertMigrationTarget(
                    DB::connection(),
                    app()->isProduction(),
                    (bool) config('migration.allow_production_migrations'),
                    config('migration.production_database'),
                );
            }
            if ($event->command === 'db:seed') {
                app(TargetGuard::class)->assertIsolated(DB::connection());
            }
        });
    }
}
