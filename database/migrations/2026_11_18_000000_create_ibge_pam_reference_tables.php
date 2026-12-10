<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ibge_pam_datasets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('sha256', 64)->nullable();
            $table->unsignedSmallInteger('year_from')->nullable();
            $table->unsignedSmallInteger('year_to')->nullable();
            $table->json('tables')->nullable();
            $table->json('metadata')->nullable();
            $table->dateTime('collected_at', 6)->nullable();
            $table->dateTime('created_at', 6);
        });

        Schema::create('ibge_pam_active', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->foreignUuid('dataset_id')->nullable()->constrained('ibge_pam_datasets')->restrictOnDelete();
        });
        DB::table('ibge_pam_active')->insert(['id' => 1, 'dataset_id' => null]);

        Schema::create('ibge_pam_municipalities', function (Blueprint $table): void {
            $table->foreignUuid('dataset_id')->constrained('ibge_pam_datasets')->cascadeOnDelete();
            $table->string('code', 7);
            $table->string('name', 200);
            $table->string('name_key', 200);
            $table->string('state', 2);
            $table->boolean('ambiguous');
            $table->primary(['dataset_id', 'code'], 'ibge_pam_municipalities_pk');
            $table->index(['dataset_id', 'state', 'name_key'], 'ibge_pam_municipalities_name_idx');
        });

        Schema::create('ibge_pam_products', function (Blueprint $table): void {
            $table->foreignUuid('dataset_id')->constrained('ibge_pam_datasets')->cascadeOnDelete();
            $table->string('crop_key', 40);
            $table->string('table_code', 4);
            $table->string('product_code', 8);
            $table->string('product_name', 200);
            $table->unsignedSmallInteger('year_from');
            $table->unsignedSmallInteger('year_to');
            $table->string('caveat', 255)->nullable();
            $table->primary(['dataset_id', 'crop_key'], 'ibge_pam_products_pk');
        });

        Schema::create('ibge_pam_values', function (Blueprint $table): void {
            $table->foreignUuid('dataset_id')->constrained('ibge_pam_datasets')->cascadeOnDelete();
            $table->string('municipality_code', 7);
            $table->string('crop_key', 40);
            $table->unsignedSmallInteger('year');
            $table->double('yield_kg_ha')->nullable();
            $table->double('harvested_area_ha')->nullable();
            $table->double('production_t')->nullable();
            $table->string('yield_symbol', 3)->nullable();
            $table->primary(['dataset_id', 'municipality_code', 'crop_key', 'year'], 'ibge_pam_values_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ibge_pam_values');
        Schema::dropIfExists('ibge_pam_products');
        Schema::dropIfExists('ibge_pam_municipalities');
        Schema::dropIfExists('ibge_pam_active');
        Schema::dropIfExists('ibge_pam_datasets');
    }
};
