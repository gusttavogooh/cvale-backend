<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FieldInspection extends Model
{
    use HasUuids;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'workspace_id' => 'integer',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(FieldInspectionDocument::class, 'document_id')->withTrashed();
    }
}
