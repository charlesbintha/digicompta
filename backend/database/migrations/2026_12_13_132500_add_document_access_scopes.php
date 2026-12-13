<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('establishments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->unique(['company_id', 'name']);
        });

        Schema::table('memberships', function (Blueprint $table) {
            $table->foreignId('establishment_id')->nullable()->constrained();
        });

        foreach (['invoices', 'quotes', 'purchases', 'expenses'] as $kind) {
            Schema::table($kind, function (Blueprint $table) {
                $table->foreignId('establishment_id')->nullable()->constrained();
                $table->boolean('restricted')->default(false);
            });
        }

        Schema::create('document_access_members', function (Blueprint $table) {
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->unsignedBigInteger('document_id');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['company_id', 'kind', 'document_id', 'user_id'], 'document_access_members_pk');
        });

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->index(['company_id', 'entry_date', 'id'], 'journal_reporting_idx');
        });

        foreach (['quotes', 'purchases', 'credit_notes', 'stock_movements'] as $kind) {
            Schema::table($kind, fn (Blueprint $table) => $table->index(['company_id', 'id'], 'commerce_'.$kind.'_idx'));
        }
    }

    public function down(): void
    {
        foreach (['quotes', 'purchases', 'credit_notes', 'stock_movements'] as $kind) {
            Schema::table($kind, fn (Blueprint $table) => $table->dropIndex('commerce_'.$kind.'_idx'));
        }
        Schema::table('journal_entries', fn (Blueprint $table) => $table->dropIndex('journal_reporting_idx'));
        Schema::dropIfExists('document_access_members');
        foreach (['invoices', 'quotes', 'purchases', 'expenses'] as $kind) {
            Schema::table($kind, function (Blueprint $table) {
                $table->dropConstrainedForeignId('establishment_id');
                $table->dropColumn('restricted');
            });
        }
        Schema::table('memberships', fn (Blueprint $table) => $table->dropConstrainedForeignId('establishment_id'));
        Schema::dropIfExists('establishments');
    }
};
