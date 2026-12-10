<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zarc_risk_imports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('snapshot_id', 64)->index();
            $table->unsignedSmallInteger('season_start');
            $table->string('state', 16);
            $table->unsignedBigInteger('row_count')->default(0);
            $table->string('failure_code', 64)->nullable();
            $table->timestamp('started_at', 6);
            $table->timestamp('finished_at', 6)->nullable();
        });

        Schema::create('zarc_risk_snapshots', function (Blueprint $table): void {
            $table->char('id', 64)->primary();
            $table->foreignUuid('import_id')->unique()->constrained('zarc_risk_imports')->restrictOnDelete();
            $table->unsignedSmallInteger('season_start')->index();
            $table->unsignedSmallInteger('season_end');
            $table->string('contract_version', 64);
            $table->unsignedBigInteger('csv_bytes');
            $table->char('csv_sha256', 64);
            $table->unsignedBigInteger('row_count');
            $table->longText('provenance');
            $table->timestamp('published_at', 6);
        });

        Schema::create('zarc_risk_publications', function (Blueprint $table): void {
            $table->unsignedSmallInteger('season_start')->primary();
            $table->char('snapshot_id', 64);
            $table->foreign('snapshot_id')->references('id')->on('zarc_risk_snapshots')->restrictOnDelete();
        });

        Schema::create('zarc_risk_rows', function (Blueprint $table): void {
            $table->foreignUuid('import_id')->constrained('zarc_risk_imports')->restrictOnDelete();
            $table->unsignedInteger('source_row');
            $table->string('crop_code', 20);
            $table->string('crop_name', 200);
            $table->unsignedTinyInteger('cycle_code');
            $table->unsignedTinyInteger('soil_code');
            $table->char('municipality_code', 7);
            $table->char('state', 2);
            $table->string('municipality_name', 200)->nullable();
            $table->unsignedTinyInteger('climate_code');
            $table->string('climate_name', 200);
            $table->unsignedTinyInteger('management_code');
            $table->string('management_name', 200);
            $table->string('productivity_classification', 100)->nullable();
            $table->unsignedTinyInteger('management_level_code')->nullable();
            $table->char('sicor_municipality_code', 6)->nullable();
            $table->char('mesoregion_code', 2)->nullable();
            $table->char('microregion_code', 3)->nullable();
            $table->string('ordinance', 200);
            $table->text('period_values');
            $table->primary(['import_id', 'source_row']);
            $table->index(['import_id', 'municipality_code', 'crop_code', 'soil_code', 'cycle_code', 'source_row'], 'zarc_risk_selection');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zarc_risk_rows');
        Schema::dropIfExists('zarc_risk_publications');
        Schema::dropIfExists('zarc_risk_snapshots');
        Schema::dropIfExists('zarc_risk_imports');
    }
};
