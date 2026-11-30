<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * "No document needed" rules for the auditor's spend and income checks:
     * a list of {match: payee|category, id, applies_to: income|spend|both, note}.
     */
    public function up(): void
    {
        Schema::table('auditor_settings', function (Blueprint $table) {
            $table->json('exemptions')->nullable()->after('yaffa_ids_field_name');
        });
    }

    public function down(): void
    {
        Schema::table('auditor_settings', function (Blueprint $table) {
            $table->dropColumn('exemptions');
        });
    }
};
