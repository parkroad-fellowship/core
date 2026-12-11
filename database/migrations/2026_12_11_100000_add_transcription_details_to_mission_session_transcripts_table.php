<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('mission_session_transcripts', function (Blueprint $table) {
            // A transcript exists from the moment its audio is converted, before Azure has it.
            $table->text('transcription_status_url')->nullable()->change();

            $table->foreignId('text_media_id')->nullable()->constrained('media')->nullOnDelete();
            $table->string('locale', 10)->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->unsignedSmallInteger('speaker_count')->nullable();
            $table->jsonb('phrases')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('submitted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mission_session_transcripts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('text_media_id');
            $table->dropColumn(['locale', 'duration_seconds', 'speaker_count', 'phrases', 'error', 'submitted_at']);
        });
    }
};
