<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CompanyBrandingTest extends TestCase
{
    use RefreshDatabase;

    public function test_branding_can_be_changed_without_exposing_or_overwriting_another_company(): void
    {
        $owner = User::factory()->create();
        $company = DB::table('companies')->insertGetId(['name' => 'Première société']);
        $other = DB::table('companies')->insertGetId(['name' => 'Autre société']);
        DB::table('memberships')->insert([
            ['company_id' => $company, 'user_id' => $owner->id, 'role' => 'owner'],
            ['company_id' => $other, 'user_id' => $owner->id, 'role' => 'viewer'],
        ]);
        $this->actingAs($owner)->withSession(['company_id' => $company]);
        $payload = [
            'accent_color' => '#047857',
            'invoice_template' => 'modern',
            'document_footer' => 'Merci pour votre règlement.',
        ];
        $this->getJson('/api/v1/me')->assertJsonPath('branding.invoice_template', 'classic');
        $this->postJson('/api/v1/settings/branding', [...$payload, 'accent_color' => 'red'])->assertUnprocessable();
        $this->post('/api/v1/settings/branding', [
            ...$payload,
            'logo' => UploadedFile::fake()->image('logo.png', 900, 340),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('invoice_template', 'modern');
        $this->get('/api/v1/company/logo')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->getJson('/api/v1/me')->assertJsonPath('branding.accent_color', '#047857');

        $this->postJson('/api/v1/settings/branding', [...$payload, 'invoice_template' => 'compact'])->assertOk();
        $this->get('/api/v1/company/logo')->assertOk();
        $this->withSession(['company_id' => $other]);
        $this->get('/api/v1/company/logo')->assertNotFound();
        $this->postJson('/api/v1/settings/branding', $payload)->assertForbidden();
        $this->getJson('/api/v1/settings/branding/preview')->assertOk();

        $this->withSession(['company_id' => $company]);
        $this->postJson('/api/v1/settings/branding', [...$payload, 'remove_logo' => true])->assertOk()->assertJsonPath('logo_url', null);
        $this->get('/api/v1/company/logo')->assertNotFound();
    }

    public function test_all_five_preview_layouts_render_sample_pdfs(): void
    {
        $owner = User::factory()->create();
        $company = DB::table('companies')->insertGetId(['name' => 'Société']);
        DB::table('memberships')->insert(['company_id' => $company, 'user_id' => $owner->id, 'role' => 'owner']);
        $this->actingAs($owner)->withSession(['company_id' => $company]);
        $this->post('/api/v1/settings/branding', [
            'accent_color' => '#5940c7',
            'invoice_template' => 'classic',
            'logo' => UploadedFile::fake()->image('logo.png', 180, 60),
        ], ['Accept' => 'application/json'])->assertOk();
        $hashes = [];
        foreach (['classic', 'modern', 'minimal', 'signature', 'compact'] as $template) {
            $response = $this->get('/api/v1/settings/branding/preview?template='.$template.'&color=%23ffffff')
                ->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-', $response->getContent());
            $this->assertStringContainsString('/Subtype /Image', $response->getContent());
            $hashes[] = hash('sha256', $response->getContent());
        }
        $this->assertCount(5, array_unique($hashes));
        $this->getJson('/api/v1/settings/branding/preview?template=unknown')->assertUnprocessable();
    }
}
