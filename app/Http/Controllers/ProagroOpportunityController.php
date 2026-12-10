<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Proagro\SicarOpportunities;
use App\Services\Proagro\SicarProviderException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProagroOpportunityController extends Controller
{
    public function __invoke(Request $request, SicarOpportunities $sicar): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && in_array($user->role, User::OPERATIONAL_ROLES, true), 403, 'Perfil sem acesso à carteira.');

        $selection = $this->selection($request);
        if ($selection === null) {
            return $this->response([
                'message' => 'Informe uma UF válida, a página e um limite entre 10 e 50; o deslocamento máximo é de 5 milhões de registros.',
            ], 400);
        }
        [$state, $page, $limit] = $selection;

        try {
            $result = $sicar->page($state, $page, $limit);
        } catch (SicarProviderException $error) {
            return $this->response(['message' => $error->getMessage()], 503)
                ->header('Retry-After', (string) $error->retryAfterSeconds);
        }

        $presence = DB::table('proagro_operations')->where('imported_by', $user->getKey())
            ->selectRaw('COUNT(*) AS total, COUNT(CASE WHEN uf = ? THEN 1 END) AS in_state', [$state])
            ->first();
        $result['portfolio'] = [
            'operationsInState' => (int) $presence->in_state,
            'totalOperations' => (int) $presence->total,
        ];

        return $this->response($result);
    }

    private function selection(Request $request): ?array
    {
        $keys = [];
        foreach (explode('&', (string) $request->server('QUERY_STRING', '')) as $part) {
            if ($part === '') {
                continue;
            }
            $encoded = explode('=', $part, 2)[0];
            if (preg_match('/%(?![0-9a-f]{2})/i', $encoded)) {
                return null;
            }
            $key = urldecode($encoded);
            if (! in_array($key, ['uf', 'page', 'limit'], true) || isset($keys[$key])) {
                return null;
            }
            $keys[$key] = true;
        }

        $state = $request->query('uf');
        $page = $request->query('page', '1');
        $limit = $request->query('limit', '25');
        if (! is_string($state) || ! in_array(strtoupper($state), SicarOpportunities::STATES, true)
            || ! is_string($page) || ! preg_match('/\A[1-9][0-9]{0,6}\z/', $page)
            || ! is_string($limit) || ! preg_match('/\A[1-9][0-9]?\z/', $limit)
            || (int) $limit < 10 || (int) $limit > 50
            || ((int) $page - 1) * (int) $limit > SicarOpportunities::MAX_OFFSET) {
            return null;
        }

        return [strtoupper($state), (int) $page, (int) $limit];
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
