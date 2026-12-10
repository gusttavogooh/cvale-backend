<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\CarbonMrv\CarbonMrvDossiers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CarbonMrvController extends Controller
{
    public function context(Request $request, CarbonMrvDossiers $dossiers): JsonResponse
    {
        $user = $this->user($request, $dossiers);

        return $this->json($dossiers->context($user, $this->plot($request)));
    }

    public function index(Request $request, CarbonMrvDossiers $dossiers): JsonResponse
    {
        $user = $this->user($request, $dossiers);

        return $this->json($dossiers->listing($user, $this->plot($request)));
    }

    public function store(Request $request, CarbonMrvDossiers $dossiers): JsonResponse
    {
        $user = $this->user($request, $dossiers);
        abort_unless($request->isJson() && $request->getQueryString() === null, 422, 'Envie somente a preparação no corpo JSON, sem parâmetros de consulta.');
        $result = $dossiers->prepare($user, $request->json()->all());

        return $this->json($result, $result['replayed'] ? 200 : 201);
    }

    public function show(Request $request, string $dossierId, CarbonMrvDossiers $dossiers): JsonResponse
    {
        $user = $this->user($request, $dossiers);
        $this->keys($request->all(), []);

        return $this->json($dossiers->detail($user, strtolower($dossierId)));
    }

    private function user(Request $request, CarbonMrvDossiers $dossiers): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $actor = $dossiers->actor($user);
        $workspace = $request->header('X-Expected-Workspace-Id');
        abort_unless($workspace === null || $workspace === (string) ($actor->owner_id ?? $actor->getKey()), 409, 'O workspace mudou. Atualize a sessão antes de preparar ou consultar dossiês.');

        return $user;
    }

    private function plot(Request $request): string
    {
        $this->keys($request->all(), ['importedPlotId']);
        $data = $request->validate(['importedPlotId' => ['required', 'uuid']]);

        return strtolower($data['importedPlotId']);
    }

    private function keys(array $input, array $allowed): void
    {
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw ValidationException::withMessages(['request' => 'A consulta aceita somente a seleção autorizada do dossiê preparatório.']);
        }
    }

    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)->header('Cache-Control', 'private, no-store');
    }
}
