<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('field_inspection_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->string('type', 20);
            $table->unsignedBigInteger('size');
            $table->string('mime', 100);
            $table->string('storage_path')->unique();
            $table->string('source', 50);
            $table->json('tags')->nullable();
            $table->timestamps(6);
            $table->softDeletes();
        });

        Schema::create('field_inspections', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('workspace_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('operation_id')->constrained('proagro_operations')->cascadeOnDelete();
            $table->foreignUuid('plot_id')->constrained('proagro_plots')->cascadeOnDelete();
            $table->uuid('request_key');
            $table->char('input_hash', 64);
            $table->char('context_version', 64);
            $table->char('geometry_hash', 64);
            $table->date('visit_date');
            $table->longText('payload');
            $table->char('payload_hash', 64);
            $table->foreignUuid('document_id')->nullable()->constrained('field_inspection_documents')->nullOnDelete();
            $table->char('pdf_hash', 64)->nullable();
            $table->timestamps(6);

            $table->unique(['user_id', 'workspace_id', 'request_key'], 'field_inspection_request_unique');
            $table->index(['user_id', 'workspace_id', 'operation_id', 'plot_id'], 'field_inspection_scope_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('field_inspections');
        Schema::dropIfExists('field_inspection_documents');
    }
};
