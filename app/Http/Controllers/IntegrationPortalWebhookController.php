<?php

namespace App\Http\Controllers;

use App\Models\IntegrationWebhook;
use App\Services\IntegrationPortal\Secrets;
use App\Services\IntegrationPortal\WebhookDelivery;
use App\Services\IntegrationPortal\WebhookUrlValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class IntegrationPortalWebhookController extends Controller
{
    private const EVENTS = ['sandbox.status.checked'];

    public function index(Request $request): JsonResponse
    {
        $webhooks = IntegrationWebhook::query()->where('user_id', $request->user()->id)
            ->latest()->get()->map(fn (IntegrationWebhook $webhook): array => $this->serialize($webhook));

        return response()->json(['webhooks' => $webhooks]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatePayload($request);
        $secret = Secrets::webhook();
        $webhook = IntegrationWebhook::query()->create([
            ...$data,
            'user_id' => $request->user()->id,
            'secret' => $secret,
            'secret_prefix' => substr($secret, 0, 12),
            'secret_last_four' => substr($secret, -4),
        ]);

        return response()->json(['webhook' => $this->serialize($webhook), 'secret' => $secret], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $webhook = $this->owned($request, $id);
        $data = $this->validatePayload($request, true);
        $webhook->fill($data)->save();

        return response()->json(['webhook' => $this->serialize($webhook)]);
    }

    public function rotateSecret(Request $request, string $id): JsonResponse
    {
        $webhook = $this->owned($request, $id);
        $secret = Secrets::webhook();
        $webhook->forceFill([
            'secret' => $secret,
            'secret_prefix' => substr($secret, 0, 12),
            'secret_last_four' => substr($secret, -4),
            'last_test_status' => null,
            'last_test_http_status' => null,
            'last_test_duration_ms' => null,
            'last_tested_at' => null,
            'last_test_error' => null,
        ])->save();

        return response()->json(['webhook' => $this->serialize($webhook), 'secret' => $secret]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $webhook = $this->owned($request, $id);
        $payload = $this->serialize($webhook);
        $webhook->delete();

        return response()->json(['webhook' => $payload]);
    }

    public function test(Request $request, string $id, WebhookDelivery $delivery): JsonResponse
    {
        $webhook = $this->owned($request, $id);
        if (! $webhook->active) {
            return response()->json(['message' => 'Ative o webhook antes de testar a entrega.'], 409);
        }

        $result = $delivery->test($webhook);
        $webhook->forceFill([
            'last_test_status' => $result['status'],
            'last_test_http_status' => $result['httpStatus'],
            'last_test_duration_ms' => $result['durationMs'],
            'last_tested_at' => $result['testedAt'],
            'last_test_error' => $result['error'],
        ])->save();

        return response()->json(['delivery' => $result], $result['status'] === 'delivered' ? 200 : 502);
    }

    private function validatePayload(Request $request, bool $partial = false): array
    {
        $prefix = $partial ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => [$prefix, 'string', 'max:100'],
            'url' => [$prefix, 'string', 'max:2048'],
            'events' => [$prefix, 'array', 'min:1'],
            'events.*' => ['string', 'distinct', 'in:'.implode(',', self::EVENTS)],
            'active' => [$prefix, 'boolean'],
        ]);
        if (isset($data['url']) && ! WebhookUrlValidator::isAllowed($data['url'])) {
            throw ValidationException::withMessages([
                'url' => 'Use HTTPS com host público; localhost e endereços privados ou reservados são proibidos.',
            ]);
        }

        return $data;
    }

    private function owned(Request $request, string $id): IntegrationWebhook
    {
        return IntegrationWebhook::query()->where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function serialize(IntegrationWebhook $webhook): array
    {
        return [
            'id' => $webhook->id,
            'name' => $webhook->name,
            'url' => $webhook->url,
            'events' => $webhook->events,
            'active' => $webhook->active,
            'secretPrefix' => $webhook->secret_prefix,
            'secretLastFour' => $webhook->secret_last_four,
            'createdAt' => $webhook->created_at?->toISOString(),
            'updatedAt' => $webhook->updated_at?->toISOString(),
            'lastTestedAt' => $webhook->last_tested_at?->toISOString(),
            'lastTestStatus' => $webhook->last_test_status,
            'lastTestHttpStatus' => $webhook->last_test_http_status,
            'lastTestDurationMs' => $webhook->last_test_duration_ms,
            'lastTestError' => $webhook->last_test_error,
        ];
    }
}
