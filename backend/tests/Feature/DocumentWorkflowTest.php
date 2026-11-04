<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DocumentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function setupCompany(): array
    {
        $company = DB::table('companies')->insertGetId(['name' => 'Circuits']);
        $users = [];
        foreach (['owner', 'accountant', 'accountant'] as $role) {
            $user = User::factory()->create();
            DB::table('memberships')->insert(['company_id' => $company, 'user_id' => $user->id, 'role' => $role]);
            $users[] = $user;
        }
        $this->actingAs($users[0])->withSession(['company_id' => $company]);

        return [$company, ...$users];
    }

    private function config(): array
    {
        return ['enabled' => true, 'threshold' => 100, 'prevent_self_approval' => true, 'distinct_approvers' => true, 'steps' => [['role' => 'accountant', 'name' => 'Contrôle'], ['role' => 'accountant', 'name' => 'Validation finale']]];
    }

    public function test_expense_waits_for_distinct_approvers_and_rejects_stale_decisions(): void
    {
        [$company, $owner, $first, $second] = $this->setupCompany();
        $this->putJson('/api/v1/document-workflows/expenses', $this->config())->assertOk();
        $id = $this->postJson('/api/v1/expenses', ['description' => 'Transport', 'category' => 'Déplacement', 'amount' => 15000, 'paid_at' => today()->toDateString()])->assertCreated()->json('id');
        $this->postJson("/api/v1/expenses/$id/decision", ['action' => 'approve', 'step' => 0])->assertForbidden();
        $this->actingAs($first)->postJson("/api/v1/expenses/$id/decision", ['action' => 'approve', 'step' => 0])->assertOk();
        $this->assertDatabaseHas('expenses', ['id' => $id, 'status' => 'pending', 'approval_step' => 1]);
        $this->assertDatabaseMissing('journal_entries', ['source_key' => 'expense:'.$id]);
        $this->postJson("/api/v1/expenses/$id/decision", ['action' => 'approve', 'step' => 0])->assertConflict();
        $this->postJson("/api/v1/expenses/$id/decision", ['action' => 'approve', 'step' => 1])->assertForbidden();
        $this->actingAs($second)->postJson("/api/v1/expenses/$id/decision", ['action' => 'approve', 'step' => 1])->assertOk();
        $this->assertDatabaseHas('expenses', ['id' => $id, 'status' => 'approved']);
        $this->assertDatabaseHas('journal_entries', ['source_key' => 'expense:'.$id]);
        $this->assertDatabaseCount('document_approvals', 2);
    }

    public function test_purchase_snapshot_survives_config_change_and_defers_accounting(): void
    {
        [$company, $owner, $first, $second] = $this->setupCompany();
        $config = $this->config();
        $this->putJson('/api/v1/document-workflows/purchases', $config)->assertOk();
        $supplier = DB::table('contacts')->insertGetId(['company_id' => $company, 'type' => 'supplier', 'name' => 'Fournisseur']);
        $id = $this->postJson('/api/v1/purchases', ['supplier_id' => $supplier, 'reference' => 'ACH-001', 'description' => 'Fournitures', 'subtotal' => 20000, 'tax_amount' => 0, 'account_code' => '601', 'issue_date' => today()->toDateString(), 'due_date' => today()->toDateString()])->assertCreated()->json('id');
        $config['enabled'] = false;
        $this->putJson('/api/v1/document-workflows/purchases', $config)->assertOk();
        $this->postJson("/api/v1/purchases/$id/approve", ['step' => 0])->assertForbidden();
        $this->actingAs($first)->postJson("/api/v1/purchases/$id/approve", ['step' => 0])->assertOk();
        $this->assertDatabaseMissing('journal_entries', ['source_key' => 'purchase:'.$id]);
        $this->assertDatabaseHas('purchases', ['id' => $id, 'status' => 'draft', 'approval_step' => 1]);
        $this->actingAs($second)->postJson("/api/v1/purchases/$id/approve", ['step' => 1])->assertOk();
        $this->assertDatabaseHas('purchases', ['id' => $id, 'status' => 'approved']);
        $this->assertDatabaseHas('journal_entries', ['source_key' => 'purchase:'.$id]);
    }

    public function test_expense_rejection_requires_reason_and_does_not_post_to_ledger(): void
    {
        [$company, $owner, $first, $second] = $this->setupCompany();
        $this->putJson('/api/v1/document-workflows/expenses', $this->config())->assertOk();
        $id = $this->postJson('/api/v1/expenses', ['description' => 'Transport', 'category' => 'Déplacement', 'amount' => 15000, 'paid_at' => today()->toDateString()])->assertCreated()->json('id');
        $this->actingAs($first)->postJson("/api/v1/expenses/$id/decision", ['action' => 'reject', 'step' => 0])->assertUnprocessable();
        $this->postJson("/api/v1/expenses/$id/decision", ['action' => 'reject', 'step' => 0, 'comment' => 'Justificatif incorrect'])->assertOk();
        $this->assertDatabaseHas('expenses', ['id' => $id, 'status' => 'rejected']);
        $this->assertDatabaseHas('document_approvals', ['comment' => 'Justificatif incorrect']);
        $this->assertDatabaseMissing('journal_entries', ['source_key' => 'expense:'.$id]);
    }
}
