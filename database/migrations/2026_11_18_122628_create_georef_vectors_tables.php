<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('georef_vectors', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('plot_id')->nullable()->unique()->constrained('proagro_plots')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 200);
            $table->string('field_type', 100)->nullable();
            $table->text('description')->nullable();
            $table->string('color', 7)->default('#16a34a');
            $table->string('target_page', 16)->default('both');
            $table->json('geometry')->nullable();
            $table->json('management_data')->nullable();
            $table->timestamps();
        });

        Schema::create('georef_vector_targets', function (Blueprint $table): void {
            $table->foreignUuid('vector_id')->constrained('georef_vectors')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->primary(['vector_id', 'user_id']);
            $table->index(['user_id', 'vector_id']);
        });

        Schema::create('georef_vector_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('vector_id')->nullable()->constrained('georef_vectors')->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('changes');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('georef_vector_changes');
        Schema::dropIfExists('georef_vector_targets');
        Schema::dropIfExists('georef_vectors');
    }
};
