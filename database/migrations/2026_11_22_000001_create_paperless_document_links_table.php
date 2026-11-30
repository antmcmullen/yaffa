<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * Confirmed links between a YAFFA transaction and its supporting Paperless NGX document,
     * made on the auditor page. The document id refers to the external Paperless instance.
     */
    public function up(): void
    {
        Schema::create('paperless_document_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('transaction_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('paperless_document_id');
            $table->timestamps();

            $table->unique(['transaction_id', 'paperless_document_id'], 'paperless_links_transaction_document_unique');
            $table->index(['user_id', 'paperless_document_id'], 'paperless_links_user_document_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paperless_document_links');
    }
};
