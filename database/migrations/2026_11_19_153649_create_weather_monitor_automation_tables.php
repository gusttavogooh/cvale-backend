<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weather_monitor_subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->uuid('operation_id');
            $table->foreign('operation_id')->references('id')->on('proagro_operations')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->unsignedInteger('revision')->default(1);
            $table->string('status', 20)->default('disabled');
            $table->dateTime('enabled_at', 6)->nullable();
            $table->dateTime('disabled_at', 6)->nullable();
            $table->dateTime('next_run_at', 6)->nullable();
            $table->dateTime('next_attempt_at', 6)->nullable();
            $table->uuid('run_id')->nullable();
            $table->uuid('job_id')->nullable();
            $table->foreign('job_id')->references('id')->on('weather_monitor_jobs')->nullOnDelete();
            $table->dateTime('last_started_at', 6)->nullable();
            $table->dateTime('last_finished_at', 6)->nullable();
            $table->text('message')->nullable();
            $table->uuid('lease_token')->nullable();
            $table->dateTime('leased_at', 6)->nullable();
            $table->timestamps(6);
            $table->unique(['created_by', 'operation_id'], 'weather_monitor_subscription_owner_operation');
            $table->index(['enabled', 'next_attempt_at'], 'weather_monitor_subscription_due');
        });

        Schema::create('weather_monitor_notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('subscription_id');
            $table->foreign('subscription_id')->references('id')->on('weather_monitor_subscriptions')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('operation_id');
            $table->foreign('operation_id')->references('id')->on('proagro_operations')->cascadeOnDelete();
            $table->uuid('job_id')->nullable();
            $table->foreign('job_id')->references('id')->on('weather_monitor_jobs')->nullOnDelete();
            $table->string('outcome', 20);
            $table->text('message');
            $table->dateTime('created_at', 6);
            $table->index(['recipient_id', 'created_at'], 'weather_monitor_notification_recipient');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weather_monitor_notifications');
        Schema::dropIfExists('weather_monitor_subscriptions');
    }
};
