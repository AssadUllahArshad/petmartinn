<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class ActiveAdministrator
{
    public function handle(Request $request, Closure $next): Response
    {
        $admin = Auth::user()?->fresh();
        if (! $admin || ! $admin->active) {
            Auth::logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
            if ($request->is('api/*') || $request->expectsJson() || $request->hasHeader('X-Livewire')) {
                return response()->json(['error' => 'Authentication required'], 401);
            }

            return redirect()->route('admin.login');
        }

        Auth::setUser($admin);

        return $next($request);
    }
}
