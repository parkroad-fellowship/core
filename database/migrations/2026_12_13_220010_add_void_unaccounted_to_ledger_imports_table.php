<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('ledger_imports', function (Blueprint $table) {
            // The treasurer's choice to take lines no workbook row accounts for off the books.
            $table->boolean('void_unaccounted')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('ledger_imports', function (Blueprint $table) {
            $table->dropColumn('void_unaccounted');
        });
    }
};
