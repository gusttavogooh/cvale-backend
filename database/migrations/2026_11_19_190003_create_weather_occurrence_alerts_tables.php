<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('weather_monitor_job_plots', function (Blueprint $table): void {
            $table->index(['plot_id', 'operation_id', 'checked_at', 'job_id'], 'weather_monitor_plot_checked');
        });

        Schema::create('weather_occurrence_alerts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('operation_id');
            $table->uuid('plot_id');
            $table->char('geometry_hash', 64);
            $table->char('event_key', 64)->unique();
            $table->char('evidence_hash', 64);
            $table->uuid('job_id');
            $table->string('risk_type', 20);
            $table->string('forecast_severity', 16);
            $table->dateTime('starts_at', 6);
            $table->dateTime('ends_at', 6);
            $table->dateTime('checked_at', 6);
            $table->dateTime('valid_until', 6);
            $table->longText('evidence_payload');
            $table->char('integrity_hash', 64);
            $table->unsignedInteger('revision')->default(1);
            $table->string('review_status', 20)->default('open');
            $table->dateTime('reviewed_at', 6)->nullable();
            $table->dateTime('ended_at', 6)->nullable();
            $table->string('ended_reason', 20)->nullable();
            $table->timestamps(6);
            $table->index(['recipient_id', 'updated_at'], 'weather_occurrence_recipient_updated');
            $table->index(['recipient_id', 'plot_id', 'geometry_hash'], 'weather_occurrence_recipient_plot');
        });

        Schema::create('weather_occurrence_cursors', function (Blueprint $table): void {
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('plot_id');
            $table->uuid('operation_id');
            $table->char('geometry_hash', 64);
            $table->uuid('job_id');
            $table->char('snapshot_hash', 64);
            $table->dateTime('checked_at', 6);
            $table->dateTime('valid_until', 6);
            $table->unsignedSmallInteger('risk_count');
            $table->dateTime('derived_at', 6);
            $table->primary(['recipient_id', 'plot_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weather_occurrence_cursors');
        Schema::dropIfExists('weather_occurrence_alerts');
        Schema::table('weather_monitor_job_plots', function (Blueprint $table): void {
            $table->dropIndex('weather_monitor_plot_checked');
        });
    }
};
