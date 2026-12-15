<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * One mobile app signs requests for every organisation, so API clients belong to the platform.
     *
     * DB::statement because Row Level Security has no schema builder: without disabling it the table
     * would keep it enabled with no policy left, which hides every row.
     */
    public function up(): void
    {
        $foreignKeys = collect(Schema::getForeignKeys('api_clients'))
            ->filter(fn(array $key): bool => $key['columns'] === ['tenant_id']);

        Schema::table('api_clients', function (Blueprint $table) use ($foreignKeys) {
            foreach ($foreignKeys as $foreignKey) {
                $table->dropForeign($foreignKey['name']);
            }

            if (Schema::hasIndex('api_clients', ['tenant_id'])) {
                $table->dropIndex(['tenant_id']);
            }

            $table->dropColumn('tenant_id');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE api_clients DISABLE ROW LEVEL SECURITY');
        }
    }

    public function down(): void
    {
        Schema::table('api_clients', function (Blueprint $table) {
            $table->string('tenant_id', 36)->nullable()->index();
        });
    }
};
