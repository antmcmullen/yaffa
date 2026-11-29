<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Per-user auditor settings: the user's Paperless NGX token (encrypted) and how their Paperless
     * documents map to the auditor's checks. The Paperless URL itself is a server setting (.env).
     */
    public function up(): void
    {
        Schema::create('auditor_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->text('paperless_token')->nullable();
            $table->unsignedInteger('storage_path_id')->nullable();

            $table->unsignedInteger('statement_document_type_id')->nullable();
            $table->unsignedInteger('statement_account_field_id')->nullable();
            $table->unsignedInteger('statement_closing_balance_field_id')->nullable();
            $table->string('statement_title_prefix', 64)->nullable();
            $table->json('statement_accounts')->nullable();

            $table->unsignedInteger('proof_document_type_id')->nullable();
            $table->unsignedInteger('invoice_document_type_id')->nullable();
            $table->unsignedInteger('order_field_id')->nullable();
            $table->unsignedInteger('ward_field_id')->nullable();
            $table->json('split_ward_labels')->nullable();

            $table->unsignedInteger('late_claim_date_field_id')->nullable();
            $table->string('yaffa_ids_field_name', 128)->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auditor_settings');
    }
};
