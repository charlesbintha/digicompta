<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Totp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class SecurityController extends Controller
{
    public static function event(Request $request, User $user, string $action): void
    {
        DB::table('account_security_events')->insert(['user_id' => $user->id, 'action' => $action, 'ip_address' => $request->ip(), 'created_at' => now()]);
    }

    private function confirm(Request $request, User $user): void
    {
        $request->validate(['current_password' => 'required|string', 'code' => 'nullable|string|max:6']);
        if (! Hash::check($request->string('current_password')->toString(), $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'Mot de passe incorrect.']);
        }
        if ($user->two_factor_secret) {
            $counter = Totp::counter(Crypt::decryptString($user->two_factor_secret), $request->string('code')->toString(), $user->two_factor_counter);
            if ($counter === null) {
                throw ValidationException::withMessages(['code' => 'Code invalide ou déjà utilisé. Attendez le prochain code.']);
            }
            $user->two_factor_counter = $counter;
        }
    }

    private function revoke(Request $request, User $user, bool $keepCurrent = true): void
    {
        $user->session_version++;
        $user->remember_token = Str::random(60);
        $user->save();
        DB::table('sessions')->where('user_id', $user->id)->delete();
        if ($keepCurrent) {
            $request->session()->regenerate();
            $request->session()->put('session_version', $user->session_version);
        }
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user()->fresh();
        $sessions = config('session.driver') === 'database'
            ? DB::table('sessions')->where('user_id', $user->id)->where('last_activity', '>=', now()->timestamp - config('session.lifetime') * 60)->orderByDesc('last_activity')->get()->map(fn ($s) => ['ip_address' => $s->ip_address, 'user_agent' => $s->user_agent, 'last_activity' => $s->last_activity, 'current' => hash_equals($request->session()->getId(), $s->id)])
            : [];

        return response()->json(['two_factor_enabled' => (bool) $user->two_factor_secret, 'has_recovery_key' => (bool) $user->recovery_key_hash, 'sessions' => $sessions,
            'events' => DB::table('account_security_events')->where('user_id', $user->id)->orderByDesc('id')->limit(30)->get(['action', 'ip_address', 'created_at'])])->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['password', 'recovery-key', 'revoke-sessions', 'two-factor-disable']), 404);
        if ($action === 'password') {
            $request->validate(['password' => ['required', 'confirmed', Password::min(12), 'different:current_password']]);
        }
        $result = DB::transaction(function () use ($request, $action) {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $this->confirm($request, $user);
            $result = ['ok' => true];
            if ($action === 'password') {
                $user->password = $request->input('password');
            } elseif ($action === 'recovery-key') {
                $key = bin2hex(random_bytes(32));
                $user->recovery_key_hash = hash('sha256', $key);
                $result['recovery_key'] = $key;
            } elseif ($action === 'two-factor-disable') {
                $user->two_factor_secret = null;
                $user->two_factor_counter = null;
            }
            $this->revoke($request, $user);
            self::event($request, $user, $action);

            return $result;
        });

        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    public function setup(Request $request): JsonResponse
    {
        $user = $request->user()->fresh();
        abort_if($user->two_factor_secret, 422, 'La double authentification est déjà active.');
        $this->confirm($request, $user);
        abort_unless($user->recovery_key_hash, 422, 'Générez et conservez d’abord une clé de secours.');
        $secret = Totp::secret();
        $request->session()->put('totp_setup', ['secret' => $secret, 'expires' => now()->addMinutes(10)->timestamp, 'version' => $user->session_version]);

        return response()->json(['secret' => $secret])->header('Cache-Control', 'no-store');
    }

    public function enable(Request $request): JsonResponse
    {
        $request->validate(['code' => 'required|string|size:6']);
        DB::transaction(function () use ($request) {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $setup = $request->session()->get('totp_setup');
            abort_unless($setup && $setup['expires'] > now()->timestamp && $setup['version'] === $user->session_version && ! $user->two_factor_secret, 422, 'Configuration expirée. Recommencez.');
            $counter = Totp::counter($setup['secret'], $request->string('code')->toString());
            if ($counter === null) {
                throw ValidationException::withMessages(['code' => 'Code incorrect.']);
            }
            $user->two_factor_secret = Crypt::encryptString($setup['secret']);
            $user->two_factor_counter = $counter;
            $this->revoke($request, $user);
            $request->session()->forget('totp_setup');
            self::event($request, $user, 'two-factor-enabled');
        });

        return response()->json(['ok' => true]);
    }

    public function recover(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email', 'recovery_key' => 'required|string|size:64', 'password' => ['required', 'confirmed', Password::min(12)]]);
        DB::transaction(function () use ($request, $data) {
            $user = User::where('email', $data['email'])->lockForUpdate()->first();
            if (! $user || ! $user->recovery_key_hash || ! hash_equals($user->recovery_key_hash, hash('sha256', $data['recovery_key']))) {
                throw ValidationException::withMessages(['recovery_key' => 'Adresse ou clé de secours incorrecte.']);
            }
            $user->password = $data['password'];
            $user->recovery_key_hash = null;
            $user->two_factor_secret = null;
            $user->two_factor_counter = null;
            $this->revoke($request, $user, false);
            self::event($request, $user, 'account-recovered');
        });
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }
}
