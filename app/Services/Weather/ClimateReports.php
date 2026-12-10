<?php

namespace App\Services\Weather;

use App\Exceptions\IntegrationException;
use App\Models\User;
use App\Services\Proagro\PlotCrops;
use App\Services\Proagro\Portfolio;
use App\Services\Proagro\PortfolioAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;

class ClimateReports
{
    public const CAVEAT = 'Indícios calculados sobre uma série modelada de grade, não medições na gleba. Não confirmam geada, alagamento, doença, dano, produtividade ou enquadramento no Proagro. Exigem análise técnica e evidência independente.';

    private const LABELS = [
        'frost' => 'Geada', 'waterlogging' => 'Encharcamento', 'wind' => 'Vento forte',
        'rain' => 'Chuva forte', 'drought' => 'Sequência de pouca chuva', 'disease' => 'Condição favorável a doenças',
    ];

    private const COLUMNS = [
        'id', 'user_id', 'operation_id', 'plot_id', 'geometry_hash', 'input_version', 'cache_key',
        'from_date', 'to_date', 'payload', 'payload_hash', 'series_hash', 'file_id', 'pdf_hash', 'created_at', 'updated_at',
    ];

    public function __construct(
        private WeatherAreas $areas,
        private WeatherArchive $archive,
        private WeatherArchiveData $data,
        private PortfolioAccess $access,
        private Portfolio $portfolio,
        private PlotCrops $crops,
        private ClimateScans $scans,
        private ClimateReportOfficialSources $officialSources,
        private ClimateReportSatellite $satellite,
    ) {}

    public function build(User $user, string $plotId, array $period, bool $prepareHistory = false): object
    {
        $context = $this->context($user, $plotId, $period, requireSource: false);
        if ($context['source'] === null && $prepareHistory) {
            $this->scans->ensurePlot($user, $context['operation']->id, $plotId, $period);
            $context = $this->context($user, $plotId, $period);
        }
        abort_if($context['source'] === null, 409, 'Consulte e conclua o histórico climático desta gleba para um período que cubra o relatório.');
        $key = hash('sha256', json_encode([$user->getKey(), $context['version'], $period, 'climate-report-v2-integrated'], JSON_THROW_ON_ERROR));
        $cached = DB::table('climate_occurrence_reports')->where('cache_key', $key)->first(self::COLUMNS);
        if ($cached !== null) {
            $this->payload($cached);
            $this->assertCurrent($user, $cached);

            return $cached;
        }
        $snapshot = DB::table('climate_archive_snapshots')->where('id', $context['source']->snapshot_id)->first();
        abort_if($snapshot === null, 503, 'A série histórica salva está indisponível.');
        $sourcePeriod = $this->data->period($snapshot->from_date, $snapshot->to_date);
        $model = $this->archive->validate($snapshot, $sourcePeriod);
        $days = array_values(array_filter($model['days'], fn (array $day): bool => $day['date'] >= $period['fromDate'] && $day['date'] <= $period['toDate']));
        $series = $this->data->encode($days, $model['timezone'], $model['utcOffsetSeconds']);
        unset($model, $days);
        $model = $this->data->read($series, $period);
        if ($model['missingDays'] > 0 || $model['daysWithMissingVariables'] > 0) {
            throw new IntegrationException(
                'O relatório completo exige temperatura e chuva utilizáveis em todos os dias do período. Refaça a consulta climática antes da emissão.',
                409
            );
        }
        $area = $this->areas->one($user, 'proagro-'.$plotId);
        $satellite = $this->satellite->build($user, 'proagro-'.$plotId, [
            'fromDate' => $period['fromDate'], 'toDate' => $period['toDate'],
        ]);
        $official = $this->officialSources->build($user, 'proagro-'.$plotId, $period);
        $id = (string) Str::uuid();
        $payload = $this->makePayload($user, $id, $context, $area, $model, $period, $official, $satellite);
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        DB::transaction(function () use ($user, $plotId, $period, $context, $key, $id, $json, $series): void {
            $current = $this->context($user, $plotId, $period, true);
            abort_unless(hash_equals($context['version'], $current['version']), 409, 'Os dados da gleba mudaram. Atualize o relatório.');
            // O bloqueio do ator serializa a criação da mesma chave de cache.
            if (DB::table('climate_occurrence_reports')->where('cache_key', $key)->exists()) {
                return;
            }
            DB::table('climate_occurrence_reports')->insert([
                'id' => $id, 'user_id' => $user->getKey(), 'operation_id' => $context['operation']->id, 'plot_id' => $plotId,
                'geometry_hash' => hash('sha256', $context['plot']->geometry_wkt), 'input_version' => $context['version'], 'cache_key' => $key,
                'from_date' => $period['fromDate'], 'to_date' => $period['toDate'],
                'payload' => $json, 'payload_hash' => hash('sha256', $json),
                'series_payload' => $series, 'series_hash' => hash('sha256', $series),
                'created_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        });
        $stored = DB::table('climate_occurrence_reports')->where('cache_key', $key)->first(self::COLUMNS);
        abort_if($stored === null, 503, 'O banco não confirmou a persistência do relatório.');
        $this->assertCurrent($user, $stored);

        return $stored;
    }

    public function record(User $user, string $id): object
    {
        $row = DB::table('climate_occurrence_reports')->where('user_id', $user->getKey())->where('id', $id)->first(self::COLUMNS);
        abort_if($row === null, 404, 'Relatório não encontrado para esta conta.');
        $this->assertCurrent($user, $row);
        $this->payload($row);

        return $row;
    }

    public function assertCurrent(User $user, object $row, bool $lock = false): void
    {
        abort_unless((string) $row->user_id === (string) $user->getKey(), 404, 'Relatório não encontrado para esta conta.');
        $context = $this->context($user, $row->plot_id, $this->data->period($row->from_date, $row->to_date), $lock);
        abort_unless(hash_equals($row->input_version, $context['version']), 409, 'A operação, a gleba ou a consulta histórica mudou. Atualize o relatório antes de continuar.');
    }

    public function payload(object $row): array
    {
        if (! hash_equals($row->payload_hash, hash('sha256', $row->payload))) {
            Log::error('Integridade do relatório climático inválida.', ['stage' => 'report_hash']);
            throw new IntegrationException('O relatório salvo está inconsistente. Não foi emitido um PDF.');
        }
        try {
            $payload = json_decode($row->payload, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new IntegrationException('O relatório salvo possui um formato inválido.');
        }
        if (! is_array($payload) || ($payload['reportId'] ?? null) !== $row->id
            || ($payload['area']['id'] ?? null) !== 'proagro-'.$row->plot_id
            || ($payload['temporal']['fromDate'] ?? null) !== $row->from_date || ($payload['temporal']['toDate'] ?? null) !== $row->to_date) {
            throw new IntegrationException('A identidade do relatório salvo está inconsistente.');
        }

        return $payload;
    }

    public function series(object $row): array
    {
        $series = DB::table('climate_occurrence_reports')->where('id', $row->id)->value('series_payload');
        if (! is_string($series) || ! hash_equals($row->series_hash, hash('sha256', $series))) {
            Log::error('Integridade da série do relatório climático inválida.', ['stage' => 'report_series_hash']);
            throw new IntegrationException('A série diária arquivada está inconsistente.');
        }

        return $this->data->read($series, $this->data->period($row->from_date, $row->to_date));
    }

    public function daily(User $user, string $id, int $offset, int $limit): array
    {
        $row = $this->record($user, $id);
        $payload = $this->payload($row);
        $period = $this->data->period($row->from_date, $row->to_date);
        $model = $this->series($row);
        $items = $this->dailyItems(
            $model['days'], $period, $offset, $limit,
            $payload['officialObservations'] ?? [], $payload['satellite'] ?? [],
        );
        $this->assertCurrent($user, $row);

        return [
            'reportId' => $id, 'items' => $items, 'total' => $period['requestedDays'],
            'nextOffset' => $offset + count($items) < $period['requestedDays'] ? $offset + count($items) : null,
        ];
    }

    public function documents(User $user, string $operationId, string $plotId): array
    {
        $this->actor($user);
        $plot = DB::table('proagro_plots as plot')->join('proagro_operations as operation', 'operation.id', '=', 'plot.operation_id')
            ->where('plot.id', $plotId)->where('operation.id', $operationId)->where('operation.imported_by', $user->getKey())->first(['plot.geometry_wkt']);
        abort_if($plot === null, 404, 'Gleba não encontrada para esta conta.');
        $rows = DB::table('climate_occurrence_reports as report')->join('stored_files as file', 'file.id', '=', 'report.file_id')
            ->where('report.user_id', $user->getKey())->where('report.operation_id', $operationId)->where('report.plot_id', $plotId)
            ->whereNull('file.deleted_at')->orderByDesc('file.created_at')->orderBy('file.id')->limit(51)
            ->get(['file.id', 'file.name', 'file.created_at', 'report.id as report_id', 'report.from_date', 'report.to_date', 'report.geometry_hash']);

        return [
            'status' => 'ok', 'hasMore' => $rows->count() > 50,
            'documents' => $rows->take(50)->map(fn (object $row): array => [
                'fileId' => $row->id, 'reportId' => $row->report_id, 'name' => $row->name, 'createdAt' => $this->iso($row->created_at),
                'periodFrom' => $row->from_date, 'periodTo' => $row->to_date,
                'geometryMatches' => hash_equals($row->geometry_hash, hash('sha256', $plot->geometry_wkt)),
            ])->all(),
        ];
    }

    private function actor(User $user, bool $lock = false): User
    {
        $actor = $lock ? $this->access->lockImporter($user) : User::query()->findOrFail($user->getKey());
        abort_unless($actor->isAccountReady() && $actor->role !== 'superadmin', 403, 'Perfil sem acesso ao relatório operacional.');
        abort_unless($actor->role === $user->role, 409, 'O perfil da conta mudou. Atualize a sessão.');

        return $actor;
    }

    public function savedSeries(User $user, string $plotId, array $period): ?array
    {
        $context = $this->context($user, $plotId, $period, requireSource: false);
        if ($context['source'] === null) {
            return null;
        }
        $snapshot = DB::table('climate_archive_snapshots')->where('id', $context['source']->snapshot_id)->first();
        abort_if($snapshot === null, 503, 'A série histórica salva está indisponível.');
        $model = $this->archive->validate($snapshot, $this->data->period($snapshot->from_date, $snapshot->to_date));

        return [
            'version' => $context['version'], 'timezone' => $model['timezone'], 'sourceModel' => $snapshot->source_model,
            'snapshotId' => $snapshot->id, 'integrityHash' => $snapshot->integrity_hash,
            'retrievedAt' => CarbonImmutable::parse($snapshot->retrieved_at, 'UTC')->toISOString(),
            'point' => ['lat' => (float) $snapshot->requested_latitude, 'lng' => (float) $snapshot->requested_longitude],
            'days' => array_values(array_filter($model['days'], fn (array $day): bool => $day['date'] >= $period['fromDate'] && $day['date'] <= $period['toDate'])),
        ];
    }

    private function context(User $user, string $plotId, array $period, bool $lock = false, bool $requireSource = true): array
    {
        $actor = $this->actor($user, $lock);
        $plotQuery = DB::table('proagro_plots')->where('id', $plotId);
        $plot = ($lock ? $plotQuery->lockForUpdate() : $plotQuery)->first(['id', 'operation_id', 'num_gleba', 'geometry_wkt']);
        abort_if($plot === null, 404, 'Gleba não encontrada para esta conta.');
        $operationQuery = DB::table('proagro_operations')->where('id', $plot->operation_id)->where('imported_by', $user->getKey());
        $operation = ($lock ? $operationQuery->lockForUpdate() : $operationQuery)->first([
            'id', 'ref_bacen', 'central', 'cooperativa_codigo', 'cooperativa_nome', 'associado_nome', 'cpf_cnpj',
            'cultura', 'cidade', 'uf', 'valor_contratado', 'area_financiada', 'data_inicio_plantio', 'data_final_plantio',
            'data_vencimento', 'ciclo_cultivar', 'status', 'updated_at',
        ]);
        abort_if($operation === null, 404, 'Gleba não encontrada para esta conta.');
        $source = DB::table('climate_scan_job_plots as result')->join('climate_scan_jobs as job', 'job.id', '=', 'result.job_id')
            ->join('climate_archive_snapshots as snapshot', 'snapshot.id', '=', 'result.snapshot_id')
            ->where('job.created_by', $user->getKey())->where('job.operation_id', $operation->id)->where('result.operation_id', $operation->id)->where('result.plot_id', $plotId)
            ->whereIn('result.status', ['completed', 'partial'])->where('job.from_date', '<=', $period['fromDate'])->where('job.to_date', '>=', $period['toDate'])
            ->orderByDesc('result.updated_at')->orderByDesc('job.id')->first([
                'result.job_id', 'result.snapshot_id', 'result.geometry_hash', 'result.updated_at', 'result.status', 'result.attempts', 'result.error_message',
                'job.from_date', 'job.to_date', 'job.created_at', 'snapshot.source_model', 'snapshot.integrity_hash', 'snapshot.retrieved_at', 'snapshot.missing_days', 'snapshot.missing_variables',
            ]);
        abort_if($source === null && $requireSource, 409, 'O histórico salvo desta gleba não cobre mais o período do relatório. Gere o relatório novamente para atualizar o histórico antes de continuar.');
        abort_unless($source === null || (is_string($plot->geometry_wkt) && hash_equals($source->geometry_hash, hash('sha256', $plot->geometry_wkt))),
            409, 'A geometria da gleba mudou desde a consulta histórica. Processe o histórico novamente.');
        $crop = $this->crops->effectiveOn($plotId, $period['toDate'], $operation->cultura);
        $version = hash('sha256', json_encode([$actor->role, $actor->owner_id, $plot, $operation, $source, $crop], JSON_THROW_ON_ERROR));

        return compact('plot', 'operation', 'source', 'crop', 'version');
    }

    private function dailyItems(
        array $days,
        array $period,
        int $offset,
        int $limit,
        array $official = [],
        array $satellite = [],
    ): array {
        $byDate = array_column($days, null, 'date');
        $officialByDate = array_column($official['daily'] ?? [], null, 'date');
        $scenesByDate = [];
        foreach ($satellite['scenes'] ?? [] as $scene) {
            $date = substr((string) ($scene['acquired'] ?? ''), 0, 10);
            if ($date !== '') {
                $scenesByDate[$date] ??= $scene;
            }
        }
        $items = [];
        $first = CarbonImmutable::parse($period['fromDate'], 'UTC');
        for ($index = $offset; $index < min($offset + $limit, $period['requestedDays']); $index++) {
            $date = $first->addDays($index)->toDateString();
            $observation = $officialByDate[$date] ?? null;
            $scene = $scenesByDate[$date] ?? null;
            $items[$date] = [
                'date' => $date,
                'weather' => isset($byDate[$date]) ? $this->weather($byDate[$date]) : null,
                'officialRain' => is_array($observation) && is_numeric($observation['rainMm'] ?? null) ? [
                    'mm' => (float) $observation['rainMm'],
                    'stationLabel' => (string) ($observation['stationCode'] ?? 'estação oficial próxima'),
                    'hoursWithData' => is_numeric($observation['rainHoursWithData'] ?? null)
                        ? (int) $observation['rainHoursWithData'] : null,
                ] : null,
                'scene' => is_array($scene) ? [
                    'sceneId' => $scene['id'], 'acquired' => $scene['acquired'],
                    'cloudCover' => $scene['cloud_cover'], 'itemType' => $scene['itemType'],
                    'queryId' => $scene['queryId'] ?? null,
                ] : null,
                'findings' => [],
            ];
        }
        foreach ($this->data->iterateFindings($days) as $finding) {
            if (isset($items[$finding['date']])) {
                $items[$finding['date']]['findings'][] = [
                    'kind' => 'indicator', 'title' => $finding['title'], 'detail' => $finding['detail'],
                    'potentialImpact' => self::CAVEAT, 'source' => 'Regra do histórico modelado persistido',
                ];
            }
        }
        foreach ($items as &$item) {
            if ($item['findings'] === []) {
                $available = $item['weather'] !== null;
                $item['findings'][] = [
                    'kind' => $available ? 'indicator' : 'observed',
                    'title' => $available ? 'Sem indicador climático acima dos limiares' : 'Dados climáticos indisponíveis',
                    'detail' => $available
                        ? 'Nenhum dos indicadores configurados atingiu o respectivo limiar nesta data.'
                        : 'A série modelada não forneceu as variáveis mínimas para avaliar esta data.',
                    'potentialImpact' => $available ? 'Nenhuma prioridade climática calculada para esta data.' : self::CAVEAT,
                    'source' => 'Série climática modelada persistida',
                ];
            }
        }
        unset($item);

        return array_values($items);
    }

    private function weather(array $day): ?array
    {
        if ($day['rainMm'] === null || $day['minTemp'] === null || $day['maxTemp'] === null) {
            return null;
        }

        return [
            'rainMm' => $day['rainMm'], 'minTemp' => $day['minTemp'], 'maxTemp' => $day['maxTemp'], 'maxWindKmh' => $day['maxWindKmh'],
            'precipitationHours' => $day['precipitationHours'],
            'humidity' => null, 'cloudCover' => null, 'pressure' => null,
        ];
    }

    private function makePayload(
        User $user,
        string $id,
        array $context,
        array $area,
        array $model,
        array $period,
        array $official,
        array $satellite,
    ): array {
        ['operation' => $operation, 'plot' => $plot, 'source' => $source, 'crop' => $crop] = $context;
        $counts = array_fill_keys(array_keys(self::LABELS), 0);
        $categoryFindings = array_fill_keys(array_keys(self::LABELS), []);
        $examples = ['critical' => [], 'high' => [], 'medium' => [], 'low' => []];
        foreach ($this->data->iterateFindings($model['days']) as $finding) {
            $counts[$finding['category']]++;
            $categoryFindings[$finding['category']][] = $finding;
            $examples[$finding['severity']][] = $finding;
            if (count($examples[$finding['severity']]) > 100) {
                array_shift($examples[$finding['severity']]);
            }
        }
        $evidence = array_slice(array_merge(...array_map('array_reverse', array_values($examples))), 0, 100);
        $total = array_sum($counts);
        $available = $period['requestedDays'] - $model['missingDays'];
        $generated = now('UTC')->toISOString();
        $provider = str_starts_with($source->source_model, 'open-meteo-') ? 'Open-Meteo' : $source->source_model;
        $sourceName = $provider.' / série modelada persistida';
        $note = "{$total} indício(s) calculado(s) no período completo; a síntese apresenta até 100 evidências, priorizadas por severidade e data mais recente. Os registros diários completos são paginados no sistema.";
        $occurrences = [];
        $scoreBreakdown = [];
        $overallScore = 0;
        $overallSeverity = 'low';
        $severityOrder = ['low' => 0, 'moderate' => 1, 'high' => 2, 'critical' => 3];
        foreach (self::LABELS as $category => $label) {
            $evaluation = $this->evaluateCategory(
                $category, $categoryFindings[$category], $model['days'], $official['daily'], $period['requestedDays']
            );
            $overallScore = max($overallScore, $evaluation['score']);
            if ($severityOrder[$evaluation['severity']] > $severityOrder[$overallSeverity]) {
                $overallSeverity = $evaluation['severity'];
            }
            $scoreBreakdown[] = [
                'id' => $category, 'label' => $label, 'score' => $evaluation['score'],
                'source' => $evaluation['officialDates'] === []
                    ? $sourceName : $sourceName.' + estação oficial INMET',
            ];
            $occurrences[] = [
                'id' => $category, 'title' => $label, 'icon' => 'solar:cloud-bold-duotone',
                'severity' => $evaluation['severity'], 'score' => $evaluation['score'],
                'status' => $evaluation['officialDates'] === [] ? 'watch' : 'observed',
                'window' => $period['fromDate'].' a '.$period['toDate'], 'evidence' => $evaluation['evidence'],
                'recommendation' => $evaluation['score'] > 0
                    ? 'Conferir as datas e evidências relacionadas antes de qualquer decisão operacional.'
                    : 'Manter o acompanhamento; nenhum limiar configurado foi atingido no período.',
                'source' => $evaluation['officialDates'] === [] ? $sourceName : $sourceName.' + estação oficial INMET',
                'affectedVector' => ['id' => $area['id'], 'name' => $area['name']],
                'evaluation' => [
                    'state' => 'evaluated',
                    'reason' => 'Índice de prioridade calculado sobre a cobertura climática completa e as observações oficiais disponíveis.',
                    'label' => null,
                ],
                'evidenceDates' => $evaluation['dates'],
            ];
        }
        $sourceQuery = DB::table('climate_archive_findings')->where('snapshot_id', $source->snapshot_id);
        $sourceCount = (clone $sourceQuery)->count();
        $sourceFindings = $sourceQuery->orderByDesc('date')->orderBy('id')->limit(20)->get(['date', 'category', 'severity', 'title', 'detail'])
            ->map(fn (object $finding): array => (array) $finding)->all();

        return [
            'reportId' => $id, 'generatedAt' => $generated, 'validUntil' => $generated,
            'area' => [
                'id' => $area['id'], 'name' => $area['name'], 'fieldType' => 'Gleba importada', 'description' => null,
                'geometry' => $area['geometry'], 'geometryFingerprint' => hash('sha256', $plot->geometry_wkt),
                'lat' => $area['area']['latitude'], 'lon' => $area['area']['longitude'], 'crop' => $crop['crop'],
                'plantingDate' => $operation->data_inicio_plantio, 'location' => ['name' => $operation->cidade, 'state' => $operation->uf, 'country' => 'Brasil'],
            ],
            'banking' => [
                'linked' => true, 'profileRole' => $user->role, 'refBacen' => $operation->ref_bacen, 'category' => 'cvale_proagro', 'plotNumber' => $plot->num_gleba,
                'operation' => [
                    'id' => $operation->id, 'refBacen' => $operation->ref_bacen, 'category' => 'cvale_proagro', 'central' => $operation->central,
                    'cooperativeCode' => $operation->cooperativa_codigo, 'cooperativeName' => $operation->cooperativa_nome, 'associateName' => $operation->associado_nome,
                    'documentMasked' => $this->portfolio->maskDocument(preg_replace('/\D/', '', $operation->cpf_cnpj ?? '')),
                    'crop' => $operation->cultura ?? '', 'city' => $operation->cidade, 'state' => $operation->uf,
                    'contractedValue' => $this->number($operation->valor_contratado, true), 'financedArea' => $this->number($operation->area_financiada),
                    'plantingStart' => $operation->data_inicio_plantio, 'plantingEnd' => $operation->data_final_plantio, 'dueDate' => $operation->data_vencimento,
                    'cultivarCycle' => $operation->ciclo_cultivar, 'status' => $operation->status, 'updatedAt' => $this->iso($operation->updated_at),
                ],
                'dataQuality' => [
                    'status' => 'attention', 'checks' => [['key' => 'geometry', 'label' => 'Geometria compatível com o histórico salvo', 'ok' => true]],
                    'warnings' => [['key' => 'declared-crop', 'label' => 'Cultura e datas são declarações cadastrais, não comprovação do estágio da lavoura.']],
                ],
                'events' => [],
            ],
            'summary' => [
                'executiveSummary' => "Síntese integrada: {$available} de {$period['requestedDays']} dia(s) climáticos, "
                    .count($official['daily']).' dia(s) com observação oficial e '.count($satellite['ndvi']['readings'])
                    ." leitura(s) NDVI utilizável(is); {$total} indício(s) modelado(s). Não é conclusão pericial.",
                'confidenceNote' => $note.' As observações de estação e as cenas orbitais são evidências independentes, com as limitações descritas nas fontes.',
                'temporalComparison' => 'Comparação entre série climática modelada, estação oficial próxima e cenas Sentinel-2 sobre a geometria da gleba.',
                'aiGenerated' => false,
            ],
            'technicalAssessment' => [
                'classification' => $overallScore >= 75 ? 'EVIDÊNCIA MODERADA' : 'EVIDÊNCIA FRACA',
                'confidence' => 'moderada',
                'confidenceReasons' => [
                    'A série climática, a estação oficial e o NDVI foram adquiridos e persistidos para a mesma gleba e período.',
                    'A prioridade indica necessidade de verificação; não representa probabilidade de dano ou enquadramento no Proagro.',
                ],
                'supportingEvidence' => [
                    "{$total} indício(s) pelas regras do histórico modelado.",
                    count($official['daily']).' dia(s) com medições da estação oficial.',
                    count($satellite['ndvi']['readings']).' leitura(s) NDVI com ao menos 50% da gleba válida.',
                ],
                'contradictingEvidence' => [],
                'dataGaps' => [],
                'scoreBreakdown' => $scoreBreakdown,
            ],
            'temporal' => [
                ...$period, 'sampleCount' => $available, 'weatherSampleCount' => $available,
                'methodology' => 'Série modelada salva e conferida por SHA-256; calendário e lacunas preservados. '.self::CAVEAT,
                'comparison' => $note,
                'historicalSamples' => array_map(function (array $day) use ($satellite): array {
                    $scene = current(array_filter(
                        $satellite['scenes'],
                        fn (array $candidate): bool => str_starts_with($candidate['acquired'], $day['date'])
                    ));

                    return [
                        'date' => $day['date'],
                        'satellite' => is_array($scene) ? [
                            'sceneId' => $scene['id'], 'acquired' => $scene['acquired'],
                            'cloudCover' => $scene['cloud_cover'], 'itemType' => $scene['itemType'],
                        ] : null,
                        'weather' => $this->weather($day),
                    ];
                }, $model['days']),
            ],
            'climateEvidence' => [
                'historicalProvider' => $sourceName, 'historicalModel' => $source->source_model,
                'coverageFrom' => $period['fromDate'], 'coverageTo' => $period['toDate'], 'requestedDays' => $period['requestedDays'], 'availableDays' => $available,
                'fallbackOccurred' => false, 'fallbackReason' => null, 'caveat' => self::CAVEAT,
                'inmet' => [
                    'catalogConfigured' => true,
                    'station' => isset($official['stations'][0]) ? [
                        'code' => $official['stations'][0]['code'], 'name' => $official['stations'][0]['name'],
                        'distanceKm' => $official['stations'][0]['distanceKm'],
                    ] : null,
                    'error' => null,
                ],
                'climateScan' => [
                    'status' => 'available', 'error' => null, 'matchesReportPeriod' => $source->from_date === $period['fromDate'] && $source->to_date === $period['toDate'],
                    'report' => [
                        'jobId' => $source->job_id, 'operationId' => $operation->id, 'plotId' => $plot->id,
                        'fromDate' => $source->from_date, 'toDate' => $source->to_date, 'createdAt' => $this->iso($source->created_at), 'updatedAt' => $this->iso($source->updated_at),
                        'version' => hash('sha256', $source->snapshot_id.'|'.$source->status.'|'.$source->updated_at),
                        'status' => $source->status, 'attempts' => (int) $source->attempts, 'missingDays' => (int) $source->missing_days,
                        'daysWithMissingVariables' => (int) $source->missing_variables, 'totalFindings' => $sourceCount, 'findings' => $sourceFindings, 'errorMessage' => $source->error_message,
                    ],
                ],
            ],
            'overallSeverity' => $overallSeverity, 'overallScore' => $overallScore, 'occurrences' => $occurrences,
            'dailyFindings' => $this->dailyItems($model['days'], $period, 0, 100, $official, $satellite),
            'dailyPagination' => ['total' => $period['requestedDays'], 'pageSize' => 100],
            'evidenceSummary' => ['total' => $total, 'categoryTotals' => $counts, 'shown' => count($evidence), 'selection' => $note],
            'pdfEvidence' => $evidence,
            'periodEvents' => array_map(fn (array $finding): array => [
                'id' => $finding['date'].'-'.$finding['category'], 'type' => $finding['category'], 'typeLabel' => $finding['title'],
                'startDate' => $finding['date'], 'endDate' => null, 'severity' => $finding['severity'] === 'medium' ? 'moderate' : $finding['severity'],
                'score' => collect($occurrences)->firstWhere('id', $finding['category'])['score'],
                'title' => $finding['title'], 'detail' => $finding['detail'], 'confirmation' => 'modeled',
                'confirmationLabel' => 'série climática modelada', 'sourceLabel' => $sourceName, 'evidence' => [self::CAVEAT],
            ], $evidence),
            'satellite' => $this->satelliteAssessment($satellite),
            'sources' => [
                ['name' => $sourceName, 'status' => 'available', 'detail' => 'Snapshot climático persistido e validado por SHA-256.'],
                ['name' => 'INMET', 'status' => 'available', 'detail' => count($official['daily']).' dia(s) com observações oficiais utilizáveis.'],
                ['name' => 'Copernicus Sentinel-2', 'status' => 'available', 'detail' => count($satellite['ndvi']['readings']).' leitura(s) NDVI utilizável(is).'],
            ],
            'technicalSources' => array_merge([[
                'id' => 'historical-model', 'capability' => 'Histórico modelado', 'provider' => $provider,
                'status' => 'available',
                'coverage' => ['from' => $period['fromDate'], 'to' => $period['toDate']], 'detail' => 'Snapshot persistido e validado por SHA-256; sem nova consulta comercial.',
                'limitation' => self::CAVEAT, 'license' => null, 'attribution' => $provider, 'url' => null, 'retrievedAt' => $this->iso($source->retrieved_at),
            ]], $this->technicalSources($official, $satellite)),
            'traceability' => array_merge([[
                'datum' => 'Série histórica modelada', 'sourceId' => 'historical-model',
                'retrievedAt' => $this->iso($source->retrieved_at),
                'coverage' => ['from' => $period['fromDate'], 'to' => $period['toDate']],
                'reference' => $source->integrity_hash,
            ]], $this->sourceTraceability($official, $satellite)),
            'provenance' => ['snapshotId' => $source->snapshot_id, 'snapshotHash' => $source->integrity_hash, 'retrievedAt' => $this->iso($source->retrieved_at), 'timezone' => $model['timezone']],
            'officialObservations' => $official,
            'disclaimer' => self::CAVEAT.' A emissão integra dados modelados, observações oficiais, NASA FIRMS e Copernicus; disponibilidade não equivale a confirmação de dano.',
        ];
    }

    private function evaluateCategory(
        string $category,
        array $findings,
        array $days,
        array $officialDays,
        int $requestedDays,
    ): array {
        $weights = ['low' => 25, 'medium' => 50, 'high' => 75, 'critical' => 100];
        $severities = ['low' => 'low', 'medium' => 'moderate', 'high' => 'high', 'critical' => 'critical'];
        $peak = 'low';
        $peakWeight = 0;
        foreach ($findings as $finding) {
            $weight = $weights[$finding['severity']] ?? 0;
            if ($weight > $peakWeight) {
                $peakWeight = $weight;
                $peak = $finding['severity'];
            }
        }
        $score = min(100, $peakWeight + min(15, (int) round(count($findings) / max(1, $requestedDays) * 15)));
        $modeledDays = array_column($days, null, 'date');
        $officialMatches = array_values(array_filter(
            $officialDays,
            fn (array $day): bool => $this->officialMatch($category, $day)
        ));
        $evidence = [
            count($findings).' dia(s) atingiram o limiar modelado desta categoria.',
            'Prioridade de verificação: '.$score.'/100; índice operacional, não probabilidade de dano.',
        ];
        if ($officialMatches !== []) {
            $evidence[] = count($officialMatches).' dia(s) também atingiram o limiar em estação oficial próxima.';
        } else {
            $evidence[] = 'A estação oficial próxima não atingiu o mesmo limiar nas medições utilizáveis.';
        }
        $dates = [];
        foreach (array_slice($findings, 0, 20) as $finding) {
            $day = $modeledDays[$finding['date']] ?? null;
            $dates[] = [
                'date' => $finding['date'], 'basis' => 'weather', 'relation' => 'centroid_model',
                'relationLabel' => 'Grade climática no ponto representativo da gleba',
                'details' => [$finding['detail']],
                'weather' => is_array($day) ? $this->weather($day) : null,
                'scene' => null,
            ];
        }
        foreach (array_slice($officialMatches, 0, max(0, 20 - count($dates))) as $day) {
            $dates[] = [
                'date' => $day['date'], 'basis' => 'official', 'relation' => 'nearest_station',
                'relationLabel' => 'Estação oficial próxima',
                'details' => [$this->officialDetail($category, $day)],
                'weather' => null, 'scene' => null,
            ];
        }

        return [
            'score' => $score,
            'severity' => $score === 0 ? 'low' : ($severities[$peak] ?? 'low'),
            'evidence' => $evidence,
            'dates' => $dates,
            'officialDates' => array_column($officialMatches, 'date'),
        ];
    }

    private function officialMatch(string $category, array $day): bool
    {
        $rain = is_numeric($day['rainMm'] ?? null) ? (float) $day['rainMm'] : null;
        $temperature = is_numeric($day['minTempC'] ?? null) ? (float) $day['minTempC'] : null;
        $wind = max(
            is_numeric($day['maxWindKmh'] ?? null) ? (float) $day['maxWindKmh'] : 0,
            is_numeric($day['maxGustKmh'] ?? null) ? (float) $day['maxGustKmh'] : 0,
        );
        $humidity = is_numeric($day['meanHumidityPct'] ?? null) ? (float) $day['meanHumidityPct'] : null;

        return match ($category) {
            'frost' => $temperature !== null && $temperature <= 4,
            'waterlogging' => $rain !== null && $rain >= 50,
            'wind' => $wind >= 40,
            'rain' => $rain !== null && $rain >= 25,
            'drought' => $rain !== null && $rain <= 1,
            'disease' => $rain !== null && $rain >= 5 && $humidity !== null && $humidity >= 80,
            default => false,
        };
    }

    private function officialDetail(string $category, array $day): string
    {
        return match ($category) {
            'frost' => sprintf('Temperatura mínima oficial de %.1F °C.', $day['minTempC']),
            'waterlogging', 'rain' => sprintf('Chuva oficial diária de %.1F mm.', $day['rainMm']),
            'wind' => sprintf('Vento ou rajada oficial máxima de %.1F km/h.', max(
                (float) ($day['maxWindKmh'] ?? 0), (float) ($day['maxGustKmh'] ?? 0)
            )),
            'drought' => sprintf('Chuva oficial diária de %.1F mm.', $day['rainMm']),
            'disease' => sprintf(
                'Chuva oficial de %.1F mm e umidade média de %.1F%%.',
                $day['rainMm'], $day['meanHumidityPct']
            ),
            default => 'Observação oficial relacionada.',
        };
    }

    private function satelliteAssessment(array $satellite): array
    {
        $values = array_column($satellite['ndvi']['readings'], 'mean');
        $minimum = min($values);
        $maximum = max($values);
        $status = $maximum < 0.2 ? 'no_active_vegetation' : ($maximum < 0.35 ? 'low' : 'active');
        $labels = [
            'active' => 'Vegetação ativa detectada no período',
            'low' => 'Vigor baixo no período',
            'no_active_vegetation' => 'Sem vegetação ativa detectada no período',
        ];

        return [
            ...$satellite,
            'vigor' => [
                'status' => $status, 'label' => $labels[$status], 'peakNdvi' => $maximum,
                'minNdvi' => $minimum, 'readingCount' => count($values),
                'rangeLabel' => sprintf('NDVI entre %.2F e %.2F', $minimum, $maximum),
                'reviewSuggested' => $status !== 'active',
                'reviewReason' => $status === 'active' ? null : 'O NDVI utilizável permaneceu abaixo do limiar de vegetação ativa.',
            ],
            'coverage' => [
                'datesTotal' => count($satellite['scenes']),
                'datesClear' => count($satellite['ndvi']['readings']),
                'datesLost' => count($satellite['ndvi']['discardedDates']),
                'lostByClouds' => count($satellite['ndvi']['discardedDates']),
            ],
        ];
    }

    private function technicalSources(array $official, array $satellite): array
    {
        $sources = array_map(fn (array $source): array => [
            'id' => $source['id'], 'capability' => $source['name'], 'provider' => $source['provider'],
            'status' => $source['status'], 'coverage' => $source['coverage'], 'detail' => $source['detail'],
            'limitation' => $source['id'] === 'firms'
                ? 'Anomalia térmica do pixel; não confirma fogo ou dano na gleba.'
                : 'Medição pontual da estação ou aviso para uma área de cobertura.',
            'license' => null, 'attribution' => $source['provider'], 'url' => $source['sourceUrl'],
            'retrievedAt' => $official['retrievedAt'],
        ], $official['sources']);
        $sources[] = [
            'id' => 'copernicus-sentinel-2', 'capability' => 'NDVI orbital', 'provider' => 'Copernicus Sentinel-2 L2A',
            'status' => 'available',
            'coverage' => ['from' => $official['period']['fromDate'], 'to' => $official['period']['toDate']],
            'detail' => count($satellite['ndvi']['readings']).' leitura(s) com pelo menos 50% da gleba válida.',
            'limitation' => 'Nuvens e sombras podem descartar passagens; NDVI não diagnostica sozinho a causa de variação.',
            'license' => null, 'attribution' => 'European Union, Copernicus Sentinel-2',
            'url' => 'https://dataspace.copernicus.eu/', 'retrievedAt' => now('UTC')->toISOString(),
        ];

        return $sources;
    }

    private function sourceTraceability(array $official, array $satellite): array
    {
        $entries = array_map(fn (array $source): array => [
            'datum' => $source['name'], 'sourceId' => $source['id'], 'retrievedAt' => $official['retrievedAt'],
            'coverage' => $source['coverage'], 'reference' => null,
        ], $official['sources']);
        $entries[] = [
            'datum' => 'Cenas e série NDVI Sentinel-2 L2A', 'sourceId' => 'copernicus-sentinel-2',
            'retrievedAt' => now('UTC')->toISOString(),
            'coverage' => ['from' => $official['period']['fromDate'], 'to' => $official['period']['toDate']],
            'reference' => $satellite['evidenceScene']['id'],
        ];

        return $entries;
    }

    private function iso(string $value): string
    {
        return CarbonImmutable::parse($value, 'UTC')->toISOString();
    }

    private function number(mixed $value, bool $nullable = false): ?float
    {
        if ($value === null && $nullable) {
            return null;
        }
        $number = WeatherValues::number($value, 0, 1.0e15);
        if ($number === null) {
            throw new IntegrationException('Um valor cadastral da operação está inválido para o relatório.', 422);
        }

        return $number;
    }
}
