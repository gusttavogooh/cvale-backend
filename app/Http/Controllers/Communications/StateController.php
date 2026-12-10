<?php

namespace App\Http\Controllers\Communications;

use App\Services\Communications\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StateController extends Controller
{
    public function __invoke(Request $request, Store $store): JsonResponse
    {
        return $this->respond(fn (): array => $store->state($request->user()));
    }
}
