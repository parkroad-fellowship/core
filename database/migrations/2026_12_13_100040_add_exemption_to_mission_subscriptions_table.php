<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('mission_subscriptions', function (Blueprint $table) {
            $table->foreignId('exempted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('exempted_at')->nullable();
            $table->text('exemption_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mission_subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('exempted_by');
            $table->dropColumn(['exempted_at', 'exemption_reason']);
        });
    }
};
