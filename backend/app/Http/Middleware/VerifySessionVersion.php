<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class VerifySessionVersion
{
    public function handle(Request $request, Closure $next): Response
    {
        $version = (int) $request->user()->fresh()->session_version;
        if ((int) $request->session()->get('session_version', 0) !== $version) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            abort(401, 'Cette session a été révoquée. Reconnectez-vous.');
        }

        if ($request->is('api/v1/admin/*') && $request->user()->is_super_admin && ! $request->user()->two_factor_secret) {
            abort(403, 'Activez la double authentification dans Sécurité du compte pour accéder à la super administration.');
        }

        return $next($request);
    }
}
