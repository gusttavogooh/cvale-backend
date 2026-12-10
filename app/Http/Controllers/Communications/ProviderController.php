<?php

namespace App\Http\Controllers\Communications;

use App\Services\Communications\Brevo;
use App\Services\Communications\CommunicationException;
use Illuminate\Http\JsonResponse;

class ProviderController extends Controller
{
    public function index(Brevo $brevo): JsonResponse
    {
        return $this->respond($brevo->providers(...));
    }

    public function update(): JsonResponse
    {
        return $this->respond(fn () => throw new CommunicationException(
            'A configuração do provedor é somente leitura nesta API. Altere-a no ambiente do backend e no painel do Brevo.',
            405,
        ))->header('Allow', 'GET');
    }
}
