<?php

namespace App\Http\Controllers\Communications;

use App\Services\Communications\CommunicationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Throwable;

abstract class Controller extends \App\Http\Controllers\Controller
{
    protected function respond(callable $operation): JsonResponse
    {
        try {
            $data = $operation();
            $status = 200;
        } catch (CommunicationException $error) {
            $data = ['message' => $error->getMessage(), ...$error->details];
            $status = $error->status;
        } catch (Throwable $error) {
            Log::error('Falha no módulo de comunicações.', ['exception_type' => $error::class]);
            $data = ['message' => 'Não foi possível concluir a operação. Verifique o histórico antes de reenviar.'];
            $status = 503;
        }

        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
