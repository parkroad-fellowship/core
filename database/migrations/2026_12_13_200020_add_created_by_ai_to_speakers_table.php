<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // The speaker catalogue work adds the same column, so whichever runs first creates it.
        if (!Schema::hasColumn('speakers', 'created_by_ai')) {
            Schema::table('speakers', function (Blueprint $table) {
                $table->boolean('created_by_ai')->default(false);
            });
        }

        // A speaker the AI reads out of the notes has no phone number.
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
