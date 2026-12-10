<?php

namespace App\Services\Weather;

use App\Models\User;
use App\Services\Proagro\AreaValidation;
use App\Services\Proagro\AreaValidationException;
use App\Services\Proagro\Geometry;
use App\Services\Proagro\OpenMeteoBudget;
use App\Services\Proagro\PortfolioAccess;
use App\Services\Proagro\WeatherForecastException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ClimateScans
{
    public const MAX_PLOTS = 500;

    public const PORTFOLIO_MESSAGE = 'O processamento da carteira inteira não está habilitado. Consulte por operação ou por gleba.';

    public function __construct(
        private WeatherArchive $archive,
        private WeatherArchiveData $data,
        private OpenMeteoBudget $budget,
        private PortfolioAccess $access,
        private Geometry $geometry,
        private AreaValidation $validation,
    ) {}

    public function lookup(User $user, ?string $operationId, array $numbers, array $page, bool $detail, bool $latestForOperation = false): array
    {
        $this->actor($user);
        $settings = $this->budget->settings();
        $job = null;
        $notice = null;
        if ($operationId !== null) {
            $this->operation($user, $operationId);
            $query = DB::table('climate_scan_jobs')->where('created_by', $user->getKey())->where('operation_id', $operationId);
            if (! $latestForOperation) {
                $query->where('selection_hash', $this->selectionHash($operationId, $numbers));
            }
            $stored = $query->orderByDesc('created_at')->orderByDesc('id')->first();
            if ($stored !== null && ! $this->selectionMatches($stored)) {
                $notice = 'Uma gleba foi alterada ou removida. Inicie outra consulta para a geometria atual.';
            } elseif ($stored !== null) {
                $job = $this->job($user, $stored->id);
            }
        }

        return [
            'job' => $job === null ? null : $this->progress($job),
            'previousJobNotice' => $notice,
            'portfolioProcessing' => ['enabled' => false, 'message' => self::PORTFOLIO_MESSAGE],
            'archiveProcessing' => [
                'enabled' => $settings !== null,
                'availability' => 'not_checked',
                'message' => $settings === null ? 'O histórico comercial não está habilitado no servidor.' : null,
            ],
            ...($detail ? ['detail' => $job === null ? null : $this->detail($user, $job->id, $page)] : []),
        ];
    }

    public function create(User $user, ?string $operationId, array $numbers, string $from, string $to): array
    {
        $this->actor($user);
        if ($operationId === null) {
            throw new WeatherForecastException(self::PORTFOLIO_MESSAGE);
        }
        $period = $this->data->period($from, $to);
        $settings = $this->budget->settings();
        if ($settings === null) {
            throw new WeatherForecastException('O histórico comercial não está habilitado no servidor.');
        }
        $this->archive->assertSupportedPeriod($settings, $period);
        $id = DB::transaction(function () use ($user, $operationId, $numbers, $period): string {
            $this->access->lockImporter($user);
            $this->operation($user, $operationId, true);
            $query = DB::table('proagro_plots')->where('operation_id', $operationId);
            if ($numbers !== []) {
                $query->whereIn('num_gleba', $numbers);
            }
            $size = (clone $query)->selectRaw('COUNT(*) as total, COALESCE(SUM(LENGTH(geometry_wkt)), 0) as bytes')->first();
            abort_if((int) $size->total > self::MAX_PLOTS || (int) $size->bytes > 8 * 1024 * 1024,
                422, 'A seleção excede 500 glebas ou 8 MiB de geometrias. Reduza a seleção.');
            $plots = $query->orderBy('id')->limit(self::MAX_PLOTS + 1)->get(['id', 'geometry_wkt', 'num_gleba']);
            abort_if($plots->isEmpty() || ($numbers !== [] && $plots->count() !== count($numbers)),
                404, 'Uma ou mais glebas não foram encontradas nesta operação.');
            abort_if($plots->count() > self::MAX_PLOTS, 422, 'Selecione até 500 glebas por consulta histórica.');
            $id = (string) Str::uuid();
            $now = now('UTC')->format('Y-m-d H:i:s.u');
            DB::table('climate_scan_jobs')->insert([
                'id' => $id, 'created_by' => $user->getKey(), 'operation_id' => $operationId,
                'plot_numbers' => json_encode($numbers, JSON_THROW_ON_ERROR),
                'selection_hash' => $this->selectionHash($operationId, $numbers),
                'from_date' => $period['fromDate'], 'to_date' => $period['toDate'], 'total_plots' => $plots->count(),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($plots as $plot) {
                DB::table('climate_scan_job_plots')->insert([
                    'job_id' => $id, 'plot_id' => $plot->id, 'operation_id' => $operationId,
                    'geometry_hash' => hash('sha256', $plot->geometry_wkt), 'status' => 'pending',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            return $id;
        });

        return ['job' => $this->progress($this->job($user, $id))];
    }

    public function process(User $user, string $id): array
    {
        $job = $this->job($user, $id);
        $settings = $this->budget->settings();
        if ($settings === null) {
            throw new WeatherForecastException('O histórico comercial não está habilitado no servidor.');
        }
        $period = $this->data->period($job->from_date, $job->to_date);
        $this->archive->assertSupportedPeriod($settings, $period);
        $lock = Cache::lock('climate:scan:'.$id, 150);
        if (! $lock->get()) {
            throw new WeatherForecastException('Esta consulta histórica já está em processamento.', retryAfterSeconds: 5);
        }
        $lease = (string) Str::uuid();
        $retryAt = null;
        try {
            $claimed = DB::transaction(function () use ($user, $id, $lease): array {
                $this->access->lockImporter($user);
                $this->job($user, $id, true);
                DB::table('climate_scan_job_plots')->where('job_id', $id)->where('status', 'running')
                    ->where('leased_at', '<=', now('UTC')->subMinutes(3))
                    ->update(['status' => 'pending', 'lease_token' => null, 'leased_at' => null, 'updated_at' => now('UTC')]);
                $rows = DB::table('climate_scan_job_plots')->where('job_id', $id)->where('status', 'pending')
                    ->orderBy('plot_id')->limit(3)->get()->all();
                if ($rows !== []) {
                    DB::table('climate_scan_job_plots')->where('job_id', $id)->whereIn('plot_id', array_column($rows, 'plot_id'))
                        ->update([
                            'status' => 'running', 'lease_token' => $lease, 'leased_at' => now('UTC'),
                            'attempts' => DB::raw('attempts + 1'), 'updated_at' => now('UTC'),
                        ]);
                }

                return $rows;
            });
            foreach ($claimed as $row) {
                try {
                    $this->job($user, $id);
                    $plot = DB::table('proagro_plots')->where('id', $row->plot_id)->where('operation_id', $row->operation_id)->first();
                    abort_if($plot === null, 409, 'Uma gleba foi removida durante a consulta.');
                    if ($this->geometry->parse($plot->geometry_wkt) === null) {
                        $this->finish($user, $row, $lease, 'skipped', null, 'Geometria da gleba ausente ou inválida.');

                        continue;
                    }
                    $point = $this->validation->representativePoint($plot->geometry_wkt);
                    $this->job($user, $id);
                    $partialSnapshots = DB::table('climate_scan_job_plots')->where('job_id', $id)->where('status', 'partial')
                        ->whereNotNull('snapshot_id')->pluck('snapshot_id')->all();
                    $snapshot = $this->archive->snapshot($settings, $point, $period, $partialSnapshots);
                    $partial = $snapshot->missing_days > 0 || $snapshot->missing_variables > 0;
                    $message = $partial
                        ? "Série incompleta: {$snapshot->missing_days} dia(s) ausente(s) e {$snapshot->missing_variables} dia(s) com variáveis faltantes."
                        : null;
                    $this->finish($user, $row, $lease, $partial ? 'partial' : 'completed', $snapshot->id, $message);
                } catch (AreaValidationException|WeatherForecastException $error) {
                    if ($error->status === 429) {
                        $retryAt = now('UTC')->addSeconds($error->retryAfterSeconds)->toISOString();
                        $this->finish($user, $row, $lease, 'pending', null, $error->getMessage());

                        break;
                    }
                    $this->finish($user, $row, $lease, $error instanceof AreaValidationException && $error->status === 422 ? 'skipped' : 'failed',
                        null, $error->getMessage());
                }
            }

            if ($claimed === []) {
                $leasedAt = DB::table('climate_scan_job_plots')->where('job_id', $id)->where('status', 'running')->min('leased_at');
                if ($leasedAt !== null) {
                    $retryAt = CarbonImmutable::parse($leasedAt, 'UTC')->addMinutes(3)->toISOString();
                }
            }
        } finally {
            try {
                DB::table('climate_scan_job_plots')->where('job_id', $id)->where('lease_token', $lease)->where('status', 'running')
                    ->update(['status' => 'pending', 'lease_token' => null, 'leased_at' => null, 'updated_at' => now('UTC')]);
            } finally {
                $lock->release();
            }
        }

        return ['job' => $this->progress($this->job($user, $id)), 'retryAt' => $retryAt, 'claimed' => count($claimed)];
    }

    public function ensurePlot(User $user, string $operationId, string $plotId, array $period): void
    {
        $this->actor($user);
        $settings = $this->budget->settings();
        if ($settings === null) {
            abort(409, 'Não há histórico salvo desta gleba que cubra todo o período selecionado. A consulta automática está desabilitada neste ambiente. Selecione um período com histórico salvo ou solicite a habilitação da consulta ao administrador.');
        }
        $this->archive->assertSupportedPeriod($settings, $period);
        $id = DB::transaction(function () use ($user, $operationId, $plotId, $period): string {
            $this->access->lockImporter($user);
            $this->operation($user, $operationId, true);
            $plot = DB::table('proagro_plots')->where('id', $plotId)->where('operation_id', $operationId)
                ->lockForUpdate()->first(['id', 'num_gleba', 'geometry_wkt']);
            abort_if($plot === null, 404, 'A gleba não foi encontrada nesta operação.');
            $id = (string) Str::uuid();
            $now = now('UTC')->format('Y-m-d H:i:s.u');
            DB::table('climate_scan_jobs')->insert([
                'id' => $id, 'created_by' => $user->getKey(), 'operation_id' => $operationId,
                'plot_numbers' => json_encode([(string) $plot->num_gleba], JSON_THROW_ON_ERROR),
                'selection_hash' => $this->selectionHash($operationId, [(string) $plot->num_gleba]),
                'from_date' => $period['fromDate'], 'to_date' => $period['toDate'], 'total_plots' => 1,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('climate_scan_job_plots')->insert([
                'job_id' => $id, 'plot_id' => $plot->id, 'operation_id' => $operationId,
                'geometry_hash' => hash('sha256', $plot->geometry_wkt), 'status' => 'pending',
                'created_at' => $now, 'updated_at' => $now,
            ]);

            return $id;
        });

        $this->process($user, $id);
        $result = DB::table('climate_scan_job_plots')->where('job_id', $id)->where('plot_id', $plotId)->first();
        if ($result === null || ! in_array($result->status, ['completed', 'partial'], true) || $result->snapshot_id === null) {
            throw new WeatherForecastException(
                is_string($result?->error_message) && $result->error_message !== ''
                    ? $result->error_message
                    : 'Não foi possível preparar o histórico climático desta gleba.'
            );
        }
    }

    public function retry(User $user, string $id): array
    {
        $count = DB::transaction(function () use ($user, $id): int {
            $this->access->lockImporter($user);
            $this->job($user, $id, true);
            if ($this->budget->settings() === null) {
                throw new WeatherForecastException('O histórico comercial não está habilitado no servidor.');
            }
            abort_if(DB::table('climate_scan_job_plots')->where('job_id', $id)->whereIn('status', ['pending', 'running'])->exists(),
                409, 'Retome as glebas pendentes antes de repetir as falhas.');

            return DB::table('climate_scan_job_plots')->where('job_id', $id)->whereIn('status', ['partial', 'failed', 'skipped'])
                ->update([
                    'status' => 'pending', 'snapshot_id' => null, 'error_message' => null,
                    'lease_token' => null, 'leased_at' => null, 'updated_at' => now('UTC'),
                ]);
        });

        return ['job' => $this->progress($this->job($user, $id)), 'retried' => $count];
    }

    public function detail(User $user, string $id, array $page): array
    {
        $job = $this->job($user, $id);
        $base = $this->resultsQuery($id);
        $counts = $this->counts(clone $base)->first();
        $properties = $this->counts(clone $base)->addSelect([
            'result.plot_id', 'plot.num_gleba', 'operation.associado_nome', 'operation.cultura', 'operation.cidade', 'operation.uf',
        ])->groupBy('result.plot_id', 'plot.num_gleba', 'operation.associado_nome', 'operation.cultura', 'operation.cidade', 'operation.uf')
            ->orderByDesc('total')->orderBy('result.plot_id')->offset($page['offset'])->limit($page['limit'])->get()
            ->map(fn (object $row): array => [
                'propertyKey' => $row->plot_id, 'propertyLabel' => ($row->associado_nome ?: 'Operação').' - Gleba '.$row->num_gleba,
                'crop' => $row->cultura, 'region' => $this->region($row), 'total' => (int) $row->total, 'byCategory' => $this->categoryCounts($row),
            ])->all();
        $regions = $this->counts(clone $base)->addSelect(['operation.cidade', 'operation.uf'])
            ->selectRaw('COUNT(DISTINCT result.plot_id) as properties')->groupBy('operation.cidade', 'operation.uf')
            ->orderByDesc('total')->get()->map(fn (object $row): array => [
                'region' => $this->region($row), 'total' => (int) $row->total, 'properties' => (int) $row->properties,
                'byCategory' => $this->categoryCounts($row),
            ])->all();
        $results = null;
        if ($page['includeResults']) {
            $items = (clone $base)->orderByDesc('finding.date')->orderBy('result.plot_id')->orderBy('finding.id')
                ->offset($page['offset'])->limit($page['limit'])->get([
                    'finding.*', 'result.plot_id', 'plot.num_gleba', 'operation.id as operation_id',
                    'operation.ref_bacen', 'operation.associado_nome', 'operation.cultura', 'operation.cidade', 'operation.uf', 'operation.id_operacao_origem',
                ])->map(fn (object $row): array => [
                    'id' => $id.':'.$row->plot_id.':'.$row->id, 'title' => $row->title, 'description' => $row->detail,
                    'status' => 'unknown', 'category' => $row->category, 'severity' => $row->severity,
                    'occurredAt' => $row->date.'T00:00:00.000Z', 'evidenceCount' => 1,
                    'operation' => [
                        'id' => $row->operation_id, 'city' => $row->cidade, 'state' => $row->uf, 'crop' => $row->cultura,
                        'refBacen' => $row->ref_bacen, 'plotNumber' => $row->num_gleba,
                        'associateName' => $row->associado_nome, 'sourceOperationId' => $row->id_operacao_origem,
                    ],
                ])->all();
            $results = ['total' => (int) ($counts->total ?? 0), 'items' => $items];
        }
        $issues = DB::table('climate_scan_job_plots as result')->where('result.job_id', $id)
            ->whereIn('result.status', ['partial', 'failed', 'skipped'])
            ->join('proagro_plots as plot', 'plot.id', '=', 'result.plot_id')
            ->join('proagro_operations as operation', 'operation.id', '=', 'result.operation_id')
            ->leftJoin('climate_archive_snapshots as snapshot', 'snapshot.id', '=', 'result.snapshot_id');
        $issueCount = (clone $issues)->count();
        $issueItems = $issues->orderBy('result.plot_id')->offset($page['issueOffset'])->limit($page['issueLimit'])
            ->get(['result.*', 'plot.num_gleba', 'operation.ref_bacen', 'snapshot.missing_days', 'snapshot.missing_variables'])
            ->map(fn (object $row): array => [
                'plotId' => $row->plot_id, 'operationId' => $row->operation_id,
                'operationReference' => $row->ref_bacen ?: $row->operation_id, 'plotNumber' => $row->num_gleba,
                'status' => $row->status, 'message' => $row->error_message,
                'missingDays' => $row->missing_days === null ? null : (int) $row->missing_days,
                'daysWithMissingVariables' => $row->missing_variables === null ? null : (int) $row->missing_variables,
            ])->all();
        $this->job($user, $id);

        return [
            'job' => $this->progress($job), 'results' => $results,
            'summary' => [
                'totalProperties' => (clone $base)->distinct()->count('result.plot_id'),
                'categoryTotals' => $this->categoryCounts($counts), 'properties' => $properties, 'regions' => $regions,
            ],
            'issues' => ['total' => $issueCount, 'items' => $issueItems],
        ];
    }

    public function findings(User $user, string $id, string $operationId, string $plotId, array $page, ?string $expected, ?string $expectedVersion): array
    {
        $this->job($user, $id);
        $row = DB::table('climate_scan_job_plots')->where('job_id', $id)->where('operation_id', $operationId)->where('plot_id', $plotId)->first();
        abort_if($row === null, 404, 'Gleba não encontrada nesta consulta.');
        abort_unless(in_array($row->status, ['completed', 'partial'], true) && $row->snapshot_id !== null,
            409, 'O histórico desta gleba ainda não está concluído.');
        $updatedAt = CarbonImmutable::parse($row->updated_at, 'UTC')->toISOString();
        $version = hash('sha256', $row->snapshot_id.'|'.$row->status.'|'.$row->updated_at);
        abort_if(($expected !== null && $expected !== $updatedAt) || ($expectedVersion !== null && $expectedVersion !== $version),
            409, 'A consulta foi alterada. Atualize os resultados.');
        $snapshot = DB::table('climate_archive_snapshots')->where('id', $row->snapshot_id)->first();
        abort_if($snapshot === null, 503, 'A evidência meteorológica desta gleba está indisponível.');
        $query = DB::table('climate_archive_findings')->where('snapshot_id', $row->snapshot_id);
        $total = (clone $query)->count();
        $items = $query->orderByDesc('date')->orderBy('id')->offset($page['offset'])->limit($page['limit'])
            ->get(['date', 'category', 'severity', 'title', 'detail'])->map(fn (object $finding): array => (array) $finding)->all();
        $this->job($user, $id);
        $current = DB::table('climate_scan_job_plots')->where('job_id', $id)->where('plot_id', $plotId)->first();
        abort_if($current === null || $current->snapshot_id !== $row->snapshot_id || $current->updated_at !== $row->updated_at,
            409, 'A consulta foi alterada. Atualize os resultados.');

        return [
            'total' => $total, 'items' => $items, 'updatedAt' => $updatedAt, 'version' => $version,
            'coverage' => [
                'status' => $row->status, 'missingDays' => (int) $snapshot->missing_days,
                'daysWithMissingVariables' => (int) $snapshot->missing_variables,
            ],
            'evidence' => [
                'provider' => 'Open-Meteo', 'sourceModel' => $snapshot->source_model,
                'retrievedAt' => CarbonImmutable::parse($snapshot->retrieved_at, 'UTC')->toISOString(),
                'timezone' => $snapshot->timezone, 'integrityHash' => $snapshot->integrity_hash,
                'requestedPoint' => ['latitude' => (float) $snapshot->requested_latitude, 'longitude' => (float) $snapshot->requested_longitude],
            ],
        ];
    }

    public function coverage(User $user, string $id, string $operationId): array
    {
        $job = $this->job($user, $id);
        abort_unless($job->operation_id === $operationId, 404, 'Operação não encontrada nesta consulta.');
        $progress = $this->progress($job);
        $counts = array_intersect_key($progress, array_flip(['totalPlots', 'pending', 'running', 'completed', 'partial', 'failed', 'skipped']));

        return ['coverage' => [...$counts, 'findings' => $this->resultsQuery($id)->count()]];
    }

    private function finish(User $user, object $row, string $lease, string $status, ?string $snapshot, ?string $message): void
    {
        DB::transaction(function () use ($user, $row, $lease, $status, $snapshot, $message): void {
            $this->access->lockImporter($user);
            $this->job($user, $row->job_id, true);
            $saved = DB::table('climate_scan_job_plots')->where('job_id', $row->job_id)->where('plot_id', $row->plot_id)
                ->where('status', 'running')->where('lease_token', $lease)->update([
                    'status' => $status, 'snapshot_id' => $snapshot, 'error_message' => $message,
                    'lease_token' => null, 'leased_at' => null, 'updated_at' => now('UTC'),
                ]);
            abort_unless($saved === 1, 409, 'A reserva desta gleba mudou. Atualize e retome a consulta.');
        });
    }

    private function actor(User $user): void
    {
        $fresh = User::query()->find($user->getKey());
        abort_unless($fresh instanceof User && $fresh->isAccountReady() && $fresh->role !== 'superadmin',
            403, 'Perfil sem acesso ao histórico da carteira.');
    }

    private function operation(User $user, string $id, bool $lock = false): object
    {
        $query = DB::table('proagro_operations')->where('id', $id)->where('imported_by', $user->getKey());
        $operation = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_if($operation === null, 404, 'Operação não encontrada para este perfil.');

        return $operation;
    }

    private function job(User $user, string $id, bool $lock = false): object
    {
        $this->actor($user);
        $query = DB::table('climate_scan_jobs')->where('id', $id)->where('created_by', $user->getKey());
        $job = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_if($job === null, 404, 'Consulta histórica não encontrada para este perfil.');
        $this->operation($user, $job->operation_id, $lock);
        abort_unless($this->selectionMatches($job), 409, 'Uma gleba foi alterada ou removida. Inicie outra consulta para a geometria atual.');

        return $job;
    }

    private function selectionMatches(object $job): bool
    {
        $rows = DB::table('climate_scan_job_plots as result')->where('result.job_id', $job->id)
            ->leftJoin('proagro_plots as plot', function ($join): void {
                $join->on('plot.id', '=', 'result.plot_id')->on('plot.operation_id', '=', 'result.operation_id');
            })->cursor(['plot.geometry_wkt', 'result.geometry_hash']);
        $count = 0;
        foreach ($rows as $row) {
            if (! is_string($row->geometry_wkt) || ! hash_equals($row->geometry_hash, hash('sha256', $row->geometry_wkt))) {
                return false;
            }
            $count++;
        }

        return $count === (int) $job->total_plots;
    }

    private function progress(object $job): array
    {
        $counts = DB::table('climate_scan_job_plots')->where('job_id', $job->id)->select('status')
            ->selectRaw('COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $numbers = json_decode($job->plot_numbers, true, flags: JSON_THROW_ON_ERROR);
        $result = [
            'id' => $job->id, 'operationId' => $job->operation_id, 'plotNumber' => count($numbers) === 1 ? $numbers[0] : null,
            'plotNumbers' => $numbers, 'fromDate' => $job->from_date, 'toDate' => $job->to_date,
            'createdAt' => CarbonImmutable::parse($job->created_at, 'UTC')->toISOString(),
            'totalOperations' => 1, 'operationsWithoutPlots' => 0, 'totalPlots' => (int) $job->total_plots,
        ];
        foreach (['pending', 'running', 'completed', 'partial', 'failed', 'skipped'] as $status) {
            $result[$status] = (int) ($counts[$status] ?? 0);
        }

        return $result;
    }

    private function selectionHash(string $operationId, array $numbers): string
    {
        return hash('sha256', json_encode([$operationId, $numbers], JSON_THROW_ON_ERROR));
    }

    private function resultsQuery(string $id): Builder
    {
        return DB::table('climate_scan_job_plots as result')->where('result.job_id', $id)
            ->whereIn('result.status', ['completed', 'partial'])
            ->join('climate_archive_findings as finding', 'finding.snapshot_id', '=', 'result.snapshot_id')
            ->join('proagro_plots as plot', 'plot.id', '=', 'result.plot_id')
            ->join('proagro_operations as operation', 'operation.id', '=', 'result.operation_id');
    }

    private function counts(Builder $query): Builder
    {
        $query->selectRaw('COUNT(*) as total');
        foreach (WeatherArchiveData::CATEGORIES as $category) {
            $query->selectRaw("SUM(CASE WHEN finding.category = ? THEN 1 ELSE 0 END) as {$category}", [$category]);
        }

        return $query;
    }

    private function categoryCounts(?object $row): array
    {
        $counts = [];
        foreach (WeatherArchiveData::CATEGORIES as $category) {
            $counts[$category] = (int) ($row->{$category} ?? 0);
        }

        return $counts;
    }

    private function region(object $row): string
    {
        return implode(' / ', array_filter([$row->cidade, $row->uf])) ?: 'Município/UF não informados';
    }
}
