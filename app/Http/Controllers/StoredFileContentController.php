<?php

namespace App\Http\Controllers;

use App\Models\StoredFile;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

class StoredFileContentController extends Controller
{
    public function __invoke(Request $request, string $id): BinaryFileResponse
    {
        $viewer = User::find($request->query('viewer'));
        abort_unless($viewer && $viewer->isAccountReady(), 404);
        $file = StoredFile::query()->accessibleTo($viewer)->where('type', '!=', 'folder')->findOrFail($id);
        if ($file->source === StoredFile::PRIVATE_FIRE_PHOTO_SOURCE) {
            $actor = $request->user('sanctum');
            abort_unless($actor instanceof User && $actor->getKey() === $viewer->getKey(), 404);
            if ($actor->role === 'superadmin' && $file->user_id !== $actor->getKey()) {
                Log::info('fire-photo.audit-content', ['actor_id' => $actor->getKey(), 'file_id' => $file->getKey()]);
            }
        }
        abort_unless($file->storage_path && Storage::disk('local')->exists($file->storage_path), 404);

        $inlineTypes = [
            'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif',
            'video/mp4', 'video/webm', 'video/ogg', 'audio/mpeg', 'audio/ogg', 'audio/wav',
            'application/pdf', 'text/plain',
        ];
        $mime = $file->mime ?: 'application/octet-stream';
        $disposition = in_array($mime, $inlineTypes, true)
            ? ResponseHeaderBag::DISPOSITION_INLINE
            : ResponseHeaderBag::DISPOSITION_ATTACHMENT;
        $fallback = preg_replace('/[^\x20-\x7E]|[%\/\\\\]/', '_', Str::ascii($file->name)) ?: 'arquivo';
        $response = response()->file(Storage::disk('local')->path($file->storage_path), [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
        $response->setPrivate();
        $response->setContentDisposition($disposition, $file->name, $fallback);

        return $response;
    }
}
