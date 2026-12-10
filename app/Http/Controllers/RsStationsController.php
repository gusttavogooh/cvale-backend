<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Proagro\AreaValidationException;
use App\Services\Proagro\RsStations;
use App\Services\Proagro\RsStationsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class RsStationsController extends Controller
{
    public function __invoke(Request $request, RsStations $stations): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && in_array($user->role, User::OPERATIONAL_ROLES, true), 403, 'Perfil sem acesso à operação Proagro.');
        $input = $request->json()->all();
        if (! $request->isJson() || $request->getQueryString() !== null || array_keys($input) !== ['areaId']
            || ! is_string($input['areaId']) || ! str_starts_with($input['areaId'], 'proagro-')
            || ! Str::isUuid(substr($input['areaId'], 8))) {
            return response()->json(['message' => 'Informe apenas uma gleba válida em JSON.'], 400)
                ->header('Cache-Control', 'private, no-store');
        }

        try {
            $data = $stations->nearest($user, strtolower(substr($input['areaId'], 8)));

            return response()->json($data)->header('Cache-Control', 'private, no-store');
        } catch (AreaValidationException|RsStationsException $error) {
            $status = $error instanceof AreaValidationException ? $error->status : 503;
            $response = response()->json(['message' => $error->getMessage()], $status)
                ->header('Cache-Control', 'private, no-store');
            if (in_array($status, [429, 503], true)) {
                $response->header('Retry-After', (string) $error->retryAfterSeconds);
            }

            return $response;
        }
    }
}
