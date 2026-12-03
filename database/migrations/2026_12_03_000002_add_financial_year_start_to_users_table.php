<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * A date on which the user's financial year starts. It repeats every year, so only its day and
     * month count; null means the calendar year.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->date('financial_year_start')->nullable()->after('end_date');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('financial_year_start');
        });
    }
};
