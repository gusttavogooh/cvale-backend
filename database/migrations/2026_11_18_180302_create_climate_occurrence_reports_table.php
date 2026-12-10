<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('climate_occurrence_reports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('operation_id')->constrained('proagro_operations')->cascadeOnDelete();
            $table->uuid('plot_id');
            $table->char('geometry_hash', 64);
            $table->char('input_version', 64);
            $table->char('cache_key', 64)->unique();
            $table->date('from_date');
            $table->date('to_date');
            $table->longText('payload');
            $table->char('payload_hash', 64);
            $table->longText('series_payload');
            $table->char('series_hash', 64);
            $table->foreignUuid('file_id')->nullable()->constrained('stored_files')->nullOnDelete();
            $table->char('pdf_hash', 64)->nullable();
            $table->timestamps(6);
            $table->index(['user_id', 'plot_id', 'created_at'], 'climate_report_plot_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('climate_occurrence_reports');
    }
};
