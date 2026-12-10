<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CarbonMrvDossier extends Model
{
    use HasUuids;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'workspace_id' => 'integer',
            'revision' => 'integer',
        ];
    }

    public function evidenceReferences(): HasMany
    {
        return $this->hasMany(CarbonMrvEvidenceRef::class, 'dossier_id');
    }
}
