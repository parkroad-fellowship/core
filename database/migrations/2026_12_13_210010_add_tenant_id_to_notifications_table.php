<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * No foreign key and no Row Level Security: central notifications have no tenant.
     */
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->string('tenant_id', 36)->nullable()->index();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("COMMENT ON COLUMN notifications.tenant_id IS 'no-rls'");
        }
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex(['tenant_id']);
            $table->dropColumn('tenant_id');
        });
    }
};
