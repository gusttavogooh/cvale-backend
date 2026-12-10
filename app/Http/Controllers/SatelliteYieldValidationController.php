<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SatelliteYieldValidation\SatelliteYieldValidation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SatelliteYieldValidationController extends Controller
{
    public function context(Request $request, SatelliteYieldValidation $validation): JsonResponse
    {
        $user = $this->user($request, $validation);
        $this->keys($request->all(), ['importedPlotId']);
        $input = $request->validate(['importedPlotId' => ['required', 'uuid']]);

        return $this->json($validation->context($user, strtolower($input['importedPlotId'])));
    }

    public function index(Request $request, SatelliteYieldValidation $validation): JsonResponse
    {
        $user = $this->user($request, $validation);
        $this->keys($request->all(), ['importedPlotId', 'page']);
        $input = $request->validate(['importedPlotId' => ['required', 'uuid'], 'page' => ['sometimes', 'integer', 'between:1,1000000']]);

        return $this->json($validation->listing($user, strtolower($input['importedPlotId']), (int) ($input['page'] ?? 1)));
    }

    public function store(Request $request, SatelliteYieldValidation $validation): JsonResponse
    {
        $user = $this->user($request, $validation);
        $this->keys($request->query(), []);
        $this->keys($request->all(), ['importedPlotId', 'requestId', 'contextVersion', 'evidence', 'limitationsAccepted']);
        $input = $request->validate([
            'importedPlotId' => ['required', 'uuid'], 'requestId' => ['required', 'uuid'],
            'contextVersion' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'evidence' => ['present', 'array', 'list', 'max:10'],
            'evidence.*' => ['required', 'array:kind,id,version'],
            'evidence.*.kind' => ['required', Rule::in(['field_inspection', 'climate_report'])],
            'evidence.*.id' => ['required', 'uuid'],
            'evidence.*.version' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'limitationsAccepted' => ['required', 'boolean'],
        ]);
        if ($input['limitationsAccepted'] !== true) {
            throw ValidationException::withMessages(['limitationsAccepted' => 'Confirme explicitamente que este preparo não é uma validação ou previsão.']);
        }
        $unique = array_map(fn (array $item): string => $item['kind'].':'.strtolower($item['id']), $input['evidence']);
        if (count($unique) !== count(array_unique($unique))) {
            throw ValidationException::withMessages(['evidence' => 'Não repita a mesma referência de evidência.']);
        }
        $input['evidence'] = array_map(fn (array $item): array => [...$item, 'id' => strtolower($item['id'])], $input['evidence']);
        $result = $validation->prepare($user, $input);

        return $this->json($result, $result['replayed'] ? 200 : 201);
    }

    public function show(Request $request, string $dossierId, SatelliteYieldValidation $validation): JsonResponse
    {
        $user = $this->user($request, $validation);
        $this->keys($request->all(), []);

        return $this->json($validation->detail($user, strtolower($dossierId)));
    }

    private function user(Request $request, SatelliteYieldValidation $validation): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $actor = $validation->actor($user);
        abort_unless($request->header('X-Expected-User-Id') === (string) $actor->getKey()
            && $request->header('X-Expected-Workspace-Id') === (string) ($actor->owner_id ?? $actor->getKey()), 409,
            'Confirme a identidade e o workspace atuais antes de preparar ou consultar o dossiê.');

        return $user;
    }

    private function keys(array $input, array $allowed): void
    {
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw ValidationException::withMessages(['request' => 'Este fluxo aceita somente contexto, aceite e referências privadas já salvas. Não aceita modelos, código, arquivos, URLs, metodologia presumida ou valores de produtividade.']);
        }
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
