<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('mission_session_transcripts', function (Blueprint $table) {
            $table->timestamp('recorded_at')->nullable();
            // Set when a person links or unlinks a recording, so nothing automatic moves it again.
            $table->timestamp('linked_by_person_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mission_session_transcripts', function (Blueprint $table) {
            $table->dropColumn(['recorded_at', 'linked_by_person_at']);
        });
    }
};
