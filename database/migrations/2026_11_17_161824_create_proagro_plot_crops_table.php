<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['sqlite', 'mysql', 'mariadb'], true)) {
            throw new RuntimeException('O histórico imutável de culturas exige SQLite, MySQL ou MariaDB.');
        }

        Schema::create('proagro_plot_crops', function (Blueprint $table): void {
            $table->bigIncrements('seq');
            $table->uuid('id')->unique();
            $table->uuid('plot_id');
            $table->uuid('operation_id');
            $table->string('ref_bacen', 100)->nullable();
            $table->string('plot_number', 100)->nullable();
            $table->string('financed_crop')->nullable();
            $table->string('previous_crop')->nullable();
            $table->string('crop', 40);
            $table->date('started_on');
            $table->text('reason');
            $table->unsignedBigInteger('changed_by');
            $table->string('changed_by_name', 200);
            $table->dateTime('created_at', 6);

            // A trilha sobrevive à exclusão da gleba, da operação e do autor.
            $table->index(['plot_id', 'seq'], 'plot_crops_plot_sequence');
            $table->index(['operation_id', 'plot_id', 'seq'], 'plot_crops_operation_sequence');
        });

        try {
            foreach (['UPDATE', 'DELETE'] as $action) {
                $trigger = 'plot_crops_block_'.strtolower($action);
                $statement = $driver === 'sqlite'
                    ? "CREATE TRIGGER {$trigger} BEFORE {$action} ON proagro_plot_crops BEGIN SELECT RAISE(ABORT, 'O histórico de culturas é imutável.'); END"
                    : "CREATE TRIGGER {$trigger} BEFORE {$action} ON proagro_plot_crops FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'O histórico de culturas é imutável.'";
                DB::unprepared($statement);
            }
        } catch (Throwable $exception) {
            Schema::dropIfExists('proagro_plot_crops');
            throw $exception;
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('proagro_plot_crops');
    }
};
