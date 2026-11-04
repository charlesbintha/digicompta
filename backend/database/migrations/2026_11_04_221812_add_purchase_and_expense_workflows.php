<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_workflows', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->string('kind', 20);
            $t->boolean('enabled')->default(false);
            $t->unsignedBigInteger('threshold')->default(0);
            $t->boolean('prevent_self_approval')->default(false);
            $t->boolean('distinct_approvers')->default(true);
            $t->json('steps');
            $t->timestamps();
            $t->unique(['company_id', 'kind']);
        });
        Schema::create('document_approvals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->string('kind', 20);
            $t->unsignedBigInteger('document_id');
            $t->foreignId('user_id')->constrained();
            $t->unsignedInteger('step');
            $t->string('step_name');
            $t->string('action', 20);
            $t->text('comment')->nullable();
            $t->timestamp('created_at');
            $t->unique(['kind', 'document_id', 'step']);
        });
        foreach (['purchases', 'expenses'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->json('approval_snapshot')->nullable();
                $t->unsignedInteger('approval_step')->default(0);
            });
        }
    }

    public function down(): void
    {
        foreach (['purchases', 'expenses'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['approval_snapshot', 'approval_step']));
        }
        Schema::dropIfExists('document_approvals');
        Schema::dropIfExists('document_workflows');
    }
};
