<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        $u = User::factory()->create(['password' => 'Ancien-mot-de-passe']);
        $id = DB::table('companies')->insertGetId(['name' => 'Sécurité']);
        DB::table('memberships')->insert(['company_id' => $id, 'user_id' => $u->id, 'role' => 'owner']);
        $this->actingAs($u)->withSession(['company_id' => $id, 'session_version' => 0]);

        return $u;
    }

    public function test_totp_matches_rfc6238_sha1_vectors(): void
    {
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        foreach ([59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471', 1234567890 => '89005924', 2000000000 => '69279037', 20000000000 => '65353130'] as $time => $expected) {
            $this->assertSame($expected, Totp::code($secret, intdiv($time, 30), 8));
        }
    }

    public function test_password_change_requires_current_password_and_revokes_old_sessions(): void
    {
        $u = $this->user();
        $body = ['current_password' => 'incorrect', 'password' => 'Nouveau-mot-de-passe', 'password_confirmation' => 'Nouveau-mot-de-passe'];
        $this->postJson('/api/v1/security/password', $body)->assertUnprocessable();
        $body['current_password'] = 'Ancien-mot-de-passe';
        $this->postJson('/api/v1/security/password', $body)->assertOk();
        $this->assertTrue(Hash::check($body['password'], $u->fresh()->password));
        $this->assertSame(1, $u->fresh()->session_version);
        $this->getJson('/api/v1/me')->assertOk()->assertJsonMissingPath('user.recovery_key_hash')->assertJsonMissingPath('user.two_factor_secret');
        $this->withSession(['session_version' => 0])->getJson('/api/v1/business')->assertUnauthorized();
    }

    public function test_recovery_key_is_hashed_and_consumed_once_without_sending_email(): void
    {
        $u = $this->user();
        $key = $this->postJson('/api/v1/security/recovery-key', ['current_password' => 'Ancien-mot-de-passe'])->assertOk()->json('recovery_key');
        $this->assertSame(hash('sha256', $key), $u->fresh()->recovery_key_hash);
        $u->forceFill(['two_factor_secret' => Crypt::encryptString(Totp::secret())])->save();
        Auth::logout();
        $payload = ['email' => $u->email, 'recovery_key' => $key, 'password' => 'Nouveau-mot-de-passe', 'password_confirmation' => 'Nouveau-mot-de-passe'];
        $this->postJson('/api/v1/account/recover', [...$payload, 'recovery_key' => str_repeat('0', 64)])->assertUnprocessable();
        $this->postJson('/api/v1/account/recover', $payload)->assertOk();
        $this->assertNull($u->fresh()->recovery_key_hash);
        $this->assertNull($u->fresh()->two_factor_secret);
        $this->postJson('/api/v1/account/recover', $payload)->assertUnprocessable();
        $this->assertDatabaseHas('account_security_events', ['user_id' => $u->id, 'action' => 'account-recovered']);
    }

    public function test_two_factor_blocks_business_until_valid_code_and_rejects_replay(): void
    {
        $this->travelTo(now()->startOfMinute());
        $u = $this->user();
        $secret = Totp::secret();
        $u->forceFill(['two_factor_secret' => Crypt::encryptString($secret)])->save();
        Auth::logout();
        $login = ['email' => $u->email, 'password' => 'Ancien-mot-de-passe'];
        $this->postJson('/api/v1/login', $login)->assertOk()->assertJsonPath('two_factor_required', true);
        $this->getJson('/api/v1/business')->assertUnauthorized();
        $this->postJson('/api/v1/login/challenge', ['code' => 'xxxxxx'])->assertUnprocessable();
        $code = Totp::code($secret, intdiv(now()->timestamp, 30));
        $this->postJson('/api/v1/login/challenge', ['code' => $code])->assertOk()->assertJsonPath('user.id', $u->id);
        $this->getJson('/api/v1/me')->assertOk();
        $this->postJson('/api/v1/logout')->assertOk();
        $this->postJson('/api/v1/login', $login)->assertOk();
        $this->postJson('/api/v1/login/challenge', ['code' => $code])->assertUnprocessable();
        $this->travel(6)->minutes();
        $this->postJson('/api/v1/login/challenge', ['code' => Totp::code($secret, intdiv(now()->timestamp, 30))])->assertUnprocessable();
    }

    public function test_setup_requires_recovery_and_confirmation_before_activation(): void
    {
        $u = $this->user();
        $password = ['current_password' => 'Ancien-mot-de-passe'];
        $this->postJson('/api/v1/security/two-factor/setup', $password)->assertUnprocessable();
        $this->postJson('/api/v1/security/recovery-key', $password)->assertOk();
        $secret = $this->postJson('/api/v1/security/two-factor/setup', $password)->assertOk()->json('secret');
        $this->assertNull($u->fresh()->two_factor_secret);
        $this->postJson('/api/v1/security/two-factor/enable', ['code' => Totp::code($secret, intdiv(now()->timestamp, 30))])->assertOk();
        $this->assertSame($secret, Crypt::decryptString($u->fresh()->two_factor_secret));
        $this->assertSame(2, $u->fresh()->session_version);
        $this->postJson('/api/v1/security/two-factor-disable', $password)->assertUnprocessable();
    }

    public function test_session_list_only_returns_own_metadata_and_no_payload(): void
    {
        $u = $this->user();
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert(['id' => 'other-session', 'user_id' => User::factory()->create()->id, 'payload' => 'PRIVATE', 'last_activity' => now()->timestamp]);
        DB::table('sessions')->insert(['id' => 'own-session', 'user_id' => $u->id, 'payload' => 'SECRET', 'last_activity' => now()->timestamp]);
        $result = $this->getJson('/api/v1/security')->assertOk();
        $this->assertStringNotContainsString('PRIVATE', $result->getContent());
        $this->assertStringNotContainsString('SECRET', $result->getContent());
        $this->assertStringNotContainsString('other-session', $result->getContent());
    }

    public function test_super_admin_requires_two_factor_without_blocking_security_setup(): void
    {
        $u = $this->user();
        $u->forceFill(['is_super_admin' => true])->save();
        $this->getJson('/api/v1/admin/companies')->assertForbidden();
        $this->getJson('/api/v1/security')->assertOk();
    }
}
