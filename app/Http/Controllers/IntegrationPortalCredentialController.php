<?php

namespace App\Http\Controllers;

use App\Models\IntegrationCredential;
use App\Services\IntegrationPortal\Secrets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class IntegrationPortalCredentialController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $credentials = IntegrationCredential::query()->where('user_id', $request->user()->id)
            ->latest()->get()->map(fn (IntegrationCredential $credential): array => $this->serialize($credential));

        return response()->json(['credentials' => $credentials]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);
        $secret = Secrets::credential();
        $credential = IntegrationCredential::query()->create([
            'user_id' => $request->user()->id,
            'name' => $data['name'],
            'key_hash' => hash('sha256', $secret),
            'key_prefix' => Secrets::credentialPreview($secret),
            'last_four' => substr($secret, -4),
        ]);

        return response()->json(['credential' => $this->serialize($credential), 'secret' => $secret], 201);
    }

    public function rotate(Request $request, string $id): JsonResponse
    {
        $credential = $this->owned($request, $id);
        $secret = Secrets::credential();
        $credential->forceFill([
            'key_hash' => hash('sha256', $secret),
            'key_prefix' => Secrets::credentialPreview($secret),
            'last_four' => substr($secret, -4),
            'last_used_at' => null,
            'revoked_at' => null,
        ])->save();

        return response()->json(['credential' => $this->serialize($credential), 'secret' => $secret]);
    }

    public function destroy(Request $request, string $id): Response
    {
        $credential = $this->owned($request, $id);
        if (! $credential->revoked_at) {
            $credential->forceFill(['revoked_at' => now()])->save();
        }

        return response()->noContent();
    }

    private function owned(Request $request, string $id): IntegrationCredential
    {
        return IntegrationCredential::query()->where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function serialize(IntegrationCredential $credential): array
    {
        return [
            'id' => $credential->id,
            'name' => $credential->name,
            'prefix' => $credential->key_prefix,
            'lastFour' => $credential->last_four,
            'createdAt' => $credential->created_at?->toISOString(),
            'lastUsedAt' => $credential->last_used_at?->toISOString(),
            'revokedAt' => $credential->revoked_at?->toISOString(),
            'status' => $credential->revoked_at ? 'revoked' : 'active',
        ];
    }
}
