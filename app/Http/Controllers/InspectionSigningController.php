<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Inspections\FieldInspections;
use App\Services\InspectionSigning\InspectionSigningInput;
use App\Services\InspectionSigning\InspectionSigningPreparations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InspectionSigningController extends Controller
{
    public function show(Request $request, string $inspectionId, string $documentId, FieldInspections $inspections, InspectionSigningPreparations $preparations, InspectionSigningInput $input): JsonResponse
    {
        $user = $this->user($request, $inspections);
        $input->keys($request->all(), []);

        return $this->json($preparations->show($user, strtolower($inspectionId), strtolower($documentId)));
    }

    public function store(Request $request, string $inspectionId, string $documentId, FieldInspections $inspections, InspectionSigningPreparations $preparations, InspectionSigningInput $input): JsonResponse
    {
        $user = $this->user($request, $inspections);
        $input->keys($request->query(), []);
        $result = $preparations->save($user, strtolower($inspectionId), strtolower($documentId), $request->all());

        return $this->json($result, $result['replayed'] ? 200 : 201);
    }

    public function update(Request $request, string $inspectionId, string $documentId, string $preparationId, FieldInspections $inspections, InspectionSigningPreparations $preparations, InspectionSigningInput $input): JsonResponse
    {
        $user = $this->user($request, $inspections);
        $input->keys($request->query(), []);

        return $this->json($preparations->save($user, strtolower($inspectionId), strtolower($documentId), $request->all(), strtolower($preparationId)));
    }

    private function user(Request $request, FieldInspections $inspections): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $actor = $inspections->actor($user);
        abort_unless($request->header('X-Expected-User-Id') === (string) $actor->getKey()
            && $request->header('X-Expected-Workspace-Id') === (string) ($actor->owner_id ?? $actor->getKey()), 409,
            'A identidade ou o workspace esperado não foi confirmado. Atualize a sessão antes de preparar a solicitação.');

        return $user;
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
