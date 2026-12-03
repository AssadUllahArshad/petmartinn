<?php

namespace Tests\Feature;

use App\Models\AdminUser;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

class AuthorizationTest extends TestCase
{
    public function test_owner_editor_and_disabled_permissions_are_distinct(): void
    {
        foreach ([['OWNER', true, true, true], ['EDITOR', true, false, true], ['OWNER', false, false, false], ['UNKNOWN', true, false, false]] as [$role, $active, $owner, $editor]) {
            $admin = new AdminUser;
            $admin->forceFill(['role' => $role, 'active' => $active]);
            $this->assertSame($owner, Gate::forUser($admin)->allows('owner'));
            $this->assertSame($editor, Gate::forUser($admin)->allows('editor'));
        }
    }
}
