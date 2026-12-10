<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class IntegrationWorkflow extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'canvas' => 'array',
            'last_run_at' => 'datetime',
        ];
    }

    public function webhook(): BelongsTo
    {
        return $this->belongsTo(IntegrationWebhook::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(IntegrationWorkflowRun::class, 'workflow_id');
    }

    public function latestRun(): HasOne
    {
        return $this->hasOne(IntegrationWorkflowRun::class, 'workflow_id')->latestOfMany('started_at');
    }
}
