<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Proagro\Portfolio;
use App\Services\Proagro\Spreadsheet;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use JsonException;
use stdClass;

class ProagroOperationController extends Controller
{
    private const MAX_FILE_SIZE = 15 * 1024 * 1024;

    public function index(Request $request, Portfolio $portfolio): JsonResponse
    {
        $user = $this->user($request);
        $filters = $request->validate([
            'uf' => ['sometimes', 'string', 'max:2'],
            'cultura' => ['sometimes', 'string', 'max:255'],
            'cooperativa' => ['sometimes', 'string', 'max:255'],
            'status' => ['sometimes', Rule::in(['active', 'pending', 'completed', 'cancelled'])],
            'id' => ['sometimes', 'uuid'],
            'q' => ['sometimes', 'string', 'max:255'],
            'refBacen' => ['sometimes', 'string', 'max:255'],
            'picker' => ['sometimes', Rule::in(['true', 'false'])],
            'geometry' => ['sometimes', Rule::in(['true', 'false'])],
            'limit' => ['sometimes', 'integer'],
        ]);

        return $this->response($portfolio->listing($user, $filters));
    }

    public function geometry(Request $request, string $id, Portfolio $portfolio): JsonResponse
    {
        $user = $this->user($request);
        if (! Str::isUuid($id)) {
            return $this->response(['message' => 'Identificador de operação inválido.'], 400);
        }

        return $this->response($portfolio->geometry($user, strtolower($id)));
    }

    public function map(Request $request, Portfolio $portfolio): JsonResponse
    {
        $user = $this->user($request);
        $filters = $request->validate([
            'cursor' => ['sometimes', 'uuid'],
            'operationId' => ['sometimes', 'uuid'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:250'],
        ]);

        return $this->response($portfolio->map($user, $filters));
    }

    public function search(Request $request, Portfolio $portfolio): JsonResponse
    {
        $user = $this->user($request);
        if ($request->isMethod('post')) {
            try {
                $body = json_decode($request->getContent(), flags: JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return $this->response(['message' => 'Informe a pesquisa em JSON, com o texto no campo "q".'], 400);
            }
            if (! $body instanceof stdClass || ! is_string($body->q ?? null)) {
                return $this->response(['message' => 'Informe a pesquisa em JSON, com o texto no campo "q".'], 400);
            }
            $search = $body->q;
            $requestedLimit = $body->limit ?? null;
        } else {
            $value = $request->query('q');
            $search = is_string($value) ? $value : '';
            $requestedLimit = $request->query('limit');
        }

        $limit = 10;
        if ((is_string($requestedLimit) || is_int($requestedLimit) || is_float($requestedLimit))
            && preg_match('/^\s*([+-]?\d+)/', (string) $requestedLimit, $match)) {
            $limit = min(20, max(1, (int) $match[1]));
        }

        try {
            return $this->response($portfolio->search($user, $search, $limit));
        } catch (QueryException) {
            Log::error('Falha ao consultar operações Proagro.');

            return $this->response(['message' => 'Não foi possível consultar operações agora. Tente novamente.'], 500);
        }
    }

    public function store(Request $request, Spreadsheet $spreadsheet, Portfolio $portfolio): JsonResponse
    {
        $user = $this->user($request);
        $file = $request->file('file');
        $mode = $request->input('mode', 'import');
        if (! in_array($mode, ['validate', 'import'], true)) {
            return $this->response(['message' => 'Modo de importação inválido.'], 400);
        }
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            return $this->response(['message' => 'Envie a planilha no campo file.'], 400);
        }
        if (strtolower($file->getClientOriginalExtension()) !== 'xlsx'
            || $file->getSize() > self::MAX_FILE_SIZE || $file->getSize() === 0) {
            return $this->response(['message' => 'Envie um arquivo .xlsx de até 15 MB.'], 400);
        }
        $path = $file->getRealPath();
        if ($path === false) {
            return $this->response(['message' => 'Não foi possível ler a planilha enviada.'], 400);
        }
        try {
            $parsed = $spreadsheet->read($path);
        } catch (InvalidArgumentException $exception) {
            return $this->response(['message' => $exception->getMessage()], 400);
        }

        if ($mode === 'validate') {
            $preview = $portfolio->preview($user, $parsed);
            if ($preview['operations']['total'] === 0) {
                return $this->response([
                    'message' => $preview['errors'] !== []
                        ? 'A planilha possui erros que impedem a importação.'
                        : 'A planilha não contém operações para importar.',
                    'preview' => $preview,
                ], 400);
            }

            return $this->response([
                'message' => $preview['valid'] ? 'Planilha validada e pronta para importação.' : 'A planilha possui erros que precisam ser corrigidos.',
                'preview' => $preview,
            ]);
        }

        $result = $portfolio->import($user, $parsed);
        if (isset($result['preview'])) {
            return $this->response([
                'message' => $result['preview']['errors'] !== []
                    ? 'A planilha possui erros que precisam ser corrigidos antes da importação.'
                    : 'A planilha não contém operações para importar.',
                'preview' => $result['preview'],
            ], 400);
        }

        return $this->response($result);
    }

    public function update(Request $request, Portfolio $portfolio): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'id' => ['required', 'uuid'],
            'status' => ['required', Rule::in(['active', 'pending', 'completed', 'cancelled'])],
        ]);

        return $this->response(['operation' => $portfolio->updateStatus($user, $data['id'], $data['status'])]);
    }

    public function destroy(Request $request, Portfolio $portfolio): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'all' => ['sometimes', 'boolean:strict'],
            'ids' => ['sometimes', 'array'],
            'ids.*' => ['required', 'uuid'],
        ]);
        $ids = array_values(array_unique($data['ids'] ?? []));
        $all = $data['all'] ?? false;
        if (! $all && $ids === []) {
            return $this->response(['message' => 'Informe ao menos uma operação ou confirme a exclusão de toda a carteira.'], 400);
        }
        $portfolio->delete($user, $ids, $all);

        return $this->response([
            'message' => $all ? 'Carteira excluída com sucesso.' : 'Operação(ões) excluída(s) com sucesso.',
        ]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && in_array($user->role, User::OPERATIONAL_ROLES, true), 403, 'Perfil sem acesso à operação Proagro.');

        return $user;
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
