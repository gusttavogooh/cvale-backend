<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 120)->nullable();
            $table->string('email', 254)->index();
            $table->string('subject', 180)->default('Relato sem assunto');
            $table->text('message');
            $table->string('source', 80)->default('unknown')->index();
            $table->string('status', 20)->default('new')->index();
            $table->text('user_agent')->nullable();
            $table->json('metadata');
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_requests');
    }
};
