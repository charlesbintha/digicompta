<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\CompanyBranding;
use App\Support\Tenant;
use App\Support\Totp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'company' => 'required|string|max:150',
            'email' => 'required|email|max:200|unique:users,email', 'password' => ['required', 'confirmed', Password::min(12)]]);
        [$user, $companyId] = DB::transaction(function () use ($data) {
            $user = User::create(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
            $id = DB::table('companies')->insertGetId(['name' => $data['company'], 'trial_ends_at' => now()->addDays(14), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('memberships')->insert(['company_id' => $id, 'user_id' => $user->id, 'role' => 'owner', 'created_at' => now(), 'updated_at' => now()]);

            return [$user, $id];
        });
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put(['company_id' => $companyId, 'session_version' => (int) $user->session_version]);

        return $this->me($request);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        $key = 'login:'.hash('sha256', strtolower($data['email']));
        abort_if(RateLimiter::tooManyAttempts($key, 10), 429, 'Trop de tentatives. Réessayez dans quelques minutes.');
        RateLimiter::hit($key, 300);
        $user = User::where('email', $data['email'])->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'Adresse email ou mot de passe incorrect.']);
        }
        if ($user->two_factor_secret) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $request->session()->put('two_factor_pending', ['id' => $user->id, 'version' => $user->session_version, 'expires' => now()->addMinutes(5)->timestamp]);

            return response()->json(['two_factor_required' => true]);
        }
        RateLimiter::clear($key);

        return $this->completeLogin($request, $user);
    }

    public function challenge(Request $request): JsonResponse
    {
        $request->validate(['code' => 'required|string|size:6']);
        $pending = $request->session()->get('two_factor_pending');
        abort_unless($pending && $pending['expires'] > now()->timestamp, 422, 'Connexion expirée. Recommencez.');
        $key = 'totp:'.$pending['id'];
        abort_if(RateLimiter::tooManyAttempts($key, 5), 429, 'Trop de codes incorrects. Réessayez dans cinq minutes.');
        RateLimiter::hit($key, 300);
        $user = DB::transaction(function () use ($request, $pending) {
            $user = User::whereKey($pending['id'])->lockForUpdate()->firstOrFail();
            abort_unless($user->two_factor_secret && $user->session_version === $pending['version'], 422, 'Connexion expirée. Recommencez.');
            $counter = Totp::counter(Crypt::decryptString($user->two_factor_secret), $request->string('code')->toString(), $user->two_factor_counter);
            if ($counter === null) {
                throw ValidationException::withMessages(['code' => 'Code invalide ou déjà utilisé.']);
            }
            $user->two_factor_counter = $counter;
            $user->save();

            return $user;
        });
        RateLimiter::clear($key);
        RateLimiter::clear('login:'.hash('sha256', strtolower($user->email)));
        $request->session()->forget('two_factor_pending');

        return $this->completeLogin($request, $user);
    }

    public function completeLogin(Request $request, User $user): JsonResponse
    {
        $companyId = DB::table('memberships')->where('user_id', $user->id)->where('is_active', true)->value('company_id');
        abort_unless($companyId, 403, 'Aucun espace actif pour ce compte.');
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put(['company_id' => $companyId, 'session_version' => $user->session_version]);
        SecurityController::event($request, $user, 'login');

        return $this->me($request);
    }

    public function me(Request $request): JsonResponse
    {
        $company = Tenant::company($request);

        return response()->json(['user' => $request->user(), 'company' => $company, 'branding' => CompanyBranding::metadata($company->id),
            'role' => Tenant::role($request), 'role_name' => collect(Tenant::roleOptions(Tenant::company($request)->id))->firstWhere('key', Tenant::role($request))['name'] ?? 'Accès personnalisé', 'permissions' => Tenant::effectivePermissions($request)]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }
}
