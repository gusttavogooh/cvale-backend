<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proagro_operations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('workspace_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('imported_by')->constrained('users')->cascadeOnDelete();
            $table->string('ref_bacen', 100)->nullable();
            $table->string('categoria', 50);
            $table->string('central')->nullable();
            $table->string('cooperativa_codigo', 100)->nullable();
            $table->string('cooperativa_nome')->nullable();
            $table->string('associado_nome')->nullable();
            $table->string('cpf_cnpj', 64)->nullable();
            $table->string('cpf_cnpj_normalizado', 64)->nullable();
            $table->string('cultura');
            $table->string('cidade')->nullable();
            $table->string('uf', 2)->nullable();
            $table->decimal('valor_contratado', 30, 10)->nullable();
            $table->decimal('area_financiada', 30, 10);
            $table->date('data_inicio_plantio')->nullable();
            $table->date('data_final_plantio')->nullable();
            $table->date('data_vencimento')->nullable();
            $table->string('ciclo_cultivar')->nullable();
            $table->string('status', 20)->default('active');
            $table->string('origem_registro', 20)->nullable();
            $table->string('id_operacao_origem', 100)->nullable();
            $table->decimal('valor_liberado', 30, 10)->nullable();
            $table->json('dados_origem')->nullable();
            $table->timestamps();

            $table->unique(['imported_by', 'ref_bacen'], 'proagro_importer_bacen_unique');
            $table->unique(['imported_by', 'origem_registro', 'id_operacao_origem'], 'proagro_importer_origin_unique');
            $table->index(['imported_by', 'data_vencimento'], 'proagro_importer_due_index');
            $table->index(['imported_by', 'cpf_cnpj_normalizado'], 'proagro_importer_document_index');
        });

        Schema::create('proagro_plots', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('operation_id')->constrained('proagro_operations')->cascadeOnDelete();
            $table->string('num_gleba', 100);
            $table->longText('geometry_wkt');
            $table->json('registros_origem')->nullable();
            $table->timestamps();

            $table->unique(['operation_id', 'num_gleba'], 'proagro_operation_plot_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proagro_plots');
        Schema::dropIfExists('proagro_operations');
    }
};
