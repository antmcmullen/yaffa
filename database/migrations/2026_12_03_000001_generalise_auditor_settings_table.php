<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * The ward columns become cost centres, and an audit can be limited to the bank statements.
     */
    public function up(): void
    {
        Schema::table('auditor_settings', function (Blueprint $table) {
            $table->renameColumn('ward_field_id', 'cost_centre_field_id');
            $table->renameColumn('split_ward_labels', 'split_cost_centre_labels');
        });
        Schema::table('auditor_settings', function (Blueprint $table) {
            $table->boolean('statements_only')->default(false)->after('enabled');
        });
    }

    public function down(): void
    {
        Schema::table('auditor_settings', function (Blueprint $table) {
            $table->dropColumn('statements_only');
        });
        Schema::table('auditor_settings', function (Blueprint $table) {
            $table->renameColumn('cost_centre_field_id', 'ward_field_id');
            $table->renameColumn('split_cost_centre_labels', 'split_ward_labels');
        });
    }
};
