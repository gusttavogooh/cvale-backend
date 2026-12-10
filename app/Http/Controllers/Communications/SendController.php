<?php

namespace App\Http\Controllers\Communications;

use App\Http\Requests\Communications\SendRequest;
use App\Services\Communications\Delivery;
use Illuminate\Http\JsonResponse;

class SendController extends Controller
{
    public function __invoke(SendRequest $request, Delivery $delivery): JsonResponse
    {
        return $this->respond(fn (): array => $delivery->send($request->user(), $request->validated()));
    }
}
