<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Proagro\AreaValidationException;
use App\Services\Weather\OfficialWeatherHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class OfficialWeatherHistoryController extends Controller
{
    public function show(Request $request, OfficialWeatherHistory $history): JsonResponse
    {
        return $this->respond($request, $history, false);
    }

    public function store(Request $request, OfficialWeatherHistory $history): JsonResponse
    {
        return $this->respond($request, $history, true);
    }

    private function respond(Request $request, OfficialWeatherHistory $history, bool $acquire): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        abort_unless($request->header('X-Expected-User-Id') === (string) $user->getKey(),
            409, 'Confirme a identidade da sessão antes de consultar o histórico.');
        $input = $acquire ? $request->json()->all() : $request->query();
        $keys = array_keys($input);
        sort($keys);
        abort_unless($keys === ['areaId', 'fromDate', 'toDate']
            && (! $acquire || ($request->isJson() && $request->getQueryString() === null))
            && ($acquire || $request->getContent() === ''), 422, 'Informe apenas gleba, data inicial e data final.');
        $selection = validator($input, [
            'areaId' => ['required', 'string', 'max:100', 'regex:/\A(?:proagro-)?[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/'],
            'fromDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            'toDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:fromDate', 'before_or_equal:'.now('UTC')->format('Y-m-d')],
        ])->validate();
        $selection = ['areaId' => strtolower($selection['areaId']), 'fromDate' => $selection['fromDate'], 'toDate' => $selection['toDate']];
        abort_unless(substr($selection['fromDate'], 0, 4) === substr($selection['toDate'], 0, 4)
            && Carbon::parse($selection['fromDate'], 'UTC')->diffInDays(Carbon::parse($selection['toDate'], 'UTC')) < 31,
            422, 'Consulte no máximo 31 dias inclusivos de um mesmo ano por aquisição manual.');
        try {
            $result = $acquire ? $history->acquire($user, $selection) : $history->saved($user, $selection);
        } catch (AreaValidationException $error) {
            return response()->json(['message' => $error->getMessage()], $error->status)->header('Cache-Control', 'private, no-store');
        }

        return response()->json($result)->header('Cache-Control', 'private, no-store')->header('Vary', 'Cookie, Authorization, X-Expected-User-Id');
    }
}
