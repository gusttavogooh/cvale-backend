<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('satellite_yield_validation_dossiers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('operation_id')->constrained('proagro_operations')->restrictOnDelete();
            $table->foreignUuid('plot_id')->constrained('proagro_plots')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->uuid('request_key');
            $table->char('input_hash', 64);
            $table->char('context_version', 64);
            $table->char('geometry_hash', 64);
            $table->longText('payload');
            $table->char('payload_hash', 64);
            $table->timestamps(6);

            $table->unique(['user_id', 'workspace_id', 'request_key'], 'yield_validation_request_unique');
            $table->unique(['user_id', 'workspace_id', 'plot_id', 'revision'], 'yield_validation_revision_unique');
            $table->index(['user_id', 'workspace_id', 'operation_id', 'plot_id'], 'yield_validation_scope_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('satellite_yield_validation_dossiers');
    }
};
