<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IntegrationSandboxStatusController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json([
            'environment' => 'sandbox',
            'status' => 'operational',
            'authenticated' => true,
            'userId' => (string) $request->user()->id,
            'timestamp' => now()->toISOString(),
        ]);
    }
}
