<?php

namespace App\Services;

use App\Models\StoredFile;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Throwable;

class StoredFileStorage
{
    public function persist(StoredFile $file, UploadedFile|string $content, ?Closure $afterSave = null): StoredFile
    {
        if ($file->getKey() === null) {
            $file->forceFill(['id' => (string) Str::uuid()]);
        }
        $path = 'user-files/'.$file->getKey();
        if ($file->exists || Storage::disk('local')->exists($path)) {
            throw new LogicException('O armazenamento exige um arquivo novo.');
        }
        try {
            $stored = $content instanceof UploadedFile
                ? $content->storeAs('user-files', $file->getKey(), 'local')
                : Storage::disk('local')->put($path, $content);
            if ($stored === false) {
                throw new RuntimeException('Não foi possível salvar o arquivo no armazenamento.');
            }
            $file->storage_path = $path;
            DB::transaction(function () use ($file, $afterSave): void {
                if (! $file->save()) {
                    throw new RuntimeException('O banco não confirmou a gravação do arquivo.');
                }
                if ($afterSave !== null) {
                    $afterSave($file);
                }
            });

            return $file;
        } catch (Throwable $error) {
            if (! Storage::disk('local')->delete($path)) {
                report(new RuntimeException('Não foi possível limpar o arquivo após uma falha de gravação.'));
            }
            throw $error;
        }
    }
}
