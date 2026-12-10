<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_workflows', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('webhook_id')->nullable()->constrained('integration_webhooks')->nullOnDelete();
            $table->string('name', 100);
            $table->string('description', 500)->nullable();
            $table->string('trigger_type', 20);
            $table->boolean('active')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->string('last_run_status', 20)->nullable();
            $table->unsignedInteger('last_run_duration_ms')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'active']);
            $table->index(['user_id', 'last_run_at']);
        });

        Schema::create('integration_workflow_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workflow_id')->constrained('integration_workflows')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('replay_of_id')->nullable()->index();
            $table->uuid('correlation_id')->unique();
            $table->string('trigger_type', 20);
            $table->string('status', 20);
            $table->json('input');
            $table->json('output')->nullable();
            $table->json('steps');
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'started_at']);
            $table->index(['workflow_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_workflow_runs');
        Schema::dropIfExists('integration_workflows');
    }
};
