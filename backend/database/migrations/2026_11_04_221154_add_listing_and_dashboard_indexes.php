<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $indexes = [
        'invoices' => ['company_id', 'status', 'due_date'],
        'payments' => ['company_id', 'paid_at'],
        'refunds' => ['company_id', 'paid_at'],
        'purchase_payments' => ['company_id', 'paid_at'],
        'expenses' => ['company_id', 'status', 'paid_at'],
        'audit_logs' => ['company_id', 'id'],
        'account_security_events' => ['user_id', 'id'],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $table => $columns) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $table.'_listing_idx'));
        }
    }

    public function down(): void
    {
        foreach ($this->indexes as $table => $columns) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($table.'_listing_idx'));
        }
    }
};
