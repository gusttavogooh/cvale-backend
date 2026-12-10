<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_credentials', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->char('key_hash', 64)->unique();
            $table->string('key_prefix', 24)->index();
            $table->char('last_four', 4);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'revoked_at']);
        });

        Schema::create('integration_webhooks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('url', 2048);
            $table->json('events');
            $table->boolean('active')->default(true);
            $table->text('secret');
            $table->string('secret_prefix', 16);
            $table->char('secret_last_four', 4);
            $table->string('last_test_status', 20)->nullable();
            $table->unsignedSmallInteger('last_test_http_status')->nullable();
            $table->unsignedInteger('last_test_duration_ms')->nullable();
            $table->timestamp('last_tested_at')->nullable();
            $table->string('last_test_error', 255)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'active']);
        });

        Schema::create('integration_api_logs', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('credential_id')->constrained('integration_credentials')->cascadeOnDelete();
            $table->string('method', 10);
            $table->string('path', 255);
            $table->unsignedSmallInteger('status');
            $table->unsignedInteger('duration_ms');
            $table->timestamp('created_at');
            $table->index(['user_id', 'created_at']);
            $table->index(['user_id', 'status', 'created_at']);
            $table->index(['user_id', 'method', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_api_logs');
        Schema::dropIfExists('integration_webhooks');
        Schema::dropIfExists('integration_credentials');
    }
};
