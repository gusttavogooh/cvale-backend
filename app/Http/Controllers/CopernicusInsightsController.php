<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Satellite\CopernicusClient;
use App\Services\Satellite\CopernicusInsights;
use App\Services\Satellite\CopernicusLayers;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CopernicusInsightsController extends Controller
{
    public function __invoke(Request $request, CopernicusInsights $insights, CopernicusClient $client, CopernicusLayers $layers): JsonResponse|Response
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isAccountReady()
            && in_array($user->role, User::OPERATIONAL_ROLES, true), 403, 'Perfil sem acesso orbital.');
        $action = $request->validate(['action' => ['required', Rule::in(['configuration', 'index-legend', 'search-scenes', 'tile-proxy', 'pixel-inspect'])]])['action'];
        $rules = match ($action) {
            'configuration' => [],
            'index-legend' => ['itemType' => ['required', Rule::in(array_keys(CopernicusLayers::PRODUCTS))], 'layerId' => ['required', 'string', 'max:80']],
            'search-scenes' => [
                'areaId' => ['required', 'string', 'max:100'], 'itemType' => ['required', Rule::in(array_keys(CopernicusLayers::PRODUCTS))],
                'fromDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:2014-01-01', 'before_or_equal:today'],
                'toDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:fromDate', 'before_or_equal:today'],
            ],
            'tile-proxy' => [
                'queryId' => ['required', 'uuid'], 'sceneId' => ['required', 'string', 'max:256'], 'layerId' => ['required', 'string', 'max:80'],
                'z' => ['required', 'integer', 'between:7,22'], 'x' => ['required', 'integer', 'min:0'], 'y' => ['required', 'integer', 'min:0'],
                'cacheOnly' => ['sometimes', 'boolean'],
            ],
            'pixel-inspect' => [
                'queryId' => ['required', 'uuid'], 'sceneId' => ['required', 'string', 'max:256'], 'layerId' => ['required', 'string', 'max:80'],
                'lat' => ['required', 'numeric', 'between:-85.0511287798066,85.0511287798066'], 'lon' => ['required', 'numeric', 'between:-180,180'],
            ],
        };
        $unexpected = array_diff(array_keys($request->query()), ['action', ...array_keys($rules)]);
        if ($unexpected !== []) {
            throw ValidationException::withMessages(['parameters' => 'Envie somente os parâmetros documentados. Geometria, datas de cena e programas são definidos pelo servidor.']);
        }
        $input = $request->validate($rules);
        if ($action === 'configuration') {
            $configuration = $client->configuration();

            return $this->json([
                ...$configuration, 'canQuery' => $configuration['canQuery'],
                'message' => $configuration['message'],
                'products' => array_map(fn (string $product): array => [
                    'id' => $product, ...$layers->metadata($product), 'layers' => $layers->definitions($product),
                ], array_keys(CopernicusLayers::PRODUCTS)),
            ]);
        }
        if ($action === 'index-legend') {
            return $this->json($layers->legend($input['itemType'], $input['layerId']));
        }
        if ($action === 'search-scenes') {
            if (CarbonImmutable::parse($input['fromDate'])->diffInDays(CarbonImmutable::parse($input['toDate'])) > 3660) {
                throw ValidationException::withMessages(['fromDate' => 'Use um intervalo de até 3.660 dias entre as datas da busca orbital.']);
            }

            return $this->json($insights->search($user, $input));
        }
        if ($action === 'pixel-inspect') {
            return $this->json($insights->pixel($user, $input));
        }
        $tile = $insights->tile($user, $input);

        return response($tile['bytes'])->header('Content-Type', 'image/png')->header('Cache-Control', 'private, no-store')
            ->header('X-Content-Type-Options', 'nosniff')->header('X-Copernicus-Cache', $tile['cache'])
            ->header('X-Copernicus-Outcome', $tile['outcome']);
    }

    private function json(array $payload): JsonResponse
    {
        return response()->json($payload)->header('Cache-Control', 'private, no-store');
    }
}
