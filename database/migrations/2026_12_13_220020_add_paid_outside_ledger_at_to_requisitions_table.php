<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('requisitions', function (Blueprint $table) {
            $table->timestamp('paid_outside_ledger_at')->nullable();
            // Set when the treasurer takes the mark off, so a later import does not put it back.
            $table->timestamp('payout_confirmed_due_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('requisitions', function (Blueprint $table) {
            $table->dropColumn(['paid_outside_ledger_at', 'payout_confirmed_due_at']);
        });
    }
};
