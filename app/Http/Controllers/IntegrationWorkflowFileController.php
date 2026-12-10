<?php

namespace App\Http\Controllers;

use App\Services\IntegrationPortal\WorkflowFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

class IntegrationWorkflowFileController extends Controller
{
    public function store(Request $request, FileManagerController $manager): JsonResponse
    {
        $request->validate([
            'file' => ['required'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);
        $request->replace(['action' => 'upload', 'name' => $request->input('name')]);
        $request->query->replace();
        $file = $manager->store($request)->getData(true)['file'];

        return response()->json(['file' => [
            'id' => $file['id'],
            'name' => $file['name'],
            'mime' => $file['mime'],
            'size' => $file['size'],
        ]], 201)->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $id, WorkflowFiles $files): BinaryFileResponse
    {
        $file = $files->find($request->user(), $id);
        $response = response()->file($files->path($file), [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
        $fallback = preg_replace('/[^\x20-\x7E]|[%\/\\\\]/', '_', Str::ascii($file->name)) ?: 'arquivo';
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $file->name, $fallback);

        return $response;
    }
}
