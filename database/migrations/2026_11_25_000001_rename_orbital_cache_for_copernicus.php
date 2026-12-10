<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::rename('planet_insights_cache_entries', 'copernicus_insights_cache_entries');
    }

    public function down(): void
    {
        Schema::rename('copernicus_insights_cache_entries', 'planet_insights_cache_entries');
    }
};
