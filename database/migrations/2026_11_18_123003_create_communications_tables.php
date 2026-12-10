<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comm_templates', function (Blueprint $table): void {
            $table->string('id', 100)->primary();
            $table->foreignId('workspace_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('updated_by_name');
            $table->string('name');
            $table->text('description');
            $table->string('channel', 20);
            $table->string('category', 32);
            $table->string('subject', 500)->nullable();
            $table->string('preheader', 500)->nullable();
            $table->longText('body');
            $table->json('variables');
            $table->string('status', 16);
            $table->unsignedBigInteger('sent_count')->default(0);
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['workspace_id', 'updated_at']);
        });

        Schema::create('comm_invites', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('workspace_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('invited_by_name');
            $table->string('email');
            $table->string('phone', 32)->nullable();
            $table->string('role', 32);
            $table->string('tenant');
            $table->string('channel', 20);
            $table->string('status', 16)->default('pending');
            $table->string('template_id', 100)->nullable();
            $table->foreign('template_id')->references('id')->on('comm_templates')->nullOnDelete();
            $table->string('template_name');
            $table->string('subject', 500);
            $table->longText('body');
            $table->string('registration_url', 2048);
            $table->string('delivery_status', 16)->default('queued');
            $table->text('last_error')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['workspace_id', 'sent_at']);
            $table->index(['workspace_id', 'email', 'tenant', 'status'], 'comm_invites_duplicate_index');
        });

        Schema::create('comm_delivery_log', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('workspace_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('template_id', 100)->nullable();
            $table->foreign('template_id')->references('id')->on('comm_templates')->nullOnDelete();
            $table->foreignUuid('invite_id')->nullable()->constrained('comm_invites')->nullOnDelete();
            $table->string('template_name');
            $table->string('channel', 20);
            $table->string('recipient');
            $table->string('provider', 20)->default('brevo');
            $table->string('provider_message_id', 512)->nullable();
            $table->string('status', 16)->default('queued');
            $table->string('error_code', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('attempted_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'created_at']);
        });

        Schema::create('comm_audit_log', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('workspace_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('template_id', 100)->nullable();
            $table->foreign('template_id')->references('id')->on('comm_templates')->nullOnDelete();
            $table->string('template_name');
            $table->string('channel', 20);
            $table->string('action', 20);
            $table->string('actor');
            $table->string('actor_email')->nullable();
            $table->ipAddress('ip_address')->nullable();
            $table->json('changes');
            $table->text('note')->nullable();
            $table->timestamp('created_at');
            $table->index(['workspace_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comm_audit_log');
        Schema::dropIfExists('comm_delivery_log');
        Schema::dropIfExists('comm_invites');
        Schema::dropIfExists('comm_templates');
    }
};
