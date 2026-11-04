<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('session_version')->default(0);
            $table->text('two_factor_secret')->nullable();
            $table->bigInteger('two_factor_counter')->nullable();
            $table->string('recovery_key_hash', 64)->nullable();
        });
        Schema::create('account_security_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('action');
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_security_events');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['session_version', 'two_factor_secret', 'two_factor_counter', 'recovery_key_hash']);
        });
    }
};
