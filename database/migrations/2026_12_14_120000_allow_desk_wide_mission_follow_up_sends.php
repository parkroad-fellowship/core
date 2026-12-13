<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Some desk reminders are about no one mission. The table's existing unique index cannot hold those
 * to one a day (nulls never collide), so a partial one does. Row level security is unchanged.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('mission_follow_up_sends', function (Blueprint $table) {
            $table->unsignedBigInteger('mission_id')->nullable()->change();
        });

        DB::statement(
            'CREATE UNIQUE INDEX mission_follow_up_sends_desk_daily_unique'
            . ' ON mission_follow_up_sends (tenant_id, kind, sent_on) WHERE mission_id IS NULL',
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX mission_follow_up_sends_desk_daily_unique');
        DB::table('mission_follow_up_sends')->whereNull('mission_id')->delete();

        Schema::table('mission_follow_up_sends', function (Blueprint $table) {
            $table->unsignedBigInteger('mission_id')->nullable(false)->change();
        });
    }
};
