<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Satellite\CopernicusLayers;
use App\Services\Satellite\ProductivityAnalysis;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductivityAnalysisController extends Controller
{
    public function __invoke(Request $request, ProductivityAnalysis $analysis): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isAccountReady() && in_array($user->role, User::OPERATIONAL_ROLES, true),
            403, 'Perfil sem acesso à comparação operacional de imagens.');
        $unexpected = array_diff(array_keys($request->all()), [
            'fieldId', 'crop', 'seasonId', 'plantingDate', 'expectedHarvestDate', 'left', 'right',
        ]);
        if ($unexpected !== []) {
            throw ValidationException::withMessages(['parameters' => 'Envie somente a gleba e as duas observações com recibos privados. Geometria, URLs e programas não são aceitos.']);
        }
        $rules = [
            'fieldId' => ['required', 'string', 'max:100'], 'crop' => ['sometimes', Rule::in(['soybean'])],
            'seasonId' => ['sometimes', 'string', 'max:80'], 'plantingDate' => ['sometimes', 'date_format:Y-m-d'],
            'expectedHarvestDate' => ['sometimes', 'date_format:Y-m-d'],
        ];
        foreach (['left', 'right'] as $side) {
            $rules[$side] = ['required', 'array:queryId,satelliteId,layer,layerId,acquisitionDate,quality,imageId'];
            $rules[$side.'.queryId'] = ['required', 'uuid'];
            $rules[$side.'.satelliteId'] = ['required', Rule::in(CopernicusLayers::NDVI_COMPARISON_PRODUCTS)];
            $rules[$side.'.layer'] = ['required', Rule::in(['NDVI'])];
            $rules[$side.'.layerId'] = ['required', 'string', 'max:80'];
            $rules[$side.'.acquisitionDate'] = ['required', 'date_format:Y-m-d', 'after_or_equal:2015-01-01', 'before_or_equal:today'];
            $rules[$side.'.quality'] = ['required', Rule::in(['excellent'])];
            $rules[$side.'.imageId'] = ['required', 'string', 'max:256'];
        }

        $result = $analysis->analyze($user, $request->validate($rules));
        $processing = ($result['status'] ?? null) === 'processing';
        $response = response()->json($result, $processing ? 202 : 200)->header('Cache-Control', 'private, no-store');
        if ($processing) {
            $response->header('Retry-After', '1');
        }

        return $response;
    }
}
