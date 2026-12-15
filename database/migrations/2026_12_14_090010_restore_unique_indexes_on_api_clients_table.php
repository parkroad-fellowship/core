<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Dropping api_clients.tenant_id took the per-tenant unique indexes with it.
     */
    public function up(): void
    {
        $this->mergeDuplicates();

        Schema::table('api_clients', function (Blueprint $table) {
            $table->unique('app_id');
            $table->unique('ulid');
        });
    }

    public function down(): void
    {
        Schema::table('api_clients', function (Blueprint $table) {
            $table->dropUnique(['app_id']);
            $table->dropUnique(['ulid']);
        });
    }

    /**
     * Keeps one client per app: a live, active one before the rest, then the oldest. Tokens move to
     * it. DB:: because migrations must not depend on the model's current shape.
     */
    private function mergeDuplicates(): void
    {
        $clients = DB::table('api_clients')
            ->orderByRaw('deleted_at IS NOT NULL')
            ->orderByDesc('is_active')
            ->orderBy('id')
            ->get(['id', 'app_id']);

        foreach ($clients->groupBy('app_id') as $sameApp) {
            $duplicates = $sameApp->skip(1)->pluck('id');

            if ($duplicates->isEmpty()) {
                continue;
            }

            DB::table('personal_access_tokens')
                ->whereIn('api_client_id', $duplicates)
                ->update(['api_client_id' => $sameApp->first()->id]);

            DB::table('api_clients')->whereIn('id', $duplicates)->delete();
        }
    }
};
