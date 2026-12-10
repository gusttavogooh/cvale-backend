<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Proagro\WeatherForecastException;
use App\Services\Weather\ClimateScans;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use JsonException;

class ClimateScanController extends Controller
{
    public function index(Request $request, ClimateScans $scans): JsonResponse
    {
        $input = $request->validate([
            'operationId' => ['sometimes', 'uuid'],
            'plotNumber' => ['sometimes', 'string', 'max:100'],
            'plotNumbers' => ['sometimes', 'string', 'max:60000'],
            'includeDetail' => ['sometimes', Rule::in(['true', 'false'])],
            'latestForOperation' => ['sometimes', Rule::in(['true', 'false'])],
            ...$this->paginationRules(),
        ]);
        $numbers = [];
        if (isset($input['plotNumbers'])) {
            try {
                $numbers = json_decode($input['plotNumbers'], true, 4, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                abort(422, 'Informe os números de gleba em uma lista JSON válida.');
            }
        } elseif (isset($input['plotNumber'])) {
            $numbers = [$input['plotNumber']];
        }
        $numbers = $this->numbers($numbers);
        $latest = ($input['latestForOperation'] ?? 'false') === 'true';
        abort_if(($latest && (! isset($input['operationId']) || $numbers !== []))
            || ($numbers !== [] && ! isset($input['operationId'])), 422, 'Informe uma operação compatível com a seleção.');

        return $this->run(fn (): array => $scans->lookup($this->user($request),
            isset($input['operationId']) ? strtolower($input['operationId']) : null,
            $numbers, $this->page($request), $request->query('includeDetail', 'true') === 'true', $latest));
    }

    public function store(Request $request, ClimateScans $scans): JsonResponse
    {
        $body = $request->json()->all();
        abort_unless($request->isJson() && $request->getQueryString() === null
            && array_diff(array_keys($body), ['operationId', 'plotNumbers', 'fromDate', 'toDate']) === [],
            422, 'Informe apenas a operação, glebas e período em JSON.');
        $input = $request->validate([
            'operationId' => ['sometimes', 'uuid'],
            'plotNumbers' => ['sometimes', 'array', 'list', 'max:'.ClimateScans::MAX_PLOTS],
            'plotNumbers.*' => ['required', 'string', 'max:100', 'distinct'],
            'fromDate' => ['required', 'string', 'size:10'],
            'toDate' => ['required', 'string', 'size:10'],
        ]);
        $numbers = $this->numbers($input['plotNumbers'] ?? []);

        return $this->run(fn (): array => $scans->create($this->user($request),
            isset($input['operationId']) ? strtolower($input['operationId']) : null, $numbers, $input['fromDate'], $input['toDate']));
    }

    public function show(Request $request, string $id, ClimateScans $scans): JsonResponse
    {
        $request->validate($this->paginationRules());

        return $this->run(fn (): array => $scans->detail($this->user($request), strtolower($id), $this->page($request)));
    }

    public function process(Request $request, string $id, ClimateScans $scans): JsonResponse
    {
        $this->emptyBody($request);

        return $this->run(fn (): array => $scans->process($this->user($request), strtolower($id)));
    }

    public function retry(Request $request, string $id, ClimateScans $scans): JsonResponse
    {
        $this->emptyBody($request);

        return $this->run(fn (): array => $scans->retry($this->user($request), strtolower($id)));
    }

    public function coverage(Request $request, string $id, ClimateScans $scans): JsonResponse
    {
        $input = $request->validate(['operationId' => ['required', 'uuid']]);

        return $this->run(fn (): array => $scans->coverage($this->user($request), strtolower($id), strtolower($input['operationId'])));
    }

    public function findings(Request $request, string $id, ClimateScans $scans): JsonResponse
    {
        $input = $request->validate([
            'operationId' => ['required', 'uuid'], 'plotId' => ['required', 'uuid'],
            'offset' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'updatedAt' => ['sometimes', 'string', 'max:40', 'date_format:Y-m-d\TH:i:s.u\Z'],
            'version' => ['sometimes', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        abort_if(($input['offset'] ?? 0) > 0 && (! isset($input['updatedAt']) || ! isset($input['version'])),
            422, 'Informe a versão da primeira página do histórico.');

        return $this->run(fn (): array => $scans->findings($this->user($request), strtolower($id),
            strtolower($input['operationId']), strtolower($input['plotId']), $this->page($request),
            $input['updatedAt'] ?? null, $input['version'] ?? null));
    }

    private function numbers(mixed $values): array
    {
        abort_unless(is_array($values) && array_is_list($values) && count($values) <= ClimateScans::MAX_PLOTS,
            422, 'Selecione até 500 números de gleba.');
        $numbers = [];
        foreach ($values as $value) {
            abort_unless(is_string($value) && trim($value) !== '' && strlen($value) <= 100
                && ! preg_match('/[\x00-\x1f\x7f]/', $value), 422, 'Um número de gleba é inválido.');
            $numbers[] = trim($value);
        }
        abort_unless(count(array_unique($numbers)) === count($numbers), 422, 'A seleção contém glebas repetidas.');
        sort($numbers, SORT_STRING);

        return $numbers;
    }

    private function paginationRules(): array
    {
        return [
            'offset' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'issueOffset' => ['sometimes', 'integer', 'min:0', 'max:500'],
            'issueLimit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'includeResults' => ['sometimes', Rule::in(['true', 'false'])],
        ];
    }

    private function page(Request $request): array
    {
        return [
            'offset' => (int) $request->query('offset', 0), 'limit' => (int) $request->query('limit', 20),
            'issueOffset' => (int) $request->query('issueOffset', 0), 'issueLimit' => (int) $request->query('issueLimit', 20),
            'includeResults' => $request->query('includeResults', 'true') === 'true',
        ];
    }

    private function emptyBody(Request $request): void
    {
        abort_unless($request->getQueryString() === null && in_array(trim($request->getContent()), ['', '{}', '[]', 'null'], true),
            422, 'Esta ação não recebe parâmetros.');
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && in_array($user->role, User::OPERATIONAL_ROLES, true), 403, 'Perfil sem acesso ao histórico da carteira.');

        return $user;
    }

    private function run(callable $action): JsonResponse
    {
        try {
            return response()->json($action())->header('Cache-Control', 'private, no-store');
        } catch (WeatherForecastException $error) {
            return response()->json(['message' => $error->getMessage()], $error->status)
                ->header('Cache-Control', 'private, no-store')->header('Retry-After', (string) $error->retryAfterSeconds);
        }
    }
}
