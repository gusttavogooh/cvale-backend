<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('fire_photo_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('stored_file_id')->nullable()->unique()->constrained('stored_files')->nullOnDelete();
            $table->uuid('capture_key');
            $table->char('input_hash', 64);
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 11, 7);
            $table->decimal('accuracy_meters', 10, 2)->nullable();
            $table->json('detections');
            $table->json('analysis');
            $table->timestamps();
            $table->unique(['user_id', 'capture_key']);
            $table->index(['user_id', 'created_at']);
            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fire_photo_reports');
    }
};
