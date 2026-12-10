<?php

namespace App\Http\Controllers\Communications;

use App\Http\Requests\Communications\SaveTemplateRequest;
use App\Services\Communications\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TemplateController extends Controller
{
    public function store(SaveTemplateRequest $request, Store $store): JsonResponse
    {
        return $this->respond(fn (): array => [
            'template' => $store->saveTemplate($request->user(), $request->validated('template'), $request->ip()),
        ]);
    }

    public function destroy(Request $request, Store $store, string $id): JsonResponse
    {
        return $this->respond(function () use ($request, $store, $id): array {
            $store->deleteTemplate($request->user(), $id, $request->ip());

            return ['ok' => true];
        });
    }
}
