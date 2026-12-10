<?php

namespace App\Services\Weather;

use App\Exceptions\IntegrationException;
use App\Models\User;
use App\Services\Georef\FireAnalysis;
use App\Services\Georef\Firms;
use Carbon\CarbonImmutable;

class ClimateReportOfficialSources
{
    public function __construct(
        private CurrentWeather $current,
        private OfficialWeatherHistory $history,
        private Firms $firms,
        private FireAnalysis $fireAnalysis,
    ) {}

    public function build(User $user, string $areaId, array $period): array
    {
        $selection = $this->selection($areaId, $period);
        $observations = [];
        $daily = [];
        $stations = [];
        foreach ($this->historySelections($selection) as ['days' => $days, 'window' => $historySelection]) {
            $historical = $this->history->saved($user, $historySelection);
            if (($historical['history'] ?? null) === null || $this->staleWithoutData($historical['history'])) {
                $historical = $this->history->acquire($user, $historySelection);
            }
            $observed = $historical['history'] ?? null;
            $gap = is_array($observed) ? $this->publicationGap($observed, $days) : null;
            if ($gap !== null) {
                throw $gap;
            }
            if (! is_array($observed) || ! in_array($observed['status'] ?? null, ['available', 'partial'], true)) {
                throw new IntegrationException(
                    'O INMET não forneceu medições oficiais utilizáveis para toda a gleba e o período solicitados.'
                );
            }
            $observations[] = $observed;
            array_push($daily, ...$this->daily($observed, $days));
            $stations[] = $this->historyStation($observed);
        }
        if ($daily === []) {
            throw new IntegrationException(
                'O histórico oficial não contém nenhuma medição utilizável dentro do período solicitado.'
            );
        }
        usort($daily, fn (array $left, array $right): int => strcmp($left['date'], $right['date']));
        $this->assertDailyCoverage($daily, $selection);

        $sources = [$this->historySource($observations, $selection)];
        $warnings = [];
        $metarEvents = [];
        $municipality = null;
        if ($this->includesToday($selection)) {
            $live = $this->current->current($user, $selection['areaId']);
            $municipality = $live['municipality'] ?? null;
            array_push($sources, ...$this->completeLiveSources($live['sources'] ?? [], $municipality));
            $warnings = $live['warnings'] ?? [];
            [$liveStations, $metarEvents] = $this->liveObservations($live, $selection);
            array_push($stations, ...$liveStations);
        }

        $fireDetections = [];
        $radius = $this->fireRadius();
        if (config('services.firms.enabled') === true && $this->firmsOverlaps($selection)) {
            [$fireSource, $fireDetections] = $this->fires($user, $selection, $radius);
            $sources[] = $fireSource;
        }

        return [
            'version' => 1,
            'retrievedAt' => now('UTC')->toISOString(),
            'period' => ['fromDate' => $selection['fromDate'], 'toDate' => $selection['toDate']],
            'location' => ['municipality' => $municipality],
            'sources' => $sources,
            'stations' => $this->uniqueStations($stations),
            'daily' => $daily,
            'warnings' => $warnings,
            'metarEvents' => $metarEvents,
            'fireDetections' => $fireDetections,
            'fireRadiusKm' => $radius,
            'highlights' => $this->highlights($daily, $warnings, $metarEvents, $fireDetections),
            'caveats' => [
                'Estações medem o local do sensor, não a gleba; lacunas e distância devem ser consideradas.',
                'Detecções FIRMS são anomalias térmicas do pixel e não confirmam incêndio ou dano na gleba.',
            ],
        ];
    }

    private function selection(string $areaId, array $period): array
    {
        $keys = array_keys($period);
        sort($keys);
        if (! in_array($keys, [['fromDate', 'toDate'], ['fromDate', 'requestedDays', 'toDate']], true)
            || ! preg_match('/\A(?:proagro-)?[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[1-5][0-9a-fA-F]{3}-[89abAB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}\z/', $areaId)) {
            throw new IntegrationException('Informe uma gleba e um período oficial válidos.', 422);
        }
        try {
            $from = CarbonImmutable::createFromFormat('!Y-m-d', $period['fromDate'], 'UTC');
            $to = CarbonImmutable::createFromFormat('!Y-m-d', $period['toDate'], 'UTC');
        } catch (\Throwable) {
            $from = $to = false;
        }
        $valid = $from !== false && $to !== false
            && $from->format('Y-m-d') === $period['fromDate'] && $to->format('Y-m-d') === $period['toDate']
            && $from->year >= 2000 && $from->lte($to) && $to->lte(now('UTC')->startOfDay())
            && $from->diffInDays($to) < 366
            && (! isset($period['requestedDays']) || $period['requestedDays'] === (int) $from->diffInDays($to) + 1);
        if (! $valid) {
            throw new IntegrationException(
                'O relatório oficial aceita no máximo 366 dias inclusivos, entre 01/01/2000 e hoje.',
                422
            );
        }

        return [
            'areaId' => strtolower($areaId),
            'fromDate' => $period['fromDate'],
            'toDate' => $period['toDate'],
        ];
    }

    /** O pacote anual do INMET é atualizado depois; uma consulta sem dados salva há horas pode ser refeita. */
    private function staleWithoutData(array $history): bool
    {
        return ($history['status'] ?? null) === 'no_data'
            && CarbonImmutable::parse((string) ($history['retrievedAt'] ?? 'now'), 'UTC')->lt(now('UTC')->subHours(6));
    }

    private function publicationGap(array $history, array $selection): ?IntegrationException
    {
        $through = $history['source']['publishedThrough'] ?? null;
        if (! is_string($through) || $through >= $selection['toDate']) {
            return null;
        }
        $station = is_string($history['station']['code'] ?? null) ? ' da estação '.$history['station']['code'] : '';

        return new IntegrationException(sprintf(
            'O arquivo anual do INMET%s foi publicado somente até %s e não traz medições oficiais até %s. Escolha um período que termine em %s ou antes.',
            $station, $this->brazilianDate($through), $this->brazilianDate($selection['toDate']), $this->brazilianDate($through),
        ), 409);
    }

    private function brazilianDate(string $date): string
    {
        return CarbonImmutable::parse($date, 'UTC')->format('d/m/Y');
    }

    /**
     * Cada bloco cobre até 30 dias de Brasília. A janela de aquisição avança um dia UTC porque o dia de
     * Brasília termina às 03h UTC do dia seguinte e o INMET registra em UTC.
     *
     * @return list<array{days: array<string, string>, window: array<string, string>}>
     */
    private function historySelections(array $selection): array
    {
        $from = CarbonImmutable::parse($selection['fromDate'], 'UTC');
        $to = CarbonImmutable::parse($selection['toDate'], 'UTC');
        $chunks = [];
        while ($from->lte($to)) {
            $endOfYear = $from->endOfYear()->startOfDay();
            $until = $from->addDays(29)->min($to)->min($endOfYear);
            $days = ['areaId' => $selection['areaId'], 'fromDate' => $from->toDateString(), 'toDate' => $until->toDateString()];
            $chunks[] = [
                'days' => $days,
                'window' => [...$days, 'toDate' => $until->addDay()->min($endOfYear)->toDateString()],
            ];
            $from = $until->addDay();
        }

        return $chunks;
    }

    private function daily(array $history, array $selection): array
    {
        $days = [];
        foreach ($history['hours'] ?? [] as $hour) {
            if (! is_array($hour) || ! is_string($hour['at'] ?? null)) {
                continue;
            }
            $at = CarbonImmutable::parse($hour['at'], 'UTC');
            $date = $at->setTimezone('America/Sao_Paulo')->toDateString();
            if ($date < $selection['fromDate'] || $date > $selection['toDate']) {
                continue;
            }
            $reported = [];
            foreach (($hour['quality'] ?? []) as $field => $quality) {
                if ($quality === 'reported' && is_numeric($hour['values'][$field] ?? null)) {
                    $reported[$field] = (float) $hour['values'][$field];
                }
            }
            if ($reported === []) {
                continue;
            }
            $day = $days[$date] ??= [
                'date' => $date, 'rain' => [], 'gust' => [], 'wind' => [], 'temperature' => [],
                'humidity' => [], 'pressure' => [],
            ];
            foreach ([
                'rainMm' => 'rain', 'windKmh' => 'wind', 'temperatureC' => 'temperature',
                'humidityPct' => 'humidity', 'pressureHpa' => 'pressure',
            ] as $field => $bucket) {
                if (isset($reported[$field])) {
                    $day[$bucket][] = $reported[$field];
                }
            }
            if (isset($reported['gustKmh'])) {
                $day['gust'][] = ['value' => $reported['gustKmh'], 'at' => $at->toISOString()];
            }
            $days[$date] = $day;
        }

        $stationCode = (string) ($history['station']['code'] ?? '');
        $result = [];
        foreach ($days as $day) {
            $gust = $day['gust'] === [] ? null : collect($day['gust'])->sortByDesc('value')->first();
            $result[] = [
                'date' => $day['date'], 'provider' => 'inmet', 'stationCode' => $stationCode,
                'rainMm' => $day['rain'] === [] ? null : round(array_sum($day['rain']), 3),
                'rainHoursWithData' => $day['rain'] === [] ? null : count($day['rain']),
                'maxGustKmh' => $gust['value'] ?? null, 'maxGustAt' => $gust['at'] ?? null,
                'maxWindKmh' => $day['wind'] === [] ? null : max($day['wind']),
                'minTempC' => $day['temperature'] === [] ? null : min($day['temperature']),
                'maxTempC' => $day['temperature'] === [] ? null : max($day['temperature']),
                'meanHumidityPct' => $day['humidity'] === [] ? null : round(array_sum($day['humidity']) / count($day['humidity']), 3),
                'minHumidityPct' => $day['humidity'] === [] ? null : min($day['humidity']),
                'minPressureHpa' => $day['pressure'] === [] ? null : min($day['pressure']),
                'thunderstorm' => null, 'hail' => null,
            ];
        }
        usort($result, fn (array $left, array $right): int => strcmp($left['date'], $right['date']));

        return $result;
    }

    private function historySource(array $observations, array $selection): array
    {
        $history = $observations[0];
        $source = $history['source'] ?? [];
        $detail = (string) ($source['selectionNote'] ?? 'Medições horárias observadas na estação oficial selecionada.');
        if (count($observations) > 1) {
            $detail .= ' Período composto por '.count($observations).' aquisições, cada uma dentro do limite oficial de 31 dias e de um único ano.';
        }

        return [
            'id' => 'inmet-observations', 'name' => 'INMET observações horárias',
            'provider' => (string) ($source['provider'] ?? 'INMET'), 'status' => 'available',
            'detail' => $detail,
            'sourceUrl' => (string) ($source['sourceUrl'] ?? 'https://portal.inmet.gov.br/'),
            'coverage' => ['from' => $selection['fromDate'], 'to' => $selection['toDate']],
        ];
    }

    private function historyStation(array $history): array
    {
        $station = $history['station'] ?? [];
        if (! is_string($station['code'] ?? null) || ! is_numeric($station['distanceKm'] ?? null)) {
            throw new IntegrationException('O histórico oficial não identifica uma estação válida para o relatório.');
        }

        return [
            'provider' => 'inmet', 'code' => $station['code'], 'name' => $station['name'] ?? null,
            'distanceKm' => (float) $station['distanceKm'], 'role' => 'primary',
        ];
    }

    private function liveObservations(array $live, array $selection): array
    {
        $stations = [];
        $events = [];
        $metar = $live['metar'] ?? null;
        if (is_array($metar)) {
            $stations[] = [
                'provider' => 'metar', 'code' => $metar['stationCode'], 'name' => $metar['stationName'] ?? null,
                'distanceKm' => (float) $metar['distanceKm'], 'role' => 'primary',
            ];
            $date = CarbonImmutable::parse($metar['observedAt'])->setTimezone('America/Sao_Paulo')->toDateString();
            if ($date >= $selection['fromDate'] && $date <= $selection['toDate']) {
                $weather = strtoupper((string) ($metar['weather'] ?? ''));
                $events[] = [
                    'stationCode' => $metar['stationCode'], 'observedAt' => $metar['observedAt'],
                    'kind' => $metar['kind'], 'raw' => $metar['raw'],
                    'directionDeg' => $metar['directionDeg'] ?? null, 'windKmh' => $metar['windKmh'] ?? null,
                    'gustKmh' => $metar['gustKmh'] ?? null, 'weather' => $metar['weather'] ?? null,
                    'thunderstorm' => str_contains($weather, 'TS'), 'hail' => str_contains($weather, 'GR') || str_contains($weather, 'GS'),
                ];
            }
        }
        foreach ($live['simeparStations'] ?? [] as $index => $station) {
            $stations[] = [
                'provider' => 'simepar', 'code' => $station['code'], 'name' => $station['name'] ?? null,
                'distanceKm' => (float) $station['distanceKm'], 'role' => $index === 0 ? 'primary' : 'secondary',
            ];
        }

        return [$stations, $events];
    }

    private function fires(User $user, array $selection, float $radius): array
    {
        $snapshot = $this->firms->snapshot();
        $status = $snapshot['sourceStatus'] ?? null;
        if (! is_array($status) || ($status['attempted'] ?? 0) < 1
            || ($status['succeeded'] ?? -1) !== $status['attempted'] || ($snapshot['sourceErrors'] ?? []) !== []) {
            throw new IntegrationException(
                'A NASA FIRMS está configurada, mas não forneceu um snapshot completo e utilizável para o relatório.'
            );
        }

        $alerts = [];
        $offset = 0;
        do {
            $page = $this->fireAnalysis->forUser($user, $snapshot, $offset, 1000);
            foreach ($page['fireAnalysis']['alerts'] ?? [] as $alert) {
                if (($alert['vectorId'] ?? null) === $selection['areaId']
                    && is_numeric($alert['distanceKm'] ?? null) && (float) $alert['distanceKm'] <= $radius
                    && is_string($alert['acquiredAt'] ?? null)) {
                    $date = CarbonImmutable::parse($alert['acquiredAt'])->setTimezone('America/Sao_Paulo')->toDateString();
                    if ($date >= $selection['fromDate'] && $date <= $selection['toDate']) {
                        $alerts[] = $this->fireDetection($alert, $date);
                    }
                }
            }
            $next = $page['fireAnalysisPagination']['nextOffset'] ?? null;
            $offset = is_int($next) && $next > $offset ? $next : 0;
        } while ($offset > 0);

        $coverageFrom = now('America/Sao_Paulo')->startOfDay()
            ->subDays($this->firmsWindowDays() - 1)
            ->toDateString();
        $coverage = ['from' => max($selection['fromDate'], $coverageFrom), 'to' => $selection['toDate']];

        return [[
            'id' => 'firms', 'name' => 'NASA FIRMS', 'provider' => 'NASA FIRMS',
            'status' => 'available',
            'detail' => count($alerts).' detecção(ões) térmica(s) no período e raio consultados; ausência de detecção não comprova ausência de fogo.',
            'sourceUrl' => 'https://firms.modaps.eosdis.nasa.gov/',
            'coverage' => $coverage,
        ], $alerts];
    }

    private function fireDetection(array $alert, string $date): array
    {
        $satellite = (string) ($alert['satelliteGroup'] ?? 'VIIRS');
        $instrument = str_contains(strtoupper($satellite), 'MODIS') ? 'MODIS' : 'VIIRS';
        $raw = strtolower((string) ($alert['confidence'] ?? ''));
        $numeric = is_numeric($raw) ? (float) $raw : null;
        $confidence = in_array($raw, ['h', 'high'], true) || ($numeric !== null && $numeric >= 80) ? 'high'
            : (in_array($raw, ['n', 'nominal'], true) || ($numeric !== null && $numeric >= 30) ? 'nominal' : 'low');
        $distance = max(0, (float) $alert['distanceKm']);

        return [
            'id' => (string) $alert['fireId'], 'satellite' => $satellite, 'instrument' => $instrument,
            'acquiredAt' => $alert['acquiredAt'], 'date' => $date,
            'latitude' => isset($alert['fireCenter'][1]) ? (float) $alert['fireCenter'][1] : null,
            'longitude' => isset($alert['fireCenter'][0]) ? (float) $alert['fireCenter'][0] : null,
            'distanceKm' => $distance, 'relation' => $distance === 0.0 ? 'inside' : ($distance <= 1 ? 'near' : 'area'),
            'pixelKm' => null, 'confidence' => $confidence, 'confidenceRaw' => $raw,
            'frpMw' => isset($alert['frp']) ? (float) $alert['frp'] : null, 'dayNight' => null,
            'processing' => 'near-real-time',
        ];
    }

    private function highlights(array $daily, array $warnings, array $metar, array $fires): array
    {
        $highlights = [];
        foreach ($daily as $day) {
            if (($day['rainMm'] ?? 0) >= 10) {
                $highlights[] = $this->highlight('rain', $day['date'], null, $day['rainMm'], 'mm', $day['stationCode'],
                    'Chuva diária observada de '.$day['rainMm'].' mm.', 'INMET');
            }
            if (($day['maxGustKmh'] ?? 0) >= 40) {
                $highlights[] = $this->highlight('gust', $day['date'], $day['maxGustAt'], $day['maxGustKmh'], 'km/h',
                    $day['stationCode'], 'Rajada máxima observada de '.$day['maxGustKmh'].' km/h.', 'INMET');
            }
        }
        foreach ($warnings as $warning) {
            $date = CarbonImmutable::parse($warning['onset'])->setTimezone('America/Sao_Paulo')->toDateString();
            $highlights[] = $this->highlight('warning', $date, $warning['onset'], null, null, null,
                $warning['event'].': '.$warning['severity'].'.', 'INMET');
        }
        foreach ($metar as $event) {
            foreach (['thunderstorm' => 'Trovoada registrada em boletim aeronáutico.', 'hail' => 'Granizo registrado em boletim aeronáutico.'] as $kind => $summary) {
                if ($event[$kind]) {
                    $date = CarbonImmutable::parse($event['observedAt'])->setTimezone('America/Sao_Paulo')->toDateString();
                    $highlights[] = $this->highlight($kind, $date, $event['observedAt'], null, null,
                        $event['stationCode'], $summary, 'METAR/SPECI');
                }
            }
        }
        if ($fires !== []) {
            usort($fires, fn (array $left, array $right): int => $left['distanceKm'] <=> $right['distanceKm']);
            $fire = $fires[0];
            $highlights[] = $this->highlight('fire', $fire['date'], $fire['acquiredAt'], $fire['distanceKm'], 'km',
                null, 'Detecção térmica mais próxima a '.$fire['distanceKm'].' km do limite da gleba.', 'NASA FIRMS');
        }
        usort($highlights, fn (array $left, array $right): int => strcmp($left['date'], $right['date']));

        return $highlights;
    }

    private function highlight(
        string $kind,
        string $date,
        ?string $at,
        ?float $value,
        ?string $unit,
        ?string $station,
        string $summary,
        string $source,
    ): array {
        return [
            'kind' => $kind, 'date' => $date, 'at' => $at, 'value' => $value, 'unit' => $unit,
            'stationCode' => $station, 'summary' => $summary, 'source' => $source,
        ];
    }

    private function uniqueStations(array $stations): array
    {
        $unique = [];
        foreach ($stations as $station) {
            $unique[$station['provider'].'|'.$station['code']] ??= $station;
        }

        return array_values($unique);
    }

    private function completeLiveSources(array $sources, ?array $municipality): array
    {
        $result = [];
        foreach ($sources as $source) {
            if (! is_array($source) || ! is_string($source['id'] ?? null) || ! is_string($source['status'] ?? null)) {
                throw new IntegrationException('Uma fonte meteorológica atual retornou um contrato inválido.');
            }
            if ($source['id'] === 'simepar' && ($municipality['uf'] ?? null) !== 'PR'
                && ! in_array($source['status'], ['available', 'not_applicable'], true)) {
                $source['status'] = 'not_applicable';
                $source['detail'] = 'A rede Simepar/IAT é regional e não atende o município desta gleba.';
            } elseif (! in_array($source['status'], ['available', 'not_applicable'], true)) {
                throw new IntegrationException(
                    'A fonte '.$source['name'].' não forneceu dados completos para a emissão do relatório.'
                );
            }
            $result[] = $source;
        }

        return $result;
    }

    private function assertDailyCoverage(array $daily, array $selection): void
    {
        $byDate = array_column($daily, null, 'date');
        $date = CarbonImmutable::parse($selection['fromDate'], 'UTC');
        $last = CarbonImmutable::parse($selection['toDate'], 'UTC');
        while ($date->lte($last)) {
            $day = $byDate[$date->toDateString()] ?? null;
            $wind = is_array($day)
                && (is_numeric($day['maxWindKmh'] ?? null) || is_numeric($day['maxGustKmh'] ?? null));
            if (! is_array($day) || ! is_numeric($day['rainMm'] ?? null)
                || ! is_numeric($day['minTempC'] ?? null) || ! is_numeric($day['maxTempC'] ?? null)
                || ! is_numeric($day['meanHumidityPct'] ?? null) || ! $wind) {
                throw new IntegrationException(
                    'O relatório completo exige chuva, temperatura, umidade e vento oficiais em todos os dias do período. A fonte INMET possui lacunas nesta consulta.',
                    409
                );
            }
            $date = $date->addDay();
        }
    }

    private function includesToday(array $selection): bool
    {
        $today = now('America/Sao_Paulo')->toDateString();

        return $selection['fromDate'] <= $today && $selection['toDate'] >= $today;
    }

    private function firmsOverlaps(array $selection): bool
    {
        $earliest = now('America/Sao_Paulo')->startOfDay()->subDays($this->firmsWindowDays() - 1)->toDateString();

        return $selection['toDate'] >= $earliest;
    }

    /** Dias que o snapshot FIRMS realmente cobre, limitados pelo teto configurado para relatórios. */
    private function firmsWindowDays(): int
    {
        $maximum = (int) config('services.firms.report_max_source_days', 31);
        if ($maximum < 1 || $maximum > 31) {
            throw new IntegrationException('Revise o limite temporal FIRMS para relatórios na configuração do backend.');
        }

        return max(1, min((int) config('services.firms.day_range', 1), $maximum));
    }

    private function fireRadius(): float
    {
        $radius = config('services.firms.report_radius_km', 5);
        if (! is_numeric($radius) || (float) $radius <= 0 || (float) $radius > 15) {
            throw new IntegrationException('Revise o raio FIRMS para relatórios na configuração do backend.');
        }

        return (float) $radius;
    }
}
