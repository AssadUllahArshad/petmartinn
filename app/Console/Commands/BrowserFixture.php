<?php

namespace App\Console\Commands;

use App\Domain\Migration\TargetGuard;
use App\Models\AdminUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BrowserFixture extends Command
{
    protected $signature = 'dev:browser-fixture {--cleanup}';

    protected $description = 'Manage a synthetic browser-test owner only in the dedicated browser test database';

    public function handle(TargetGuard $guard): int
    {
        $guard->assertIsolated(DB::connection());
        if (DB::selectOne('SELECT current_database() AS name')->name !== 'petsmartinn_laravel_test_browser') {
            throw new \RuntimeException('Browser fixtures require petsmartinn_laravel_test_browser.');
        }
        $id = 'migration-browser-owner';
        $email = 'migration-browser@example.invalid';
        $file = base_path('.runtime/browser-credentials.json');
        if ($this->option('cleanup')) {
            DB::transaction(function () use ($id, $email) {
                DB::table('Content')->where('slug', 'like', 'migration-browser-%')->delete();
                DB::table('EditorialRecord')->where('kind', 'article-revisions')->where('data->editedBy', $id)->delete();
                DB::table('AuditLog')->where('adminId', $id)->delete();
                DB::table('RateLimit')->where('key', hash('sha256', 'login:'.$email))->delete();
                DB::table('laravel_sessions')->where('user_id', $id)->delete();
                DB::table('AdminUser')->where('id', $id)->where('email', $email)->delete();
            });
            if (is_file($file)) {
                unlink($file);
            }$this->info('Synthetic browser fixtures removed.');

            return self::SUCCESS;
        }
        if (AdminUser::where('id', $id)->exists()) {
            throw new \RuntimeException('Clean up the previous browser fixture before creating another.');
        }
        $password = bin2hex(random_bytes(24));
        $user = new AdminUser;
        $user->forceFill(['id' => $id, 'name' => 'Migration browser owner', 'email' => $email, 'passwordHash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]), 'role' => 'OWNER', 'active' => true])->save();
        file_put_contents($file, json_encode(['email' => $email, 'password' => $password], JSON_THROW_ON_ERROR));
        chmod($file, 0600);
        $this->info('Synthetic browser credentials saved privately.');

        return self::SUCCESS;
    }
}
