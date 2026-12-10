<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('climate_archive_snapshots', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('query_hash', 64)->index();
            $table->string('source_model', 100);
            $table->date('from_date');
            $table->date('to_date');
            $table->decimal('requested_latitude', 10, 6);
            $table->decimal('requested_longitude', 10, 6);
            $table->string('timezone', 100);
            $table->unsignedInteger('missing_days');
            $table->unsignedInteger('missing_variables');
            $table->longText('payload');
            $table->char('integrity_hash', 64);
            $table->timestamp('retrieved_at', 6);
            $table->timestamp('expires_at')->index();
        });
        Schema::create('climate_archive_findings', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignUuid('snapshot_id')->constrained('climate_archive_snapshots')->cascadeOnDelete();
            $table->date('date');
            $table->string('category', 20);
            $table->string('severity', 10);
            $table->string('title', 200);
            $table->text('detail');
            $table->unique(['snapshot_id', 'date', 'category'], 'climate_snapshot_finding_unique');
        });
        Schema::create('climate_scan_jobs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('operation_id')->nullable()->constrained('proagro_operations')->cascadeOnDelete();
            $table->json('plot_numbers');
            $table->char('selection_hash', 64);
            $table->date('from_date');
            $table->date('to_date');
            $table->unsignedInteger('total_plots');
            $table->timestamps(6);
            $table->index(['created_by', 'selection_hash', 'created_at'], 'climate_job_lookup_index');
            $table->index(['created_by', 'operation_id', 'created_at'], 'climate_job_operation_index');
        });
        Schema::create('climate_scan_job_plots', function (Blueprint $table): void {
            $table->foreignUuid('job_id')->constrained('climate_scan_jobs')->cascadeOnDelete();
            $table->uuid('plot_id');
            $table->foreignUuid('operation_id')->constrained('proagro_operations')->cascadeOnDelete();
            $table->char('geometry_hash', 64);
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->uuid('lease_token')->nullable();
            $table->timestamp('leased_at')->nullable();
            $table->foreignUuid('snapshot_id')->nullable()->constrained('climate_archive_snapshots')->restrictOnDelete();
            $table->text('error_message')->nullable();
            $table->timestamps(6);
            $table->primary(['job_id', 'plot_id']);
            $table->index(['job_id', 'status', 'leased_at'], 'climate_plot_claim_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('climate_scan_job_plots');
        Schema::dropIfExists('climate_scan_jobs');
        Schema::dropIfExists('climate_archive_findings');
        Schema::dropIfExists('climate_archive_snapshots');
    }
};
