<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inspection_signing_preparations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('inspection_id')->constrained('field_inspections')->restrictOnDelete();
            $table->foreignUuid('document_id')->constrained('field_inspection_documents')->restrictOnDelete();
            $table->char('document_sha256', 64);
            $table->char('inspection_payload_hash', 64);
            $table->char('context_version', 64);
            $table->char('geometry_hash', 64);
            $table->unsignedInteger('state_version');
            $table->text('checklist');
            $table->char('state_hash', 64);
            $table->timestamps(6);
            $table->unique(['user_id', 'workspace_id', 'inspection_id', 'document_id'], 'inspection_signing_source_unique');
        });

        Schema::create('inspection_signing_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('preparation_id')->constrained('inspection_signing_preparations')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained('users')->restrictOnDelete();
            $table->uuid('request_key');
            $table->char('input_hash', 64);
            $table->string('action', 30);
            $table->unsignedInteger('state_version');
            $table->char('state_hash', 64);
            $table->timestamp('created_at', 6);
            $table->unique(['user_id', 'workspace_id', 'request_key'], 'inspection_signing_protocol_unique');
            $table->unique(['preparation_id', 'state_version'], 'inspection_signing_version_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inspection_signing_events');
        Schema::dropIfExists('inspection_signing_preparations');
    }
};
