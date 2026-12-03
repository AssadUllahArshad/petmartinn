<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ActiveAdministratorTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['web', 'active.admin'])->get('/admin/session-check', fn () => 'Protected');
        Route::middleware(['web', 'active.admin'])->get('/api/admin/session-check', fn () => response()->json(['ok' => true]));
    }

    public function test_disabling_an_account_revokes_a_previously_authenticated_session(): void
    {
        $admin = AdminUser::factory()->create();
        $this->actingAs($admin);
        DB::table('AdminUser')->where('id', $admin->id)->update(['active' => false]);

        $this->get('/admin/session-check')->assertRedirect('/admin/login');
        $this->assertGuest();
    }

    public function test_deleting_an_account_revokes_a_previously_authenticated_session(): void
    {
        $admin = AdminUser::factory()->create();
        $this->actingAs($admin);
        DB::table('AdminUser')->where('id', $admin->id)->delete();

        $this->get('/admin/session-check')->assertRedirect('/admin/login');
        $this->assertGuest();
    }

    public function test_an_unauthenticated_api_request_returns_401(): void
    {
        $this->getJson('/api/admin/session-check')->assertUnauthorized()->assertExactJson(['error' => 'Authentication required']);
    }
}
