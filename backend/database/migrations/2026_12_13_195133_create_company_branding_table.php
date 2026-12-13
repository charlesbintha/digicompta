<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_branding', function (Blueprint $table) {
            $table->foreignId('company_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('accent_color', 7);
            $table->string('invoice_template', 16);
            $table->string('document_footer', 400)->nullable();
            $table->mediumText('logo_png')->nullable();
            $table->string('logo_version', 24)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_branding');
    }
};
