<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ledger_entries', function (Blueprint $table) {
            // The workbook row an imported line came from ("year|sheet|row|column") and what it said.
            $table->string('import_row_key')->nullable();
            $table->string('import_fingerprint')->nullable();

            $table->index(['tenant_id', 'import_row_key']);
        });
    }

    public function down(): void
    {
        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'import_row_key']);
            $table->dropColumn(['import_row_key', 'import_fingerprint']);
        });
    }
};
