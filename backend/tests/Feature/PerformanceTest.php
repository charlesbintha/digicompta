<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PerformanceTest extends TestCase
{
    use RefreshDatabase;

    private function company(): int
    {
        $user = User::factory()->create();
        $id = DB::table('companies')->insertGetId(['name' => 'Pagination']);
        DB::table('memberships')->insert(['company_id' => $id, 'user_id' => $user->id, 'role' => 'owner']);
        $this->actingAs($user)->withSession(['company_id' => $id]);

        return $id;
    }

    public function test_contacts_and_audit_have_server_side_pagination_and_tenant_filters(): void
    {
        $company = $this->company();
        $other = DB::table('companies')->insertGetId(['name' => 'Autre']);
        for ($i = 0; $i < 61; $i++) {
            DB::table('contacts')->insert(['company_id' => $company, 'type' => 'client', 'name' => 'Client '.$i]);
            DB::table('audit_logs')->insert(['company_id' => $company, 'user_id' => auth()->id(), 'action' => 'Action '.$i, 'entity_type' => 'contacts', 'entity_id' => 1, 'created_at' => now()]);
        }
        DB::table('contacts')->insert(['company_id' => $other, 'type' => 'client', 'name' => 'SECRET']);
        DB::table('audit_logs')->insert(['company_id' => $other, 'user_id' => auth()->id(), 'action' => 'SECRET', 'entity_type' => 'contacts', 'entity_id' => 1, 'created_at' => now()]);
        $this->getJson('/api/v1/business?scope=clients&page=2&per_page=25')->assertOk()->assertJsonCount(25, 'contacts')->assertJsonPath('pagination.total', 61)->assertJsonPath('pagination.last_page', 3);
        $this->getJson('/api/v1/business?scope=clients&q=Client%2060')->assertOk()->assertJsonCount(1, 'contacts')->assertJsonPath('pagination.total', 1);
        $this->getJson('/api/v1/audit?page=3')->assertOk()->assertJsonCount(11, 'data')->assertJsonPath('total', 61);
        $this->getJson('/api/v1/audit?q=SECRET')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/v1/business?scope=clients&per_page=999')->assertUnprocessable();
    }

    public function test_dashboard_aggregates_complete_data_without_loading_all_rows(): void
    {
        $company = $this->company();
        for ($i = 0; $i < 30; $i++) {
            DB::table('expenses')->insert(['company_id' => $company, 'description' => 'Frais', 'category' => 'Services', 'status' => 'approved', 'amount' => 1000, 'paid_at' => today()->toDateString()]);
        }
        DB::table('expenses')->insert(['company_id' => $company, 'description' => 'Non validé', 'category' => 'Services', 'status' => 'pending', 'amount' => 999999, 'paid_at' => today()->toDateString()]);
        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('periods.month.spent', 30000)->assertJsonCount(6, 'months');
        $this->getJson('/api/v1/business?scope=dashboard')->assertOk()->assertJsonCount(0, 'expenses');
        $this->getJson('/api/v1/business?scope=expenses')->assertOk()->assertJsonCount(25, 'expenses')->assertJsonPath('pagination.total', 31);
    }

    public function test_large_invoice_list_keeps_totals_complete_and_response_bounded(): void
    {
        $company = $this->company();
        $client = DB::table('contacts')->insertGetId(['company_id' => $company, 'type' => 'client', 'name' => 'Client volume']);
        $rows = [];
        for ($i = 0; $i < 1000; $i++) {
            $rows[] = ['company_id' => $company, 'contact_id' => $client, 'number' => 'VOL-'.$i, 'status' => 'issued', 'issue_date' => today()->toDateString(), 'due_date' => today()->subDay()->toDateString(), 'customer_snapshot' => json_encode(['name' => 'Client volume']), 'seller_snapshot' => '{}', 'subtotal' => 1000, 'tax_amount' => 0, 'total' => 1000, 'created_by' => auth()->id()];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('invoices')->insert($chunk);
        }
        DB::enableQueryLog();
        $this->getJson('/api/v1/business?scope=invoices&status=overdue&page=2')->assertOk()->assertJsonCount(25, 'invoices')->assertJsonPath('pagination.total', 1000);
        $this->assertLessThan(70, count(DB::getQueryLog()), 'Queries must not grow with every invoice');
        DB::disableQueryLog();
        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('periods.month.revenue', 1000000)->assertJsonPath('unpaid', 1000000)->assertJsonPath('overdue', 1000);
        $this->getJson('/api/v1/business?scope=dashboard')->assertOk()->assertJsonCount(5, 'invoices');
        $this->getJson('/api/v1/business?scope=invoices&q=VOL-999')->assertOk()->assertJsonPath('pagination.total', 1);
    }
}
