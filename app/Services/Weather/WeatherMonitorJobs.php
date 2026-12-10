<?php

namespace App\Services\Weather;

use App\Models\User;
use App\Services\Proagro\AreaValidationException;
use App\Services\Proagro\OpenMeteoBudget;
use App\Services\Proagro\PortfolioAccess;
use App\Services\Proagro\WeatherForecast;
use App\Services\Proagro\WeatherForecastData;
use App\Services\Proagro\WeatherForecastException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class WeatherMonitorJobs
{
    public const MAX_PLOTS = 500;

    public const BATCH_SIZE = 3;

    public const PROVIDER_ID = 'open-meteo-forecast';

    public const PROVIDER_VERSION = 'daily-utc-v1-laravel';

    public const UNAVAILABLE = 'O monitoramento meteorológico não está habilitado neste ambiente.';

    private const FORMAT = WeatherMonitorSnapshot::FORMAT;

    private const STATUSES = ['pending', 'running', 'completed', 'partial', 'expired', 'failed', 'skipped', 'changed', 'inaccessible'];

    public function __construct(
        private WeatherForecast $forecast,
        private OpenMeteoBudget $budget,
        private PortfolioAccess $access,
    ) {}

    public function lookup(User $user, ?string $operationId): array
    {
        $this->actor($user);
        $job = null;
        if ($operationId !== null) {
            $this->operation($user, $operationId);
            $job = DB::table('weather_monitor_jobs')->where('created_by', $user->getKey())
                ->where('operation_id', $operationId)->orderByDesc('created_at')->orderByDesc('id')->first();
        }

        return [
            'job' => $job === null ? null : $this->view($user, $job)['job'],
            'provider' => $this->provider(),
            'portfolioProcessing' => ['enabled' => false, 'message' => ClimateScans::PORTFOLIO_MESSAGE],
        ];
    }

    public function selection(User $user, string $operationId): Collection
    {
        $this->actor($user);
        $this->operation($user, $operationId);
        $query = DB::table('proagro_plots')->where('operation_id', $operationId);
        $size = (clone $query)->selectRaw('COUNT(*) as total, COALESCE(SUM(LENGTH(geometry_wkt)), 0) as bytes')->first();
        abort_if((int) $size->total > self::MAX_PLOTS || (int) $size->bytes > 8 * 1024 * 1024,
            422, 'A operação excede 500 glebas ou 8 MiB de geometrias para esta verificação.');
        $plots = $query->orderBy('id')->limit(self::MAX_PLOTS + 1)->get(['id', 'geometry_wkt']);
        abort_if($plots->isEmpty(), 404, 'Esta operação não possui glebas para monitorar.');

        return $plots;
    }

    public function create(User $user, ?string $operationId, bool $resumePending = false): array
    {
        $this->actor($user);
        if ($operationId === null) {
            throw new WeatherForecastException(ClimateScans::PORTFOLIO_MESSAGE);
        }
        $this->operation($user, $operationId);
        $this->ready();
        $id = DB::transaction(function () use ($user, $operationId, $resumePending): string {
            $this->access->lockImporter($user);
            $this->operation($user, $operationId, true);
            $unfinished = DB::table('weather_monitor_jobs as job')->where('job.created_by', $user->getKey())
                ->where('job.operation_id', $operationId)->where('job.provider_id', self::PROVIDER_ID)
                ->where('job.provider_version', self::PROVIDER_VERSION)
                ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('weather_monitor_job_plots as result')
                    ->whereColumn('result.job_id', 'job.id')->whereIn('result.status', ['pending', 'running']))
                ->orderByDesc('job.created_at')->orderByDesc('job.id')->first(['job.*']);
            if ($unfinished !== null) {
                $progress = $this->view($user, $unfinished)['job'];
                if ($progress['pending'] + $progress['running'] > 0) {
                    if ($resumePending) {
                        return $unfinished->id;
                    }
                    abort(409, 'Retome a verificação pendente antes de iniciar outra.');
                }
            }
            $plots = $this->selection($user, $operationId);
            $id = (string) Str::uuid();
            $now = now('UTC')->format('Y-m-d H:i:s.u');
            DB::table('weather_monitor_jobs')->insert([
                'id' => $id, 'created_by' => $user->getKey(), 'operation_id' => $operationId,
                'provider_id' => self::PROVIDER_ID, 'provider_version' => self::PROVIDER_VERSION,
                'total_plots' => $plots->count(), 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($plots as $plot) {
                DB::table('weather_monitor_job_plots')->insert([
                    'job_id' => $id, 'plot_id' => $plot->id, 'operation_id' => $operationId,
                    'geometry_hash' => hash('sha256', $plot->geometry_wkt ?? ''), 'status' => 'pending',
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            return $id;
        });

        return ['job' => $this->view($user, $this->job($user, $id))['job'], 'provider' => $this->provider()];
    }

    public function detail(User $user, string $id, ?string $operationId, int $offset, int $limit): array
    {
        $job = $this->job($user, $id);
        abort_if($operationId !== null && $operationId !== $job->operation_id, 404, 'Operação não encontrada nesta verificação.');

        return $this->view($user, $job, ['offset' => $offset, 'limit' => $limit]);
    }

    public function process(User $user, string $id, ?string $plotId): array
    {
        $job = $this->job($user, $id);
        $this->ready($job);
        $lock = Cache::lock('weather:monitor:'.$id, 150);
        if (! $lock->get()) {
            throw new WeatherForecastException('Esta verificação já está em processamento.', retryAfterSeconds: 5);
        }
        $lease = (string) Str::uuid();
        $retryAt = null;
        $message = null;
        try {
            $claimed = DB::transaction(function () use ($user, $id, $plotId, $lease): array {
                $this->access->lockImporter($user);
                $this->job($user, $id, true);
                if ($plotId !== null) {
                    abort_unless(DB::table('weather_monitor_job_plots')->where('job_id', $id)->where('plot_id', $plotId)->exists(),
                        404, 'Gleba não encontrada nesta verificação.');
                }
                DB::table('weather_monitor_job_plots')->where('job_id', $id)->where('status', 'running')
                    ->where('leased_at', '<=', now('UTC')->subMinutes(3))
                    ->update(['status' => 'pending', 'lease_token' => null, 'leased_at' => null, 'updated_at' => now('UTC')]);
                $query = DB::table('weather_monitor_job_plots')->where('job_id', $id)->where('status', 'pending');
                if ($plotId !== null) {
                    $query->where('plot_id', $plotId);
                }
                $rows = $query->orderBy('plot_id')->limit(self::BATCH_SIZE)->get()->all();
                if ($rows !== []) {
                    DB::table('weather_monitor_job_plots')->where('job_id', $id)->whereIn('plot_id', array_column($rows, 'plot_id'))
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
                    $current = $this->rows($user, $id)->where('result.plot_id', $row->plot_id)->first();
                    if ($current === null) {
                        abort(409, 'A seleção da verificação mudou.');
                    }
                    $state = $this->state($current);
                    if (in_array($state['status'], ['changed', 'inaccessible', 'skipped'], true)) {
                        $this->finish($user, $row, $lease, $state['status'], null, $state['message']);

                        continue;
                    }
                    $forecast = $this->forecast->update($user, $row->plot_id, $row->geometry_hash)['forecast'];
                    $this->finish($user, $row, $lease, 'completed', $this->result($forecast), null);
                } catch (AreaValidationException|WeatherForecastException $error) {
                    if ($error->status === 429) {
                        $retryAt = now('UTC')->addSeconds($error->retryAfterSeconds)->toISOString();
                        $message = $error->getMessage();
                        $this->finish($user, $row, $lease, 'pending', null, $message);

                        break;
                    }
                    $status = $error->status === 409 ? 'changed'
                        : ($error instanceof AreaValidationException && $error->status === 422 ? 'skipped' : 'failed');
                    $this->finish($user, $row, $lease, $status, null, $error->getMessage());
                }
            }
            if ($claimed === []) {
                $query = DB::table('weather_monitor_job_plots')->where('job_id', $id)->where('status', 'running');
                if ($plotId !== null) {
                    $query->where('plot_id', $plotId);
                }
                $leasedAt = $query->min('leased_at');
                if ($leasedAt !== null) {
                    $retryAt = CarbonImmutable::parse($leasedAt, 'UTC')->addMinutes(3)->toISOString();
                    $message = 'Há glebas reservadas. Aguarde o prazo da reserva antes de retomar.';
                }
            }
        } finally {
            try {
                DB::table('weather_monitor_job_plots')->where('job_id', $id)->where('lease_token', $lease)->where('status', 'running')
                    ->update(['status' => 'pending', 'lease_token' => null, 'leased_at' => null, 'updated_at' => now('UTC')]);
            } finally {
                $lock->release();
            }
        }

        return [
            'job' => $this->view($user, $this->job($user, $id))['job'],
            'claimed' => count($claimed), 'blocked' => false, 'retryAt' => $retryAt, 'message' => $message,
        ];
    }

    public function retry(User $user, string $id, ?string $plotId): array
    {
        DB::transaction(function () use ($user, $id, $plotId): void {
            $this->access->lockImporter($user);
            $job = $this->job($user, $id, true);
            $this->ready($job);
            $rows = $this->rows($user, $id);
            if ($plotId !== null) {
                $rows->where('result.plot_id', $plotId);
            }
            $selected = $rows->get();
            abort_if($selected->isEmpty(), 404, 'Gleba não encontrada nesta verificação.');
            $ids = [];
            foreach ($selected as $row) {
                $state = $this->state($row);
                abort_if(in_array($state['status'], ['pending', 'running'], true),
                    409, 'Retome as glebas pendentes antes de repetir esta seleção.');
                if (in_array($state['status'], ['partial', 'expired', 'failed', 'skipped'], true)
                    || ($plotId !== null && $state['status'] === 'completed')) {
                    $ids[] = $row->plot_id;
                }
            }
            abort_if($plotId !== null && $ids === [], 409, 'Inicie outra verificação para uma gleba alterada ou sem acesso.');
            if ($ids !== []) {
                DB::table('weather_monitor_job_plots')->where('job_id', $id)->whereIn('plot_id', $ids)->update([
                    'status' => 'pending', 'result_payload' => null, 'integrity_hash' => null, 'checked_at' => null,
                    'valid_until' => null, 'risk_level' => null, 'error_message' => null, 'lease_token' => null,
                    'leased_at' => null, 'updated_at' => now('UTC'),
                ]);
            }
        });

        return ['job' => $this->view($user, $this->job($user, $id))['job']];
    }

    private function provider(): array
    {
        if ($this->budget->settings() === null) {
            return ['available' => false, 'id' => null, 'version' => null, 'name' => null, 'message' => self::UNAVAILABLE, 'pause' => null];
        }
        $pause = null;
        try {
            $this->budget->ensureNotPaused();
        } catch (WeatherForecastException $error) {
            if ($error->status !== 429) {
                throw $error;
            }
            $pause = ['blocked' => false, 'retryAt' => now('UTC')->addSeconds($error->retryAfterSeconds)->toISOString()];
        }

        return [
            'available' => true, 'id' => self::PROVIDER_ID, 'version' => self::PROVIDER_VERSION,
            'name' => 'Open-Meteo Forecast API', 'message' => null, 'pause' => $pause,
        ];
    }

    private function ready(?object $job = null): void
    {
        if ($this->budget->settings() === null) {
            throw new WeatherForecastException(self::UNAVAILABLE);
        }
        abort_if($job !== null && ($job->provider_id !== self::PROVIDER_ID || $job->provider_version !== self::PROVIDER_VERSION),
            409, 'O fornecedor mudou. Inicie outra verificação.');
    }

    private function actor(User $user): void
    {
        $fresh = User::query()->find($user->getKey());
        abort_unless($fresh instanceof User && $fresh->isAccountReady() && $fresh->role !== 'superadmin',
            403, 'Perfil sem acesso ao monitoramento da carteira.');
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
        $query = DB::table('weather_monitor_jobs')->where('id', $id)->where('created_by', $user->getKey());
        $job = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_if($job === null, 404, 'Verificação não encontrada para este perfil.');

        return $job;
    }

    private function rows(User $user, string $id): Builder
    {
        return DB::table('weather_monitor_job_plots as result')->where('result.job_id', $id)
            ->leftJoin('proagro_operations as operation', function ($join) use ($user): void {
                $join->on('operation.id', '=', 'result.operation_id')->where('operation.imported_by', $user->getKey());
            })
            ->leftJoin('proagro_plots as plot', function ($join): void {
                $join->on('plot.id', '=', 'result.plot_id')->on('plot.operation_id', '=', 'result.operation_id')
                    ->whereNotNull('operation.id');
            })->select(['result.*', 'plot.geometry_wkt', 'plot.num_gleba', 'plot.id as accessible_plot', 'operation.id as accessible_operation']);
    }

    private function view(User $user, object $job, ?array $page = null): array
    {
        $counts = array_fill_keys(self::STATUSES, 0);
        $riskCount = 0;
        $nextExpiry = null;
        $items = [];
        $visible = 0;
        $total = 0;
        foreach ($this->rows($user, $job->id)->orderBy('result.plot_id')->cursor() as $row) {
            $state = $this->state($row);
            $counts[$state['status']]++;
            $total++;
            if (in_array($state['status'], ['completed', 'partial'], true)) {
                $riskCount += count($state['risks']) > 0 ? 1 : 0;
                if ($nextExpiry === null || $state['validUntil'] < $nextExpiry) {
                    $nextExpiry = $state['validUntil'];
                }
            }
            if ($state['status'] !== 'inaccessible') {
                if ($page !== null && $visible >= $page['offset'] && count($items) < $page['limit']) {
                    $items[] = $state;
                }
                $visible++;
            }
        }
        if ($total !== (int) $job->total_plots) {
            $this->inconsistent();
        }
        $this->actor($user);
        $progress = [
            'id' => $job->id, 'operationId' => $job->operation_id,
            'createdAt' => CarbonImmutable::parse($job->created_at, 'UTC')->toISOString(),
            'providerId' => $job->provider_id, 'providerVersion' => $job->provider_version,
            'totalOperations' => 1, 'operationsWithoutPlots' => 0, 'totalPlots' => $total,
            ...$counts, 'areasWithRisk' => $riskCount, 'nextExpiry' => $nextExpiry,
        ];

        return ['job' => $progress, ...($page === null ? [] : ['results' => ['total' => $visible, 'items' => $items]])];
    }

    private function state(object $row): array
    {
        if (! in_array($row->status, self::STATUSES, true)) {
            $this->inconsistent();
        }
        $status = $row->status;
        $message = $row->error_message;
        $result = null;
        if ($row->accessible_operation === null || $row->accessible_plot === null) {
            $status = 'inaccessible';
            $message = 'A gleba foi removida ou não está mais disponível para este perfil.';
        } elseif (! is_string($row->geometry_wkt) || trim($row->geometry_wkt) === '') {
            $status = 'skipped';
            $message = 'Geometria da gleba ausente ou inválida.';
        } elseif (! hash_equals($row->geometry_hash, hash('sha256', $row->geometry_wkt))) {
            $status = 'changed';
            $message = 'A geometria mudou. Inicie outra verificação para a área atual.';
        } elseif (in_array($status, ['completed', 'partial'], true)) {
            $result = app(WeatherMonitorSnapshot::class)->read($row);
            if (CarbonImmutable::parse($result['validUntil'])->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
                $status = 'expired';
                $message = 'A validade desta previsão venceu. Atualize antes de interpretar os indicadores.';
                $result = null;
            }
        }

        return [
            'plotId' => $row->plot_id, 'operationId' => $row->operation_id,
            'plotNumber' => $status === 'inaccessible' ? null : $row->num_gleba, 'status' => $status,
            'checkedAt' => $result['retrievedAt'] ?? null, 'sourceIssuedAt' => $result['sourceIssuedAt'] ?? null,
            'validUntil' => $result['validUntil'] ?? null, 'riskLevel' => $result['riskLevel'] ?? null,
            'risks' => $result['risks'] ?? null, 'missingFields' => $result['missingFields'] ?? null, 'message' => $message,
        ];
    }

    private function result(array $forecast): array
    {
        $days = $forecast['days'];
        $risks = [];
        $level = 'none';
        foreach ($forecast['risks'] as $risk) {
            $drought = $risk['type'] === 'drought';
            $start = $drought ? $days[0]['date'] : $risk['date'];
            $end = $drought ? $days[array_key_last($days)]['date'] : $risk['date'];
            $risks[] = [
                'type' => $risk['type'], 'title' => $risk['title'], 'severity' => $risk['severity'],
                'description' => $risk['evidence'].' '.$risk['recommendation'],
                'startsAt' => CarbonImmutable::parse($start, 'UTC')->toISOString(),
                'endsAt' => CarbonImmutable::parse($end, 'UTC')->addDay()->toISOString(),
            ];
            if ($level === 'none' || WeatherForecastData::LEVELS[$risk['severity']] > WeatherForecastData::LEVELS[$level]) {
                $level = $risk['severity'];
            }
        }

        return [
            'version' => self::FORMAT, 'retrievedAt' => $forecast['retrievedAt'], 'sourceIssuedAt' => null,
            'validUntil' => $forecast['validUntil'], 'missingFields' => [], 'riskLevel' => $level, 'risks' => $risks,
        ];
    }

    private function finish(User $user, object $row, string $lease, string $status, ?array $result, ?string $message): void
    {
        DB::transaction(function () use ($user, $row, $lease, $status, $result, $message): void {
            $this->access->lockImporter($user);
            $this->job($user, $row->job_id, true);
            $current = $this->rows($user, $row->job_id)->where('result.plot_id', $row->plot_id)->lockForUpdate()->first();
            abort_if($current === null || $current->lease_token !== $lease || $current->status !== 'running',
                409, 'A reserva desta gleba mudou. Atualize e retome a verificação.');
            $state = $this->state($current);
            if (in_array($state['status'], ['inaccessible', 'changed', 'skipped'], true)) {
                $status = $state['status'];
                $result = null;
                $message = $state['message'];
            }
            if ($result !== null && CarbonImmutable::parse($result['validUntil'])->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
                throw new WeatherForecastException('A previsão venceu durante a verificação. Tente novamente.');
            }
            $payload = $result === null ? null : json_encode($result, JSON_THROW_ON_ERROR);
            DB::table('weather_monitor_job_plots')->where('job_id', $row->job_id)->where('plot_id', $row->plot_id)->update([
                'status' => $status, 'result_payload' => $payload, 'integrity_hash' => $payload === null ? null : hash('sha256', $payload),
                'checked_at' => $result === null ? null : CarbonImmutable::parse($result['retrievedAt'])->format('Y-m-d H:i:s.u'),
                'valid_until' => $result === null ? null : CarbonImmutable::parse($result['validUntil'])->format('Y-m-d H:i:s.u'),
                'risk_level' => $result['riskLevel'] ?? null, 'error_message' => $message,
                'lease_token' => null, 'leased_at' => null, 'updated_at' => now('UTC'),
            ]);
        });
        if ($result !== null) {
            try {
                app(WeatherOccurrenceAlerts::class)->derive($user, $row->job_id, $row->plot_id);
            } catch (Throwable) {
                // A failed derivation must not discard an acquired forecast; the local-only retry can recover it.
                Log::error('Derivação de indícios meteorológicos pendente.', ['stage' => 'weather_occurrence_derivation']);
            }
        }
    }

    private function inconsistent(): never
    {
        Log::error('Monitoramento meteorológico indisponível.', ['stage' => 'inconsistent_snapshot']);
        throw new WeatherForecastException('O retrato do monitoramento está inconsistente. Inicie outra verificação.');
    }
}
