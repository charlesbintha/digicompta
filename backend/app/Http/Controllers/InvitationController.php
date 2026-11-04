<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Entitlements;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class InvitationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Tenant::authorize($request, 'team.write');

        return response()->json(['invitations' => Tenant::table($request, 'team_invitations')->orderByDesc('id')->limit(100)->get(['id', 'email', 'name', 'role', 'expires_at', 'used_at', 'revoked_at'])]);
    }

    public function create(Request $request): JsonResponse
    {
        Tenant::authorize($request, 'team.write');
        $data = $request->validate(['email' => 'required|email|max:200|unique:users,email', 'name' => 'required|string|max:120', 'role' => ['required', Rule::in(array_column(Tenant::roleOptions(Tenant::company($request)->id), 'key'))]]);
        abort_if($data['role'] === 'owner' || array_diff(Tenant::permissions($data['role'], Tenant::company($request)->id), Tenant::effectivePermissions($request)), 403, 'Vous ne pouvez pas déléguer ces droits.');
        $token = bin2hex(random_bytes(32));
        DB::transaction(function () use ($request, $data, $token) {
            Entitlements::write($request, 'users');
            Tenant::table($request, 'team_invitations')->where('email', $data['email'])->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $id = DB::table('team_invitations')->insertGetId([...$data, 'company_id' => Tenant::company($request)->id, 'created_by' => $request->user()->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHours(72), 'created_at' => now(), 'updated_at' => now()]);
            Tenant::audit($request, 'Invitation créée', 'team_invitations', $id);
        });

        return response()->json(['url' => rtrim(config('app.url'), '/').'/#invitation='.$token, 'expires_at' => now()->addHours(72)->toIso8601String()], 201)->header('Cache-Control', 'no-store');
    }

    public function revoke(Request $request, int $id): JsonResponse
    {
        Tenant::authorize($request, 'team.write');
        $invitation = Tenant::table($request, 'team_invitations')->where('id', $id)->first();
        abort_unless($invitation, 404);
        Tenant::table($request, 'team_invitations')->where('id', $id)->whereNull('used_at')->update(['revoked_at' => now()]);
        Tenant::audit($request, 'Invitation révoquée', 'team_invitations', $id);

        return response()->json(['ok' => true]);
    }

    public function accept(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => 'required|string|size:64', 'password' => ['required', 'confirmed', Password::min(12)]]);
        abort_if($request->user(), 422, 'Déconnectez-vous avant de créer le compte invité.');
        $user = DB::transaction(function () use ($data) {
            // Lock company before invitation to use the same lock order as creation.
            $candidate = DB::table('team_invitations')->where('token_hash', hash('sha256', $data['token']))->first();
            abort_unless($candidate, 422, 'Invitation invalide ou expirée.');
            $company = DB::table('companies')->where('id', $candidate->company_id)->lockForUpdate()->first();
            $invite = DB::table('team_invitations')->where('id', $candidate->id)->lockForUpdate()->first();
            abort_unless($company && $invite && ! $invite->used_at && ! $invite->revoked_at && now()->lt($invite->expires_at) && Entitlements::active($company), 422, 'Invitation invalide ou expirée.');
            $creator = DB::table('memberships')->where('company_id', $company->id)->where('user_id', $invite->created_by)->where('is_active', true)->first();
            $creatorRights = $creator ? Entitlements::filter($company, Tenant::permissions($creator->role, $company->id)) : [];
            $role = collect(Tenant::roleOptions($company->id))->firstWhere('key', $invite->role);
            abort_unless($role && $invite->role !== 'owner' && in_array('team.write', $creatorRights) && ! array_diff($role['permissions'], $creatorRights), 422, 'Les droits de cette invitation ne sont plus valides.');
            $plan = Entitlements::plan($company);
            abort_if($plan?->max_users !== null && DB::table('memberships')->where('company_id', $company->id)->where('is_active', true)->count() >= $plan->max_users, 422, 'Le quota de collaborateurs actifs est atteint.');
            abort_if(User::where('email', $invite->email)->exists(), 422, 'Cette adresse possède déjà un compte.');
            $user = User::create(['name' => $invite->name, 'email' => $invite->email, 'password' => $data['password']]);
            DB::table('memberships')->insert(['company_id' => $company->id, 'user_id' => $user->id, 'role' => $invite->role, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('team_invitations')->where('id', $invite->id)->update(['used_at' => now()]);
            DB::table('audit_logs')->insert(['company_id' => $company->id, 'user_id' => $user->id, 'action' => 'Invitation acceptée', 'entity_type' => 'team_invitations', 'entity_id' => $invite->id, 'created_at' => now()]);

            return $user;
        });

        return app(AuthController::class)->completeLogin($request, $user);
    }
}
