<?php

namespace App\Http\Controllers;

use App\Services\Weather\OpenWeather;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WeatherController extends Controller
{
    public function __invoke(Request $request, OpenWeather $weather): JsonResponse
    {
        $input = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lon' => ['required', 'numeric', 'between:-180,180'],
            'type' => ['sometimes', 'string', 'in:onecall,overview,geocode'],
            'units' => ['sometimes', 'string', 'in:metric,standard,imperial'],
            'lang' => ['sometimes', 'string', 'regex:/\A[a-z]{2}(?:_[a-z]{2})?\z/'],
        ]);
        $result = $weather->get($input);

        return response()->json($result['data'])->withHeaders([
            'Cache-Control' => 'private, no-store',
            'X-Weather-Cache' => $result['cache'],
            'X-Weather-Cache-Ttl-Ms' => (string) $result['remainingMs'],
        ]);
    }
}
