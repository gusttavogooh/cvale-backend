<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ZarcRisks\ZarcRiskContract;
use App\Services\ZarcRisks\ZarcRiskException;
use App\Services\ZarcRisks\ZarcRiskQuery;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class ZarcRiskController extends Controller
{
    public function index(Request $request, ZarcRiskQuery $query): JsonResponse
    {
        return $this->consult($request, function () use ($request, $query): array {
            $this->onlyQuery($request, [
                'seasonStart', 'snapshotId', 'municipalityCode', 'cropCode', 'soilCode', 'cycleCode', 'decendio',
                'climateCode', 'managementCode', 'managementLevelCode', 'afterRow', 'limit',
            ]);
            $municipality = $request->query('municipalityCode');
            $crop = $request->query('cropCode');
            $soil = $request->query('soilCode');
            $cycle = $request->query('cycleCode');
            $snapshot = $request->query('snapshotId');
            abort_unless(ZarcRiskContract::validMunicipality($municipality) && ZarcRiskContract::validCode($crop)
                && is_string($soil) && array_key_exists($soil, ZarcRiskContract::SOILS)
                && is_string($cycle) && array_key_exists($cycle, ZarcRiskContract::CYCLES)
                && ($snapshot === null || ZarcRiskContract::validHash($snapshot)),
                422, 'Informe código IBGE de sete dígitos, código textual da cultura ZARC, solo e ciclo do dicionário e, se usado, o SHA-256 do snapshot.');

            return $query->run([
                'seasonStart' => $this->integer($request, 'seasonStart', 2016, now()->year),
                'snapshotId' => $snapshot, 'municipalityCode' => $municipality, 'cropCode' => $crop,
                'soilCode' => $soil, 'cycleCode' => $cycle,
                'decendio' => $this->integer($request, 'decendio', 1, 36),
                'climateCode' => $this->optionalCode($request, 'climateCode', ZarcRiskContract::CLIMATES),
                'managementCode' => $this->optionalCode($request, 'managementCode', ZarcRiskContract::MANAGEMENTS),
                'managementLevelCode' => $this->optionalCode($request, 'managementLevelCode', ZarcRiskContract::MANAGEMENT_LEVELS),
                'afterRow' => $this->integer($request, 'afterRow', 0, 4_294_967_295, 0),
                'limit' => $this->integer($request, 'limit', 1, ZarcRiskContract::MAX_PAGE_SIZE, 50),
            ]);
        });
    }

    public function snapshots(Request $request, ZarcRiskQuery $query): JsonResponse
    {
        return $this->consult($request, function () use ($request, $query): array {
            $this->onlyQuery($request, ['seasonStart', 'afterId', 'limit']);
            $after = $request->query('afterId');
            abort_unless($after === null || ZarcRiskContract::validHash($after), 422, 'Cursor de snapshot inválido.');

            return $query->snapshots(
                $request->query('seasonStart') === null ? null : $this->integer($request, 'seasonStart', 2016, now()->year),
                $after, $this->integer($request, 'limit', 1, ZarcRiskContract::MAX_PAGE_SIZE, 50),
            );
        });
    }

    private function integer(Request $request, string $key, int $minimum, int $maximum, ?int $default = null): int
    {
        $value = $request->query($key);
        if ($value === null && $default !== null) {
            return $default;
        }
        abort_unless(is_string($value) && preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $value)
            && (int) $value >= $minimum && (int) $value <= $maximum, 422, 'Safra, decêndio, cursor ou limite inválido.');

        return (int) $value;
    }

    private function optionalCode(Request $request, string $key, array $allowed): ?string
    {
        $value = $request->query($key);
        abort_unless($value === null || (is_string($value) && in_array($value, $allowed, true)), 422, 'Filtro de clima ou manejo fora do dicionário verificado.');

        return $value;
    }

    private function onlyQuery(Request $request, array $allowed): void
    {
        abort_if(! in_array(trim($request->getContent()), ['', '{}', '[]'], true) || $request->allFiles() !== [], 422, 'Informe somente códigos públicos na URL, sem corpo ou arquivos.');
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
        abort_if(array_diff(array_keys($request->query()), $allowed) !== [], 422, 'A consulta local não aceita dados pessoais, URLs, contratos ou geometrias.');
    }

    private function viewer(Request $request): array
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isAccountReady() && in_array($user->role, User::VALID_ROLES, true), 403);
        abort_unless($request->header('X-Expected-User-Id') === (string) $user->getAuthIdentifier(), 409, 'Identidade esperada obrigatória. Atualize a sessão.');

        return ['id' => (string) $user->getAuthIdentifier(), 'role' => $user->role];
    }

    private function consult(Request $request, callable $read): JsonResponse
    {
        $viewer = null;
        try {
            $viewer = $this->viewer($request);

            return $this->response($read() + ['viewer' => $viewer]);
        } catch (ZarcRiskException $error) {
            return $this->response([
                'schema' => 'zarc-risks/error/1', 'viewer' => $viewer, 'code' => $error->reason, 'message' => $error->getMessage(),
            ], $error->reason === 'ZARC_SNAPSHOT_NOT_FOUND' ? 404 : 503);
        } catch (QueryException) {
            return $this->response([
                'schema' => 'zarc-risks/error/1', 'viewer' => $viewer, 'code' => 'ZARC_LOCAL_UNAVAILABLE',
                'message' => 'A consulta ao snapshot local falhou. Isso não significa ausência de risco.',
            ], 503);
        } catch (HttpExceptionInterface $error) {
            return $this->response([
                'schema' => 'zarc-risks/error/1', 'viewer' => $viewer, 'code' => 'ZARC_QUERY_INVALID',
                'message' => $error->getMessage() ?: 'Consulta não autorizada.',
            ], $error->getStatusCode());
        }
    }

    private function response(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)
            ->header('Cache-Control', 'private, no-store')->header('Vary', 'Cookie, X-Expected-User-Id');
    }
}
