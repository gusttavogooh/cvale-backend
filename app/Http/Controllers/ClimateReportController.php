<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Proagro\WeatherForecastException;
use App\Services\Weather\ClimateReportPdf;
use App\Services\Weather\ClimateReports;
use App\Services\Weather\OfficialWeatherHistoryArchive;
use App\Services\Weather\WeatherArchiveData;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClimateReportController extends Controller
{
    public function index(Request $request, ClimateReports $reports, WeatherArchiveData $data, OfficialWeatherHistoryArchive $archive): JsonResponse
    {
        $user = $this->user($request);
        $input = $request->validate(['endpoint' => ['sometimes', Rule::in(['report', 'daily', 'history', 'availability'])]]);
        if (($input['endpoint'] ?? 'report') === 'availability') {
            $year = (int) now('America/Sao_Paulo')->format('Y');
            $through = $archive->publishedThrough($year);
            if ($through === null && (int) now('America/Sao_Paulo')->format('n') === 1) {
                $through = $archive->publishedThrough($year - 1);
            }
            $payload = ['officialPublishedThrough' => $through];
        } elseif (($input['endpoint'] ?? 'report') === 'history') {
            [$plotId, $period] = $this->input($request, $data);
            $page = $request->validate(['offset' => ['sometimes', 'integer', 'min:0']]);
            $offset = (int) ($page['offset'] ?? 0);
            abort_if($offset >= $period['requestedDays'], 422, 'A página está fora do período solicitado.');
            $series = $reports->savedSeries($user, $plotId, $period);
            abort_if($series === null, 404, 'Ainda não há histórico salvo que cubra este período da gleba.');
            $byDate = array_column($series['days'], null, 'date');
            $start = CarbonImmutable::parse($period['fromDate'], 'UTC');
            $days = [];
            for ($i = $offset; $i < min($offset + 30, $period['requestedDays']); $i++) {
                $date = $start->addDays($i)->toDateString();
                $days[] = ['date' => $date, 'measurements' => $byDate[$date] ?? null];
            }
            $payload = ['days' => $days, 'total' => $period['requestedDays'], 'pageSize' => 30, 'sourceModel' => $series['sourceModel']];
        } elseif (($input['endpoint'] ?? 'report') === 'daily') {
            $page = $request->validate([
                'reportId' => ['required', 'uuid'], 'offset' => ['sometimes', 'integer', 'min:0'], 'limit' => ['sometimes', 'integer', 'between:1,100'],
            ]);
            $payload = $reports->daily($user, $page['reportId'], (int) ($page['offset'] ?? 0), (int) ($page['limit'] ?? 100));
        } else {
            [$plotId, $period] = $this->input($request, $data);
            try {
                $payload = $reports->payload($reports->build($user, $plotId, $period, prepareHistory: true));
            } catch (WeatherForecastException $error) {
                return response()->json(['message' => $error->getMessage()], $error->status)
                    ->header('Cache-Control', 'private, no-store')
                    ->header('Retry-After', (string) $error->retryAfterSeconds);
            }
        }

        return response()->json($payload)->header('Cache-Control', 'private, no-store');
    }

    public function pdf(Request $request, ClimateReportPdf $pdf, WeatherArchiveData $data): JsonResponse
    {
        $user = $this->user($request);
        $input = $request->validate(['expectedReportId' => ['required', 'uuid']]);
        [$plotId, $period] = $this->input($request, $data);

        return response()->json($pdf->archive($user, $plotId, $period, $input['expectedReportId']))->header('Cache-Control', 'private, no-store');
    }

    public function documents(Request $request, ClimateReports $reports): JsonResponse
    {
        $user = $this->user($request);
        $input = $request->validate(['operationId' => ['required', 'uuid'], 'plotId' => ['required', 'uuid']]);

        return response()->json($reports->documents($user, $input['operationId'], $input['plotId']))->header('Cache-Control', 'private, no-store');
    }

    private function input(Request $request, WeatherArchiveData $data): array
    {
        $input = $request->validate([
            'vectorId' => ['required', 'string', 'max:44'], 'fromDate' => ['required', 'date_format:Y-m-d'], 'toDate' => ['required', 'date_format:Y-m-d'],
            'refresh' => ['sometimes', 'boolean'], 'geometry' => ['prohibited'], 'html' => ['prohibited'], 'payload' => ['prohibited'],
        ]);
        if (! str_starts_with($input['vectorId'], 'proagro-') || ! Str::isUuid(substr($input['vectorId'], 8))) {
            throw ValidationException::withMessages(['vectorId' => 'Selecione uma gleba importada e autorizada para o relatório climático.']);
        }

        return [strtolower(substr($input['vectorId'], 8)), $data->period($input['fromDate'], $input['toDate'])];
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isAccountReady() && in_array($user->role, User::OPERATIONAL_ROLES, true), 403, 'Perfil sem acesso ao relatório operacional.');

        return $user;
    }
}
