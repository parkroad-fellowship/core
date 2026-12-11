<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * The partial unique index is raw SQL because the schema builder cannot express its `where` clause.
     */
    public function up(): void
    {
        Schema::create('soul_tallies', function (Blueprint $table) {
            $table->id();
            $table->ulid()->unique();
            $table->string('tenant_id', 36)->index();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnUpdate()->cascadeOnDelete();

            $table->foreignId('mission_id')->constrained();
            $table->unsignedSmallInteger('decision_type');
            $table->unsignedInteger('count');
            $table->text('notes')->nullable();

            $table->timestamps();
            $table->softDeletes();
        });

        DB::statement(
            'create unique index soul_tallies_mission_decision_unique on soul_tallies (mission_id, decision_type) where deleted_at is null',
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('soul_tallies');
    }
};
