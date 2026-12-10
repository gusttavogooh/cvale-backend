<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\RetentionPreview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class RetentionPreviewController extends Controller
{
    public function __invoke(Request $request, RetentionPreview $preview): JsonResponse
    {
        $viewer = $request->user();
        if (! $viewer instanceof User || $viewer->role !== 'superadmin' || ! $viewer->isAccountReady()) {
            return $this->json(['message' => 'A prévia é exclusiva do superadmin.'], 403);
        }
        $query = $this->query($request);
        if ($query === null
            || ! $this->integer($query['days'] ?? null, RetentionPreview::MAX_DAYS)
            || (array_key_exists('limit', $query) && ! $this->integer($query['limit'], RetentionPreview::MAX_LIMIT))) {
            return $this->json([
                'message' => 'Informe days inteiro de 1 a 3650 e, opcionalmente, limit inteiro de 1 a 1000, sem corpo ou outros parâmetros. O prazo é apenas uma simulação.',
                'code' => 'RETENTION_PREVIEW_INVALID_QUERY',
            ], 422);
        }
        try {
            $result = $preview->preview($viewer, (int) $query['days'], (int) ($query['limit'] ?? RetentionPreview::DEFAULT_LIMIT));
        } catch (Throwable) {
            return $this->json([
                'code' => 'RETENTION_PREVIEW_UNAVAILABLE',
                'message' => 'Prévia indisponível: falha de leitura ou limite de duração atingido. Nenhuma limpeza foi realizada; contagens não foram substituídas por zero.',
            ], 503);
        }

        return $this->json($result);
    }

    private function integer(mixed $value, int $maximum): bool
    {
        return is_string($value) && preg_match('/^[1-9]\d{0,3}$/D', $value) === 1 && (int) $value <= $maximum;
    }

    private function query(Request $request): ?array
    {
        $raw = $request->server('QUERY_STRING', '');
        if ($request->getContent() !== '' || ! is_string($raw) || strlen($raw) > 128) {
            return null;
        }
        $query = [];
        // Validate before TrimStrings can turn malformed input into a valid simulation term.
        foreach (explode('&', $raw) as $pair) {
            $parts = explode('=', $pair, 2);
            $key = urldecode($parts[0]);
            if (count($parts) !== 2 || ! in_array($key, ['days', 'limit'], true) || array_key_exists($key, $query)) {
                return null;
            }
            $query[$key] = urldecode($parts[1]);
        }

        return $query;
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store')->header('Vary', 'Cookie, X-Expected-User-Id');
    }
}
