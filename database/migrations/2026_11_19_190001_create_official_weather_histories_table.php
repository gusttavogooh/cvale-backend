<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('official_weather_histories', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('area_id', 100);
            $table->char('area_hash', 64);
            $table->date('from_date');
            $table->date('to_date');
            $table->timestamp('retrieved_at', 6);
            $table->longText('payload');
            $table->char('integrity_hash', 64);
            $table->index(['user_id', 'area_id', 'from_date', 'to_date'], 'official_history_selection');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('official_weather_histories');
    }
};
