<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * A link can be for one line (transaction item) of a transaction, or for the whole transaction (NULL).
     */
    public function up(): void
    {
        Schema::table('paperless_document_links', function (Blueprint $table) {
            $table->foreignId('transaction_item_id')->nullable()->after('transaction_id')
                ->constrained('transaction_items')->cascadeOnDelete();

            // The new unique index also starts with transaction_id, so the transaction FK keeps an index.
            $table->unique(['transaction_id', 'paperless_document_id', 'transaction_item_id'], 'paperless_links_transaction_document_item_unique');
            $table->dropUnique('paperless_links_transaction_document_unique');
        });
    }

    public function down(): void
    {
        Schema::table('paperless_document_links', function (Blueprint $table) {
            $table->unique(['transaction_id', 'paperless_document_id'], 'paperless_links_transaction_document_unique');
            $table->dropUnique('paperless_links_transaction_document_item_unique');
            $table->dropConstrainedForeignId('transaction_item_id');
        });
    }
};
