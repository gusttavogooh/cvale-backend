<?php

namespace App\Http\Controllers;

use App\Services\Georef\FireAnalysis;
use App\Services\Georef\Firms;
use App\Services\Georef\MapData;
use App\Services\Proagro\AreaValidationException;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class GeorefMapController extends Controller
{
    public function index(Request $request, MapData $map, Firms $firms, FireAnalysis $analysis): JsonResponse
    {
        $data = $request->validate([
            'page' => ['required', Rule::in(['layers', 'firepage'])],
            'include' => ['sometimes', Rule::in(['all', 'vectors', 'fire', 'fire-alerts', 'fire-analysis'])],
            'detail' => ['sometimes', Rule::in(['full', 'properties', 'map', 'dashboard'])],
            'vectorId' => ['sometimes', 'string', $this->vectorId()],
            'operationId' => ['sometimes', 'uuid'],
            'importedOnly' => ['sometimes', Rule::in(['true', 'false', '1', '0'])],
            'fireAnalysis' => ['sometimes', Rule::in(['true', 'false', '1', '0'])],
            'fresh' => ['sometimes', Rule::in(['1'])],
            'offset' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'version' => ['sometimes', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $include = $data['include'] ?? 'all';
        $vectors = in_array($include, ['all', 'vectors'], true);
        if ($vectors && ($data['limit'] ?? 250) > 250) {
            throw ValidationException::withMessages(['limit' => 'Carregue até 250 áreas por página.']);
        }

        return $this->result(function () use ($request, $data, $include, $vectors, $map, $firms, $analysis): array {
            $output = $vectors ? $map->page($request->user(), $data) : [
                'vectors' => ['type' => 'FeatureCollection', 'features' => []],
                'points' => ['type' => 'FeatureCollection', 'features' => []],
                'talhoesLoadError' => null, 'pagination' => ['nextOffset' => null],
            ];
            $needsAnalysis = in_array($include, ['fire-alerts', 'fire-analysis'], true)
                || in_array($data['fireAnalysis'] ?? '', ['1', 'true'], true);
            if ($include === 'vectors' || ($include === 'all' && $data['page'] === 'layers' && ! $needsAnalysis)) {
                return $output;
            }
            $snapshot = $firms->snapshot($data['version'] ?? null);
            $offset = (int) ($data['offset'] ?? 0);
            $limit = (int) ($data['limit'] ?? 1000);
            $firePagination = ['nextOffset' => $offset + $limit < $snapshot['pointCount'] ? $offset + $limit : null];
            $output = [
                ...$output,
                'fireSummary' => $snapshot['summary'], 'fireStats' => $snapshot['stats'],
                'fireDataVersion' => $snapshot['version'], 'fireUpdatedAt' => $snapshot['updatedAt'],
                'fireSourceErrors' => $snapshot['sourceErrors'], 'fireSourceStatus' => $snapshot['sourceStatus'],
                'pagination' => $vectors ? $output['pagination'] : $firePagination,
                'firePagination' => $firePagination,
            ];
            if (! $needsAnalysis || $include === 'all') {
                $output['firePoints'] = ['type' => 'FeatureCollection', 'features' => $firms->page($snapshot, $offset, $limit)];
            }
            if ($needsAnalysis) {
                $output = [...$output, ...$analysis->forUser($request->user(), $snapshot, $offset, $limit)];
            }

            return $output;
        });
    }

    public function update(Request $request, MapData $map): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'string', $this->vectorId()],
            'name' => ['required', 'string', 'max:200'],
            'fieldType' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:10000'],
            'color' => ['required', 'regex:/\A#[0-9a-f]{6}\z/i'],
            'managementData' => ['sometimes', 'array', 'max:100'],
            'managementData.*' => ['nullable'],
            'managementData.avatarImage' => ['nullable', 'string', 'max:2100000', function (string $attribute, mixed $value, Closure $fail): void {
                if (! preg_match('~\Adata:image/(png|jpe?g|gif|webp|avif);base64,([A-Za-z0-9+/=\r\n]+)\z~', $value, $matches)) {
                    $fail('Use uma imagem PNG, JPEG, GIF, WebP ou AVIF em formato válido.');

                    return;
                }
                $bytes = base64_decode($matches[2], true);
                $size = $bytes === false || $bytes === '' ? false : @getimagesizefromstring($bytes);
                if ($bytes === false || strlen($bytes) > 1500000 || $size === false
                    || ! in_array($size['mime'], ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif'], true)) {
                    $fail('A imagem deve ser válida e possuir até 1,5 MB.');
                }
            }],
        ]);
        if (strlen(json_encode($data['managementData'] ?? [], JSON_THROW_ON_ERROR)) > 3 * 1024 * 1024) {
            throw ValidationException::withMessages(['managementData' => 'O cadastro da área excedeu o tamanho permitido.']);
        }

        return $this->result(fn (): array => $map->update($request->user(), $data));
    }

    public function connections(Request $request, FireAnalysis $analysis): JsonResponse
    {
        $data = $request->validate([
            'offset' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:1000'],
        ]);

        return $this->result(fn (): array => $analysis->saved(
            $request->user(), (int) ($data['offset'] ?? 0), (int) ($data['limit'] ?? 1000),
        ));
    }

    public function saveConnections(Request $request, Firms $firms, FireAnalysis $analysis): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'alertIds' => ['required', 'array', 'min:1', 'max:1000'],
            'alertIds.*' => ['required', 'string', 'max:200', 'distinct'],
        ]);

        return $this->result(fn (): array => $analysis->save(
            $request->user(), $firms->snapshot($data['version']), $data['alertIds'],
        ));
    }

    private function vectorId(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || ! Str::isUuid(str_starts_with($value, 'proagro-') ? substr($value, 8) : $value)) {
                $fail('O identificador da área é inválido.');
            }
        };
    }

    private function result(callable $fetch): JsonResponse
    {
        try {
            return response()->json($fetch())->header('Cache-Control', 'private, no-store');
        } catch (AreaValidationException $error) {
            return response()->json(['message' => $error->getMessage()], $error->status)
                ->header('Cache-Control', 'private, no-store')->header('Retry-After', (string) $error->retryAfterSeconds);
        }
    }
}
