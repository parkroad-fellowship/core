<?php

use App\Models\Transcript;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('mission_session_transcripts', function (Blueprint $table) {
            // Set when the session filler puts a recording on a session.
            $table->timestamp('linked_by_ai_at')->nullable();
        });

        // Links made before this column: only the filler put a timed recording on a session unsigned.
        Transcript::withTrashed()
            ->whereNotNull('recorded_at')
            ->whereNotNull('mission_session_id')
            ->whereNull('linked_by_person_at')
            ->toBase()
            ->update(['linked_by_ai_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('mission_session_transcripts', function (Blueprint $table) {
            $table->dropColumn('linked_by_ai_at');
        });
    }
};
