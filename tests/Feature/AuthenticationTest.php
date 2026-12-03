<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['web', 'active.admin'])->get('/admin/test-protected', fn () => 'Protected');
    }

    public function test_login_page_is_private_and_security_headers_are_present(): void
    {
        $this->get('/admin/login')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_guest_cannot_open_a_protected_admin_route(): void
    {
        $this->get('/admin/test-protected')->assertRedirect('/admin/login');
    }

    public function test_existing_bcrypt_hash_can_log_in_without_password_reset(): void
    {
        $admin = AdminUser::factory()->create();
        $this->post('/admin/login', ['email' => $admin->email, 'password' => json_decode(file_get_contents(base_path('tests/Fixtures/bcryptjs.json')), true)['password']])->assertRedirect('/admin');
        $this->assertAuthenticatedAs($admin);
        $this->assertSame(1, DB::table('AuditLog')->where('adminId', $admin->id)->where('action', 'login')->count());
        $this->post('/admin/logout')->assertRedirect('/admin/login');
        $this->assertGuest();
    }

    public function test_deactivated_account_is_rechecked_on_the_next_request(): void
    {
        $admin = AdminUser::factory()->inactive()->create();
        $this->actingAs($admin)->get('/admin/test-protected')->assertRedirect('/admin/login');
        $this->assertGuest();
    }

    public function test_wrong_password_does_not_authenticate_or_record_a_successful_login(): void
    {
        $admin = AdminUser::factory()->create();

        $this->from('/admin/login')->post('/admin/login', ['email' => $admin->email, 'password' => 'incorrect-password'])
            ->assertRedirect('/admin/login')->assertSessionHasErrors(['email' => 'Invalid email or password.']);

        $this->assertGuest();
        $this->assertDatabaseMissing('AuditLog', ['adminId' => $admin->id, 'action' => 'login']);
    }

    public function test_invalid_login_input_is_rejected_before_creating_a_throttle_counter(): void
    {
        $this->post('/admin/login', ['email' => 'not-an-email', 'password' => ''])
            ->assertSessionHasErrors(['email', 'password']);

        $this->assertGuest();
        $this->assertDatabaseMissing('RateLimit', ['key' => hash('sha256', 'login:not-an-email')]);
    }

    public function test_submitted_owner_role_cannot_elevate_an_editor_account(): void
    {
        $admin = AdminUser::factory()->create();
        $fixture = json_decode(file_get_contents(base_path('tests/Fixtures/bcryptjs.json')), true, 512, JSON_THROW_ON_ERROR);

        $this->post('/admin/login', ['email' => $admin->email, 'password' => $fixture['password'], 'role' => 'OWNER'])
            ->assertRedirect('/admin');

        $this->assertAuthenticatedAs($admin);
        $this->assertDatabaseHas('AdminUser', ['id' => $admin->id, 'role' => 'EDITOR']);
    }
}
