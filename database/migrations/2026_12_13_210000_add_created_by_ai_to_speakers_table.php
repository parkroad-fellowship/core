<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * The session filler adds the same column, so only add it when it is missing.
     */
    public function up(): void
    {
        if (!Schema::hasColumn('speakers', 'created_by_ai')) {
            Schema::table('speakers', function (Blueprint $table) {
                $table->boolean('created_by_ai')->default(false);
            });
        }

        Schema::table('speakers', function (Blueprint $table) {
            $table->string('phone_number')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('speakers', 'created_by_ai')) {
            Schema::table('speakers', function (Blueprint $table) {
                $table->dropColumn('created_by_ai');
            });
        }
    }
};
