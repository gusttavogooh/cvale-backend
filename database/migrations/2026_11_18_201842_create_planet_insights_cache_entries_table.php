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
        Schema::create('planet_insights_cache_entries', function (Blueprint $table) {
            $table->char('key', 64)->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 12);
            $table->char('context_hash', 64);
            $table->uuid('receipt_id')->nullable()->unique();
            $table->longText('payload');
            $table->char('payload_hash', 64);
            $table->unsignedInteger('size_bytes');
            $table->timestamp('expires_at', 6)->index();
            $table->timestamp('last_used_at', 6)->index();
            $table->timestamps(6);
            $table->index(['user_id', 'last_used_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('planet_insights_cache_entries');
    }
};
