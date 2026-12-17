<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * SumUp import: one connection per user (their SumUp API key, encrypted, and where the sales and
     * fees go in YAFFA), and a record of every SumUp sale, refund and daily fee already imported, so a
     * rerun never records anything twice.
     */
    public function up(): void
    {
        Schema::create('sumup_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('merchant_code', 32)->nullable();
            $table->text('api_key')->nullable();
            $table->foreignId('account_entity_id')->nullable()->constrained('account_entities')->nullOnDelete();
            $table->foreignId('sale_payee_id')->nullable()->constrained('account_entities')->nullOnDelete();
            $table->foreignId('fee_payee_id')->nullable()->constrained('account_entities')->nullOnDelete();
            $table->foreignId('default_category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->foreignId('fee_category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->json('category_rules')->nullable();
            $table->date('import_from')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->json('last_run_summary')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('sumup_imported_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sumup_connection_id')->constrained('sumup_connections')->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('reference', 64);
            $table->date('booked_on');
            $table->decimal('amount', 15, 4);
            $table->decimal('fee_amount', 15, 4)->default(0);
            $table->foreignId('transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
            $table->timestamps();

            $table->unique(['sumup_connection_id', 'kind', 'reference']);
            $table->index(['sumup_connection_id', 'booked_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sumup_imported_items');
        Schema::dropIfExists('sumup_connections');
    }
};
