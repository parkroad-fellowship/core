<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('report_summaries', function (Blueprint $table) {
            $table->id();
            $table->ulid()->unique();
            $table->string('tenant_id', 36)->index();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnUpdate()->cascadeOnDelete();

            $table->unsignedSmallInteger('summarizable_type');
            $table->unsignedBigInteger('summarizable_id');
            $table->unsignedSmallInteger('kind');
            $table->unsignedSmallInteger('status');
            $table->longText('content')->nullable();
            $table->json('sections')->nullable();
            $table->string('model')->nullable();
            $table->string('prompt_version')->nullable();
            $table->json('usage')->nullable();
            $table->text('error')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['summarizable_type', 'summarizable_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_summaries');
    }
};
