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
        Schema::create('georef_fire_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workspace_id')->constrained('users')->cascadeOnDelete();
            $table->string('vector_key', 64);
            $table->string('fire_key', 80);
            $table->string('snapshot_version', 64);
            $table->json('payload');
            $table->timestamps();
            $table->unique(['user_id', 'vector_key', 'fire_key'], 'georef_fire_connection_unique');
            $table->index(['user_id', 'updated_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('georef_fire_connections');
    }
};
