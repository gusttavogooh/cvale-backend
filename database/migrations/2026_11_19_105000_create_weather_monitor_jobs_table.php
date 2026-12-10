<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weather_monitor_jobs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->uuid('operation_id');
            $table->string('provider_id', 80);
            $table->string('provider_version', 80);
            $table->unsignedSmallInteger('total_plots');
            $table->timestamps(6);
            $table->index(['created_by', 'operation_id', 'created_at'], 'weather_monitor_owner_operation');
        });

        Schema::create('weather_monitor_job_plots', function (Blueprint $table): void {
            $table->uuid('job_id');
            $table->foreign('job_id')->references('id')->on('weather_monitor_jobs')->cascadeOnDelete();
            $table->uuid('plot_id');
            $table->uuid('operation_id');
            $table->char('geometry_hash', 64);
            $table->string('status', 20)->default('pending');
            $table->longText('result_payload')->nullable();
            $table->char('integrity_hash', 64)->nullable();
            $table->dateTime('checked_at', 6)->nullable();
            $table->dateTime('valid_until', 6)->nullable();
            $table->string('risk_level', 16)->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->uuid('lease_token')->nullable();
            $table->dateTime('leased_at', 6)->nullable();
            $table->timestamps(6);
            $table->primary(['job_id', 'plot_id']);
            $table->index(['job_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weather_monitor_job_plots');
        Schema::dropIfExists('weather_monitor_jobs');
    }
};
