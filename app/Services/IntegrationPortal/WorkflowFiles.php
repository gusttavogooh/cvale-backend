<?php

namespace App\Services\IntegrationPortal;

use App\Models\StoredFile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class WorkflowFiles
{
    public function find(User $user, string $id): StoredFile
    {
        $file = StoredFile::query()->accessibleTo($user)->where('type', '!=', 'folder')->find($id);
        abort_unless($file, 404, 'Arquivo não encontrado.');

        return $file;
    }

    public function path(StoredFile $file): string
    {
        $disk = Storage::disk('local');
        abort_unless($file->storage_path && $disk->exists($file->storage_path), 404, 'Conteúdo do arquivo indisponível.');

        return $disk->path($file->storage_path);
    }

    public function asUpload(User $user, string $id): UploadedFile
    {
        $file = $this->find($user, $id);

        return new UploadedFile($this->path($file), $file->name, $file->mime, test: true);
    }
}
