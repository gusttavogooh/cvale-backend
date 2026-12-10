<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['capture_key', 'input_hash', 'latitude', 'longitude', 'accuracy_meters', 'detections', 'analysis'])]
class FirePhotoReport extends Model
{
    use HasUuids;

    protected function casts(): array
    {
        return [
            'user_id' => 'integer', 'latitude' => 'float', 'longitude' => 'float',
            'accuracy_meters' => 'float', 'detections' => 'array', 'analysis' => 'array',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(StoredFile::class, 'stored_file_id');
    }
}
