<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * An account, paybill or till number may begin with a zero, which a number column drops.
     */
    public function up(): void
    {
        Schema::table('payment_instructions', function (Blueprint $table) {
            $table->string('bank_account_number')->nullable()->change();
            $table->string('paybill_number')->nullable()->change();
            $table->string('till_number')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('payment_instructions', function (Blueprint $table) {
            $table->bigInteger('bank_account_number')->nullable()->change();
            $table->bigInteger('paybill_number')->nullable()->change();
            $table->bigInteger('till_number')->nullable()->change();
        });
    }
};
