<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InvitationTest extends TestCase
{
    use RefreshDatabase;

    private function invite(): array
    {
        $user = User::factory()->create();
        $company = DB::table('companies')->insertGetId(['name' => 'Invitations']);
        DB::table('memberships')->insert(['user_id' => $user->id, 'company_id' => $company, 'role' => 'owner']);
        $this->actingAs($user)->withSession(['company_id' => $company]);
        $url = $this->postJson('/api/v1/invitations', ['email' => 'invite@example.test', 'name' => 'Invité', 'role' => 'sales'])->assertCreated()->json('url');

        return [$user, $company, explode('#invitation=', $url)[1]];
    }

    public function test_link_is_hashed_single_use_and_preserves_assigned_role(): void
    {
        [$user, $company, $token] = $this->invite();
        $this->assertSame(hash('sha256', $token), DB::table('team_invitations')->value('token_hash'));
        $this->getJson('/api/v1/invitations')->assertOk()->assertJsonMissingPath('invitations.0.token_hash');
        Auth::logout();
        $payload = ['token' => $token, 'password' => 'Invitation-Password', 'password_confirmation' => 'Invitation-Password', 'role' => 'owner', 'company_id' => 9999];
        $this->postJson('/api/v1/invitations/accept', $payload)->assertOk()->assertJsonPath('company.id', $company)->assertJsonPath('role', 'sales');
        Auth::logout();
        $this->postJson('/api/v1/invitations/accept', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('users', 2);
    }

    public function test_lost_creator_rights_block_acceptance(): void
    {
        [$user, $company, $token] = $this->invite();
        DB::table('memberships')->where('user_id', $user->id)->update(['is_active' => false]);
        Auth::logout();
        $this->postJson('/api/v1/invitations/accept', ['token' => $token, 'password' => 'Invitation-Password', 'password_confirmation' => 'Invitation-Password'])->assertUnprocessable();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_revoked_and_expired_links_are_unusable(): void
    {
        [$user, $company, $token] = $this->invite();
        $id = DB::table('team_invitations')->value('id');
        $this->deleteJson('/api/v1/invitations/'.$id)->assertOk();
        Auth::logout();
        $payload = ['token' => $token, 'password' => 'Invitation-Password', 'password_confirmation' => 'Invitation-Password'];
        $this->postJson('/api/v1/invitations/accept', $payload)->assertUnprocessable();
        DB::table('team_invitations')->where('id', $id)->update(['revoked_at' => null, 'expires_at' => now()->subMinute()]);
        $this->postJson('/api/v1/invitations/accept', $payload)->assertUnprocessable();
    }
}
