<?php

namespace App\Http\Controllers\Integrations;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Integrations\PublicProviderException;
use App\Services\Integrations\SicorPublicReference;
use App\Services\Integrations\ZarcPublicCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class PublicIntegrationController extends Controller
{
    public function zarcCatalog(Request $request, ZarcPublicCatalog $zarc): JsonResponse
    {
        return $this->consult($request, function () use ($request, $zarc): array {
            $this->onlyQuery($request, ['season']);
            $season = $request->query('season');
            abort_unless(is_string($season) && preg_match('/\A[0-9]{4}\z/', $season)
                && (int) $season >= 2016 && (int) $season <= now()->year, 422, 'Escolha o ano inicial de uma safra entre 2016 e o ano vigente.');

            return $zarc->catalog((int) $season);
        });
    }

    public function sicorCusteio(Request $request, SicorPublicReference $sicor): JsonResponse
    {
        return $this->consult($request, function () use ($request, $sicor): array {
            $this->onlyQuery($request, ['municipalityCode', 'year', 'month', 'productCode']);
            $code = $request->query('municipalityCode');
            $year = $request->query('year');
            $month = $request->query('month');
            $product = $request->query('productCode');
            abort_unless(is_string($code) && preg_match('/\A(?:1[1-7]|2[1-9]|3[1-3]|4[1-3]|5[0-3])[0-9]{5}\z/', $code)
                && is_string($year) && preg_match('/\A[0-9]{4}\z/', $year)
                && (int) $year >= max(2013, now()->year - 5) && (int) $year <= now()->year
                && is_string($month) && preg_match('/\A(?:0[1-9]|1[0-2])\z/', $month)
                && ($product === null || (is_string($product) && preg_match('/\A[0-9]{4}\z/', $product))),
                422, 'Informe código IBGE público de sete dígitos, ano dos últimos seis anos, mês 01–12 e, opcionalmente, código SICOR de produto com quatro dígitos.');
            $selection = ['municipalityCode' => $code, 'year' => (int) $year, 'month' => $month, 'productCode' => $product];

            return $sicor->custeio($selection);
        });
    }

    private function viewer(Request $request): array
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isAccountReady() && in_array($user->role, User::VALID_ROLES, true), 403);
        abort_unless($request->header('X-Expected-User-Id') === (string) $user->getAuthIdentifier(), 409, 'Identidade esperada obrigatória. Atualize a sessão antes de consultar.');

        return ['id' => (string) $user->getAuthIdentifier(), 'role' => $user->role];
    }

    private function onlyQuery(Request $request, array $allowed): void
    {
        abort_if(! in_array(trim($request->getContent()), ['', '[]', '{}'], true) || $request->allFiles() !== [], 422, 'A consulta aceita somente parâmetros públicos na URL, sem dados no corpo ou arquivos.');
        $seen = [];
        foreach (explode('&', (string) $request->server('QUERY_STRING', '')) as $part) {
            if ($part === '') {
                continue;
            }
            $encoded = explode('=', $part, 2)[0];
            abort_if((bool) preg_match('/%(?![0-9a-f]{2})/i', $encoded), 422, 'Parâmetro inválido.');
            $key = urldecode($encoded);
            abort_if(! in_array($key, $allowed, true) || isset($seen[$key]) || ! is_string($request->query($key)), 422, 'Parâmetros desconhecidos, repetidos ou compostos não são aceitos.');
            $seen[$key] = true;
        }
        abort_if(array_diff(array_keys($request->query()), $allowed) !== [], 422, 'A consulta não aceita dados pessoais, URLs ou geometrias.');
    }

    private function consult(Request $request, callable $fetch): JsonResponse
    {
        $viewer = null;
        try {
            $viewer = $this->viewer($request);

            return $this->response($fetch() + ['viewer' => $viewer]);
        } catch (PublicProviderException $error) {
            return $this->response([
                'schema' => 'public-integrations/error/1', 'viewer' => $viewer,
                'code' => $error->reason, 'message' => $error->getMessage(),
            ], 503)->header('Retry-After', (string) $error->retryAfterSeconds);
        } catch (HttpExceptionInterface $error) {
            return $this->response([
                'schema' => 'public-integrations/error/1', 'viewer' => $viewer,
                'code' => 'PUBLIC_QUERY_INVALID', 'message' => $error->getMessage() ?: 'Consulta não autorizada.',
            ], $error->getStatusCode());
        }
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)
            ->header('Cache-Control', 'private, no-store')->header('Vary', 'Cookie, X-Expected-User-Id');
    }
}
