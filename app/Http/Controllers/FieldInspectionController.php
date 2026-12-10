<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Inspections\FieldInspectionInput;
use App\Services\Inspections\FieldInspectionPdf;
use App\Services\Inspections\FieldInspections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class FieldInspectionController extends Controller
{
    public function context(Request $request, FieldInspections $inspections): JsonResponse
    {
        $user = $this->user($request, $inspections);
        $data = $this->selection($request);

        return $this->json($inspections->context($user, strtolower($data['operationId']), strtolower($data['plotId'])));
    }

    public function index(Request $request, FieldInspections $inspections): JsonResponse
    {
        $user = $this->user($request, $inspections);
        $data = $this->selection($request, true);

        return $this->json($inspections->listing(
            $user, strtolower($data['operationId']), strtolower($data['plotId']), (int) ($data['page'] ?? 1), (int) ($data['pageSize'] ?? 20),
        ));
    }

    public function store(Request $request, FieldInspections $inspections, FieldInspectionInput $input): JsonResponse
    {
        $user = $this->user($request, $inspections);
        $this->keys($request->query(), []);
        $this->keys($request->all(), ['operationId', 'plotId', 'requestId', 'contextVersion', ...$input->fields()]);
        $transport = $request->validate([
            'operationId' => ['required', 'uuid'], 'plotId' => ['required', 'uuid'], 'requestId' => ['required', 'uuid'],
            'contextVersion' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/iD'],
        ]);
        $result = $inspections->create($user, $transport + $input->declaration($request->all()));

        return $this->json($result, $result['replayed'] ? 200 : 201);
    }

    public function show(Request $request, string $inspectionId, FieldInspections $inspections): JsonResponse
    {
        $user = $this->user($request, $inspections);
        $this->keys($request->all(), []);

        return $this->json($inspections->detail($user, strtolower($inspectionId)));
    }

    public function pdf(Request $request, string $inspectionId, FieldInspections $inspections, FieldInspectionPdf $pdf): JsonResponse
    {
        $user = $this->user($request, $inspections);
        $this->keys($request->all(), []);

        return $this->json($pdf->archive($user, strtolower($inspectionId)));
    }

    public function download(Request $request, string $inspectionId, FieldInspections $inspections, FieldInspectionPdf $pdf): Response
    {
        $user = $this->user($request, $inspections);
        $this->keys($request->all(), []);

        return $pdf->download($user, strtolower($inspectionId));
    }

    private function user(Request $request, FieldInspections $inspections): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $actor = $inspections->actor($user);
        $workspace = $request->header('X-Expected-Workspace-Id');
        abort_unless($workspace === null || $workspace === (string) ($actor->owner_id ?? $actor->getKey()), 409,
            'O workspace da sessão mudou. Atualize a página antes de continuar.');

        return $user;
    }

    private function selection(Request $request, bool $paginated = false): array
    {
        $this->keys($request->all(), $paginated ? ['operationId', 'plotId', 'page', 'pageSize'] : ['operationId', 'plotId']);
        $rules = ['operationId' => ['required', 'uuid'], 'plotId' => ['required', 'uuid']];
        if ($paginated) {
            $rules += ['page' => ['sometimes', 'integer', 'between:1,1000000'], 'pageSize' => ['sometimes', 'integer', 'between:1,50']];
        }

        return $request->validate($rules);
    }

    private function keys(array $input, array $allowed): void
    {
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw ValidationException::withMessages(['request' => 'A solicitação contém campos não permitidos. Este fluxo aceita somente informações declaradas de vistoria, não assinatura, ART, aprovação, dano ou produtividade.']);
        }
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
