<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mission_nudge_pushes', function (Blueprint $table) {
            $table->id();
            $table->ulid()->unique();
            $table->string('tenant_id', 36)->index();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnUpdate()->cascadeOnDelete();

            $table->foreignId('mission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->constrained()->cascadeOnDelete();
            $table->date('sent_on');
            $table->timestamp('sent_at');

            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'mission_id', 'member_id', 'sent_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mission_nudge_pushes');
    }
};
