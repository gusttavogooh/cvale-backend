<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IntegrationApiLog extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public function credential(): BelongsTo
    {
        return $this->belongsTo(IntegrationCredential::class);
    }

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
