<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proagro_declared_productivities', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('operation_id')->constrained('proagro_operations')->cascadeOnDelete();
            $table->unsignedSmallInteger('season_year');
            $table->string('crop_key', 40);
            $table->decimal('production_kg', 18, 2);
            $table->decimal('area_ha', 12, 4);
            $table->decimal('yield_kg_ha', 12, 2);
            $table->string('mode', 20);
            $table->string('area_basis', 20);
            $table->foreignId('declared_by')->constrained('users')->cascadeOnDelete();
            $table->dateTime('declared_at', 6);
            $table->json('history');
            $table->timestamps(6);

            $table->unique(['operation_id', 'season_year', 'crop_key'], 'declared_productivity_season_unique');
            $table->index(['owner_id', 'operation_id'], 'declared_productivity_owner_operation');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proagro_declared_productivities');
    }
};
