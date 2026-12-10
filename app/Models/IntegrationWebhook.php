<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class IntegrationWebhook extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return [
            'events' => 'array',
            'active' => 'boolean',
            'secret' => 'encrypted',
            'last_tested_at' => 'datetime',
        ];
    }
}
