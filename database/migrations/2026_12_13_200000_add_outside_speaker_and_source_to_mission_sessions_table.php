<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('mission_sessions', function (Blueprint $table) {
            $table->unsignedBigInteger('facilitator_id')->nullable()->change();
            $table->longText('notes')->nullable()->change();

            $table->foreignId('external_speaker_id')->nullable()->constrained('speakers')->nullOnDelete();
            $table->tinyInteger('source')->default(1);
            $table->timestamp('edited_by_person_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mission_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('external_speaker_id');
            $table->dropColumn(['source', 'edited_by_person_at']);
        });
    }
};
