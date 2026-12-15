<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('financial_accounts', function (Blueprint $table) {
            // The date of an opening balance set by hand that needed no line in the cashbook.
            $table->date('opening_set_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('financial_accounts', function (Blueprint $table) {
            $table->dropColumn('opening_set_on');
        });
    }
};
