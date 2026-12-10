<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Proagro\AreaValidationException;
use App\Services\Weather\CurrentWeather;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OfficialWeatherController extends Controller
{
    public function __invoke(Request $request, CurrentWeather $weather): JsonResponse
    {
        abort_unless($request->isJson() && $request->getQueryString() === null
            && array_keys($request->json()->all()) === ['areaId'], 422, 'Informe apenas o identificador da área em JSON.');
        $input = $request->validate([
            'areaId' => ['required', 'string', 'max:100', 'regex:/\A(?:proagro-)?[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/'],
        ]);
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        try {
            $result = $weather->current($user, strtolower($input['areaId']));
        } catch (AreaValidationException $error) {
            return response()->json(['message' => $error->getMessage()], $error->status)
                ->header('Cache-Control', 'private, no-store');
        }
        $response = response()->json($result, $result['status'] === 'unavailable' ? 503 : 200)
            ->header('Cache-Control', 'private, no-store');
        if ($result['status'] === 'unavailable') {
            $response->header('Retry-After', '30');
        }

        return $response;
    }
}
