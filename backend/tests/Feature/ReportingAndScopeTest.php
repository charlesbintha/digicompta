<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Ledger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReportingAndScopeTest extends TestCase
{
    use RefreshDatabase;

    private function workspace(string $role = 'owner'): array
    {
        $user = User::factory()->create();
        $company = DB::table('companies')->insertGetId(['name' => 'Dakar']);
        DB::table('memberships')->insert(['company_id' => $company, 'user_id' => $user->id, 'role' => $role]);
        $this->actingAs($user)->withSession(['company_id' => $company]);

        return [$user, $company];
    }

    public function test_reports_use_opening_balances_and_net_movements_by_company(): void
    {
        [$owner, $company] = $this->workspace();
        Ledger::post($company, $owner->id, 'old', '2025-12-31', 'Ouverture', [Ledger::line('411', 1000), Ledger::line('706', 0, 1000)]);
        Ledger::post($company, $owner->id, 'sale', '2026-02-01', 'Vente', [Ledger::line('411', 11800), Ledger::line('706', 0, 10000), Ledger::line('443', 0, 1800)]);
        Ledger::post($company, $owner->id, 'purchase', '2026-02-02', 'Achat', [Ledger::line('601', 5000), Ledger::line('445', 900), Ledger::line('401', 0, 5900)]);
        [$other, $foreign] = $this->workspace();
        Ledger::post($foreign, $other->id, 'other', '2026-02-01', 'Autre société', [Ledger::line('411', 999), Ledger::line('706', 0, 999)]);
        $this->actingAs($owner)->withSession(['company_id' => $company]);
        $url = '/api/v1/accounting/reports?from=2026-02-01&to=2026-02-28&report=';
        $balance = $this->getJson($url.'balance')->assertOk()->json('rows');
        $this->assertSame(['411', 'Clients', 1000, 11800, 0, 12800], collect($balance)->firstWhere(0, '411'));
        $this->getJson($url.'ledger&account=411')->assertOk()->assertJsonPath('rows.0.5', 1000)->assertJsonPath('rows.1.5', 12800);
        $this->getJson($url.'vat')->assertOk()->assertJsonPath('rows.2.1', 900);
        $this->getJson($url.'result')->assertOk()->assertJsonPath('rows.3.1', 5000);
        $position = $this->getJson($url.'position')->assertOk()->json('rows');
        $this->assertSame(0, array_sum(array_column($position, 1)));
        $csv = $this->get($url.'ledger&account=411&format=csv')->assertOk()->assertDownload('ledger-2026-02-01-2026-02-28.csv')->streamedContent();
        $this->assertStringContainsString('2026-02-01;OD;Vente;11800;0;12800', $csv);
        $this->assertStringNotContainsString('Autre société', $csv);
    }

    public function test_document_and_establishment_checks_apply_to_lists_pdf_mutations_and_dependents(): void
    {
        [$owner, $company] = $this->workspace();
        $sales = User::factory()->create();
        $member = DB::table('memberships')->insertGetId(['company_id' => $company, 'user_id' => $sales->id, 'role' => 'sales']);
        $site = $this->postJson('/api/v1/document-access/establishments', ['name' => 'Thiès'])->assertCreated()->json('id');
        $this->putJson('/api/v1/document-access/members/'.$member, ['establishment_id' => $site])->assertOk();
        $client = DB::table('contacts')->insertGetId(['company_id' => $company, 'type' => 'client', 'name' => 'Client']);
        $data = ['contact_id' => $client, 'issue_date' => '2026-02-01', 'due_date' => '2026-02-28', 'tax_basis_points' => 0,
            'items' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => 1000]]];
        $invoice = $this->postJson('/api/v1/invoices', $data)->assertCreated()->json('id');
        $access = '/api/v1/document-access/invoices/'.$invoice;
        $this->actingAs($sales)->getJson("/api/v1/documents/invoices/$invoice/pdf")->assertNotFound();
        $this->postJson('/api/v1/invoices', $data)->assertCreated();
        $this->assertDatabaseHas('invoices', ['created_by' => $sales->id, 'establishment_id' => $site]);
        DB::table('payments')->insert(['company_id' => $company, 'invoice_id' => $invoice, 'amount' => 100,
            'paid_at' => '2026-02-28', 'method' => 'Wave', 'request_id' => (string) Str::uuid()]);
        $this->actingAs($owner)->putJson($access, ['establishment_id' => $site, 'restricted' => true, 'users' => []])->assertOk();
        $this->actingAs($sales)->getJson('/api/v1/business')->assertJsonCount(0, 'payments');
        $this->putJson("/api/v1/invoices/$invoice", $data)->assertNotFound();
        $this->getJson('/api/v1/business?scope=invoices')->assertJsonPath('pagination.total', 1);
        $this->putJson($access, ['establishment_id' => $site, 'restricted' => false, 'users' => []])->assertForbidden();
        $this->actingAs($owner)->putJson($access, ['establishment_id' => $site, 'restricted' => true, 'users' => [$sales->id]])->assertOk();
        $this->actingAs($sales)->getJson('/api/v1/business?scope=invoices')->assertJsonPath('pagination.total', 2)->assertJsonCount(1, 'payments');
        $this->get("/api/v1/documents/invoices/$invoice/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->postJson("/api/v1/invoices/$invoice/transition", ['action' => 'approve', 'round' => 1, 'step' => 0])->assertForbidden();
    }

    public function test_stock_search_paginates_history_without_changing_stock_total(): void
    {
        [$owner, $company] = $this->workspace();
        $product = DB::table('products')->insertGetId(['company_id' => $company, 'name' => 'Cahier', 'sku' => 'CAH-01', 'type' => 'product', 'price' => 100]);
        for ($i = 1; $i <= 28; $i++) {
            DB::table('stock_movements')->insert(['company_id' => $company, 'created_by' => $owner->id, 'product_id' => $product, 'quantity' => 2, 'source_key' => 'item:'.$i, 'reason' => 'Inventaire']);
        }
        $this->getJson('/api/v1/commerce?scope=stock&q=cah-01&page=2')->assertOk()
            ->assertJsonCount(3, 'movements')->assertJsonPath('pagination.total', 28)
            ->assertJsonPath('stock.'.$product, fn ($value) => (int) $value === 56);
        $this->getJson('/api/v1/commerce?scope=stock&q=absent')->assertOk()->assertJsonCount(0, 'movements')
            ->assertJsonPath('stock.'.$product, fn ($value) => (int) $value === 56);
    }

    public function test_commerce_scopes_search_and_return_only_the_requested_page(): void
    {
        [$owner, $company] = $this->workspace();
        $client = DB::table('contacts')->insertGetId(['company_id' => $company, 'type' => 'client', 'name' => 'Maison Thiès']);
        $supplier = DB::table('contacts')->insertGetId(['company_id' => $company, 'type' => 'supplier', 'name' => 'Bureau Dakar']);
        $payload = ['contact_id' => $client, 'valid_until' => today()->addDay()->toDateString(), 'tax_basis_points' => 0,
            'items' => [['description' => 'Service', 'quantity' => 1, 'unit_price' => 1000]]];
        $quote = $this->postJson('/api/v1/quotes', $payload)->assertCreated()->json('id');
        $this->postJson('/api/v1/quotes', $payload)->assertCreated();
        $this->postJson('/api/v1/purchases', ['supplier_id' => $supplier, 'reference' => 'FOU-ABC', 'description' => 'Bureau',
            'issue_date' => today()->toDateString(), 'due_date' => today()->toDateString(), 'subtotal' => 1000, 'tax_amount' => 0, 'account_code' => '601'])->assertCreated();
        $this->getJson('/api/v1/commerce?scope=quotes&q=Maison&per_page=1&page=2')->assertOk()->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('quotes.0.id', $quote)->assertJsonCount(0, 'purchases');
        $this->getJson('/api/v1/commerce?scope=quotes&q=DEV-'.$quote)->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson('/api/v1/commerce?scope=purchases&q=abc')->assertOk()->assertJsonPath('purchases.0.reference', 'FOU-ABC');
        $this->getJson('/api/v1/commerce?scope=credits')->assertOk()->assertJsonPath('pagination.total', 0);
    }
}
