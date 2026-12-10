<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carbon_mrv_dossiers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('workspace_id')->constrained('users')->restrictOnDelete();
            $table->foreignUuid('operation_id')->constrained('proagro_operations')->restrictOnDelete();
            $table->foreignUuid('plot_id')->constrained('proagro_plots')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->uuid('request_key');
            $table->char('input_hash', 64);
            $table->char('context_version', 64);
            $table->char('geometry_hash', 64);
            $table->longText('payload');
            $table->char('payload_hash', 64);
            $table->timestamps(6);

            $table->unique(['user_id', 'workspace_id', 'request_key'], 'carbon_mrv_request_unique');
            $table->unique(['user_id', 'workspace_id', 'plot_id', 'revision'], 'carbon_mrv_revision_unique');
            $table->index(['user_id', 'workspace_id', 'plot_id', 'created_at'], 'carbon_mrv_scope_index');
        });

        Schema::create('carbon_mrv_evidence_refs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('dossier_id')->constrained('carbon_mrv_dossiers')->restrictOnDelete();
            $table->foreignUuid('inspection_id')->constrained('field_inspections')->restrictOnDelete();
            $table->char('inspection_payload_hash', 64);
            $table->foreignUuid('document_id')->nullable()->constrained('field_inspection_documents')->restrictOnDelete();
            $table->char('document_hash', 64)->nullable();
            $table->unsignedBigInteger('document_size')->nullable();
            $table->timestamps(6);

            $table->unique(['dossier_id', 'inspection_id'], 'carbon_mrv_evidence_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carbon_mrv_evidence_refs');
        Schema::dropIfExists('carbon_mrv_dossiers');
    }
};
