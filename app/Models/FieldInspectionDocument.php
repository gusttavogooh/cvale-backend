<?php

namespace App\Models;

class FieldInspectionDocument extends StoredFile
{
    // Reuses atomic private storage without entering the shareable file-manager registry.
    protected $table = 'field_inspection_documents';

    protected $dateFormat = 'Y-m-d H:i:s.u';
}
