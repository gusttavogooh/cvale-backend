<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Proagro\SicarMap;
use App\Services\Proagro\SicarProviderException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SicarMapController extends Controller
{
    public function __invoke(Request $request, SicarMap $sicar): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && in_array($user->role, User::OPERATIONAL_ROLES, true), 403, 'Perfil sem acesso ao mapa operacional.');
        $selection = $this->selection($request);
        if ($selection === null) {
            return $this->response(['message' => 'Informe um bbox válido do Brasil com área de até 40 graus quadrados e limite entre 1 e 300. Aproxime o mapa.'], 400);
        }
        [$bounds, $limit] = $selection;
        try {
            $result = $sicar->viewport($bounds, $limit);
        } catch (SicarProviderException $error) {
            return $this->response(['message' => $error->getMessage()], 503)
                ->header('Retry-After', (string) $error->retryAfterSeconds);
        }

        return $this->response([...$result, 'viewerId' => (string) $user->getKey()]);
    }

    private function selection(Request $request): ?array
    {
        if ($request->getContent() !== '') {
            return null;
        }
        $keys = [];
        foreach (explode('&', (string) $request->server('QUERY_STRING', '')) as $part) {
            if ($part === '') {
                continue;
            }
            $encoded = explode('=', $part, 2)[0];
            if (preg_match('/%(?![0-9a-f]{2})/i', $encoded)) {
                return null;
            }
            $key = urldecode($encoded);
            if (! in_array($key, ['bbox', 'limit'], true) || isset($keys[$key])) {
                return null;
            }
            $keys[$key] = true;
        }
        $raw = $request->query('bbox');
        $limit = $request->query('limit', '300');
        if (! is_string($raw) || strlen($raw) > 160 || ! is_string($limit)
            || ! preg_match('/\A[1-9][0-9]{0,2}\z/', $limit) || (int) $limit > SicarMap::FEATURE_LIMIT) {
            return null;
        }
        $parts = explode(',', $raw);
        if (count($parts) !== 4) {
            return null;
        }
        foreach ($parts as $part) {
            if (! preg_match('/\A-?(?:[0-9]+(?:\.[0-9]+)?)(?:[eE][+-]?[0-9]+)?\z/', $part) || ! is_finite((float) $part)) {
                return null;
            }
        }
        $bounds = array_map('floatval', $parts);
        [$west, $south, $east, $north] = $bounds;
        if ($west < -74.5 || $east > -33.5 || $south < -34.5 || $north > 6
            || $west >= $east || $south >= $north || ($east - $west) * ($north - $south) > SicarMap::MAX_BBOX_AREA) {
            return null;
        }

        return [$bounds, (int) $limit];
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
