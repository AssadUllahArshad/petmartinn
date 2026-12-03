<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Auth\LoginThrottle;
use App\Http\Controllers\Controller;
use App\Models\AdminUser;
use App\Models\AuditLog;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class SessionController extends Controller
{
    public function create(): View
    {
        return view('admin.login');
    }

    public function store(Request $request, LoginThrottle $throttle): RedirectResponse
    {
        $input = $request->validate(['email' => ['required', 'email', 'max:254'], 'password' => ['required', 'string', 'max:200']]);
        $email = mb_strtolower($input['email']);
        if (! $throttle->allow($email)) {
            return back()->withErrors(['email' => 'Unable to sign in. Try again later.'])->onlyInput('email');
        }
        $user = AdminUser::query()->where('email', $email)->where('active', true)->first();
        if (! $user || ! password_verify($input['password'], $user->passwordHash)) {
            return back()->withErrors(['email' => 'Invalid email or password.'])->onlyInput('email');
        }
        DB::transaction(function () use ($user): void {
            $audit = new AuditLog;
            $audit->forceFill(['adminId' => $user->id, 'action' => 'login', 'entity' => 'admin'])->save();
        });
        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->intended('/admin');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    }
}
