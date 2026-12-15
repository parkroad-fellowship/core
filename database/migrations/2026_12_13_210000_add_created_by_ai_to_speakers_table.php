<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Migrations\Migrator;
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

    /**
     * Drops the column only when up() was the one to add it, i.e. the session filler's migration has not run.
     */
    public function down(): void
    {
        $sessionFillerRan = in_array(
            '2026_12_13_200020_add_created_by_ai_to_speakers_table',
            app(Migrator::class)->getRepository()->getRan(),
            true,
        );

        if (!$sessionFillerRan && Schema::hasColumn('speakers', 'created_by_ai')) {
            Schema::table('speakers', function (Blueprint $table) {
                $table->dropColumn('created_by_ai');
            });
        }
    }
};
