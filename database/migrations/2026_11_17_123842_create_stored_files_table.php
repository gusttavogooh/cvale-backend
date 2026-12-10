<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stored_files', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('folder')->nullable()->constrained('stored_files')->nullOnDelete();
            $table->string('name');
            $table->string('type', 32)->default('file');
            $table->unsignedBigInteger('size')->default(0);
            $table->string('mime')->nullable();
            $table->string('storage_path')->nullable();
            $table->json('tags');
            $table->boolean('is_favorited')->default(false);
            $table->uuid('property_id')->nullable();
            $table->string('source', 32)->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['folder', 'type', 'deleted_at']);
        });

        Schema::create('stored_file_shares', function (Blueprint $table): void {
            $table->foreignUuid('file_id')->constrained('stored_files')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('permission', 8);
            $table->timestamps();
            $table->primary(['file_id', 'user_id']);
        });

        Schema::create('stored_file_views', function (Blueprint $table): void {
            $table->foreignUuid('file_id')->constrained('stored_files')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('viewed_at');
            $table->primary(['file_id', 'user_id']);
        });

        Schema::create('stored_file_share_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('file_id')->constrained('stored_files')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('sender_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('sender_name');
            $table->string('file_name');
            $table->string('permission', 8);
            $table->timestamp('created_at');
            $table->index(['recipient_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stored_file_share_notifications');
        Schema::dropIfExists('stored_file_views');
        Schema::dropIfExists('stored_file_shares');
        Schema::dropIfExists('stored_files');
    }
};
