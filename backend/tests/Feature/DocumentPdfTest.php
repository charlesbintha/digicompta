<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DocumentPdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_pdfs_are_real_downloads_and_isolated_by_company_and_permissions(): void
    {
        $user = User::factory()->create();
        $company = DB::table('companies')->insertGetId(['name' => 'Société Démo']);
        DB::table('memberships')->insert(['company_id' => $company, 'user_id' => $user->id, 'role' => 'owner']);
        $client = DB::table('contacts')->insertGetId(['company_id' => $company, 'type' => 'client', 'name' => 'Client Sénégal']);
        $this->actingAs($user)->withSession(['company_id' => $company]);
        $payload = ['contact_id' => $client, 'issue_date' => today()->toDateString(), 'due_date' => today()->addDays(10)->toDateString(), 'valid_until' => today()->addDays(10)->toDateString(), 'tax_basis_points' => 1800, 'notes' => 'Merci pour votre confiance.', 'items' => [['description' => 'Prestation de service', 'quantity' => 2, 'unit_price' => 15000]]];
        foreach (['invoices', 'quotes'] as $kind) {
            $id = $this->postJson('/api/v1/'.$kind, $payload)->assertCreated()->json('id');
            $response = $this->get('/api/v1/documents/'.$kind.'/'.$id.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-', $response->getContent());
            $this->assertStringContainsString('attachment;', $response->headers->get('Content-Disposition'));
            $this->assertGreaterThan(10000, strlen($response->getContent()));
            $foreign = DB::table('companies')->insertGetId(['name' => 'Autre entreprise']);
            DB::table('memberships')->insert(['company_id' => $foreign, 'user_id' => $user->id, 'role' => 'owner']);
            $this->withSession(['company_id' => $foreign])->getJson('/api/v1/documents/'.$kind.'/'.$id.'/pdf')->assertNotFound();
            $this->withSession(['company_id' => $company]);
            DB::table('memberships')->where('company_id', $company)->update(['role' => 'unknown']);
            $this->getJson('/api/v1/documents/'.$kind.'/'.$id.'/pdf')->assertForbidden();
            DB::table('memberships')->where('company_id', $company)->update(['role' => 'owner']);
        }
    }
}
