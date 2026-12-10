<?php

namespace App\Services\Weather;

use App\Models\User;
use App\Services\Proagro\PortfolioAccess;
use App\Services\Proagro\WeatherForecastException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class WeatherOccurrenceAlerts
{
    public const FORMAT = 'weather-occurrence-alert/1.0.0-laravel';

    public const COVERAGE_FORMAT = 'weather-occurrence-coverage/1.0.0-laravel';

    public const LIMIT = 50;

    public const SNAPSHOT_LIMIT = 200;

    private const COVERAGE = [
        'status' => 'complete_local_snapshot', 'spatial' => 'representative_point',
        'horizonDays' => 7, 'missingFields' => [],
    ];

    public function __construct(
        private PortfolioAccess $access,
        private WeatherMonitorSnapshot $snapshots,
        private WeatherOccurrenceCriteria $criteria,
    ) {}

    public function reconcile(User $user, ?string $jobId = null): array
    {
        $this->actor($user);
        abort_unless($this->installed(), 503, 'A persistência dos indícios meteorológicos ainda não está disponível.');

        return [
            'format' => self::FORMAT, 'viewerId' => (string) $user->getKey(),
            ...$this->derive($user, $jobId),
            'message' => 'Somente snapshots locais completos e vigentes foram considerados. Nenhuma consulta externa foi realizada.',
        ];
    }

    public function derive(User $user, ?string $jobId = null, ?string $plotId = null): array
    {
        $this->actor($user);
        $counts = ['processed' => 0, 'created' => 0, 'updated' => 0, 'superseded' => 0, 'skipped' => 0, 'incomplete' => 0];
        if (! $this->installed()) {
            return [...$counts, 'truncated' => false];
        }
        if ($jobId !== null) {
            abort_unless(DB::table('weather_monitor_jobs as job')
                ->join('proagro_operations as operation', 'operation.id', '=', 'job.operation_id')
                ->where('job.id', $jobId)->where('job.created_by', $user->getKey())
                ->where('operation.imported_by', $user->getKey())->exists(),
                404, 'Verificação local não encontrada para este perfil.');
        }
        $query = $this->sourceRows($user);
        if ($jobId === null) {
            $this->latestComplete($query, $user);
        } else {
            $query->where('result.job_id', $jobId);
        }
        if ($plotId !== null) {
            $query->where('result.plot_id', $plotId);
        }
        $rows = $query->orderByDesc('result.checked_at')->orderByDesc('result.job_id')
            ->limit(self::SNAPSHOT_LIMIT + 1)->get(['result.job_id', 'result.plot_id']);
        foreach ($rows->take(self::SNAPSHOT_LIMIT) as $row) {
            $outcome = DB::transaction(function () use ($user, $row): array {
                $this->access->lockImporter($user);
                $source = $this->sourceRows($user)->where('result.job_id', $row->job_id)
                    ->where('result.plot_id', $row->plot_id)->lockForUpdate()->first($this->sourceColumns());
                if ($source === null) {
                    return ['skipped' => 1];
                }
                try {
                    $snapshot = $this->readSource($source);
                } catch (WeatherForecastException) {
                    return ['incomplete' => 1];
                }
                if (CarbonImmutable::parse($snapshot['validUntil'])->lessThanOrEqualTo(now('UTC'))) {
                    return ['incomplete' => 1];
                }

                return $this->persist($user, $source, $snapshot);
            });
            foreach ($outcome as $name => $amount) {
                $counts[$name] += $amount;
            }
        }

        return [...$counts, 'truncated' => $rows->count() > self::SNAPSHOT_LIMIT];
    }

    public function feed(User $user): array
    {
        $fresh = $this->actor($user, allowSuperadmin: true);
        if ($fresh->role === 'superadmin' || ! $this->installed()) {
            return ['alerts' => [], 'coverage' => [
                'source' => 'weather', 'status' => 'unavailable',
                'message' => $fresh->role === 'superadmin'
                    ? 'Os indícios meteorológicos são privados do importador; esta central não agrega evidências de outras contas.'
                    : 'A persistência dos indícios meteorológicos locais ainda não está disponível. Ausência de alertas não indica ausência de ocorrência.',
            ]];
        }

        return DB::transaction(fn (): array => $this->privateFeed($this->access->lockImporter($fresh)));
    }

    private function privateFeed(User $fresh): array
    {
        $alerts = [];
        $invalid = 0;
        $examined = 0;
        $rows = $this->alertRows($fresh)->orderByDesc('alert.updated_at')->orderByDesc('alert.id')
            ->limit(501)->lockForUpdate()->get($this->alertColumns());
        foreach ($rows as $row) {
            $examined++;
            if (! $this->geometryMatches($row)) {
                continue;
            }
            try {
                $alert = $this->view($fresh, $row);
            } catch (Throwable) {
                $invalid++;
                Log::error('Indício meteorológico indisponível.', ['stage' => 'invalid_weather_occurrence']);

                continue;
            }
            $alerts[] = $alert;
            if (count($alerts) > self::LIMIT) {
                break;
            }
        }
        $truncated = count($alerts) > self::LIMIT || ($rows->count() === 501 && $examined === 501);
        $this->actor($fresh);

        return [
            'alerts' => array_slice($alerts, 0, self::LIMIT),
            'coverage' => $this->coverage($fresh, $truncated, $invalid),
        ];
    }

    public function review(User $user, string $id, string $status, int $revision): array
    {
        $this->actor($user);
        abort_unless($this->installed(), 503, 'A revisão de indícios está indisponível.');
        abort_unless(in_array($status, ['open', 'acknowledged'], true), 422, 'Estado de revisão inválido.');

        return DB::transaction(function () use ($user, $id, $status, $revision): array {
            $fresh = $this->access->lockImporter($user);
            $row = $this->alertRows($fresh)->where('alert.id', $id)->lockForUpdate()->first($this->alertColumns());
            abort_if($row === null || ! $this->geometryMatches($row), 404, 'Indício não encontrado para este perfil e geometria.');
            try {
                $this->view($fresh, $row);
            } catch (Throwable) {
                abort(503, 'A evidência persistida está inconsistente. A revisão não foi alterada.');
            }
            abort_if((int) $row->revision !== $revision, 409, 'O indício mudou. Atualize os alertas antes de revisar novamente.');
            if ($row->review_status !== $status) {
                $row->review_status = $status;
                $row->reviewed_at = $status === 'acknowledged' ? $this->now() : null;
                $row->revision = $revision + 1;
                DB::table('weather_occurrence_alerts')->where('id', $id)->where('recipient_id', $fresh->getKey())->update([
                    'review_status' => $row->review_status, 'reviewed_at' => $row->reviewed_at,
                    'revision' => $row->revision, 'updated_at' => $this->now(),
                ]);
            }

            return ['format' => self::FORMAT, 'viewerId' => (string) $fresh->getKey(), 'alert' => $this->view($fresh, $row)];
        });
    }

    private function persist(User $user, object $source, array $snapshot): array
    {
        $cursorQuery = DB::table('weather_occurrence_cursors')->where('recipient_id', $user->getKey())
            ->where('plot_id', $source->plot_id);
        $cursor = (clone $cursorQuery)->lockForUpdate()->first();
        $checked = CarbonImmutable::parse($snapshot['retrievedAt']);
        if ($cursor !== null && $cursor->operation_id === $source->operation_id && $cursor->geometry_hash === $source->geometry_hash) {
            $previous = CarbonImmutable::parse($cursor->checked_at, 'UTC');
            // Equal-time conflicting snapshots have no trustworthy ordering; never infer a disappearance from one.
            if ($previous->greaterThanOrEqualTo($checked)) {
                return [$previous->equalTo($checked) && $cursor->snapshot_hash !== $source->integrity_hash ? 'incomplete' : 'skipped' => 1];
            }
        }
        $counts = ['processed' => 1, 'created' => 0, 'updated' => 0, 'superseded' => 0];
        $keys = [];
        foreach ($snapshot['risks'] as $risk) {
            $criteria = $this->criteria->forRisk($risk);
            $key = $this->eventKey($user, $source, $risk);
            $keys[] = $key;
            $evidenceHash = $this->evidenceHash($risk, $criteria);
            $payload = json_encode([
                'version' => self::FORMAT, 'recipientId' => (string) $user->getKey(),
                'operationId' => $source->operation_id, 'plotId' => $source->plot_id, 'geometryHash' => $source->geometry_hash,
                'source' => [
                    'providerId' => WeatherMonitorJobs::PROVIDER_ID, 'providerVersion' => WeatherMonitorJobs::PROVIDER_VERSION,
                    'jobId' => $source->job_id, 'snapshotHash' => $source->integrity_hash,
                    'retrievedAt' => $snapshot['retrievedAt'], 'sourceIssuedAt' => null,
                    'validUntil' => $snapshot['validUntil'], 'timezone' => 'UTC',
                ],
                'risk' => $risk, 'criteria' => $criteria, 'coverage' => self::COVERAGE,
            ], JSON_THROW_ON_ERROR);
            $existing = DB::table('weather_occurrence_alerts')->where('event_key', $key)->lockForUpdate()->first();
            abort_if($existing !== null && (
                (string) $existing->recipient_id !== (string) $user->getKey()
                || $existing->operation_id !== $source->operation_id || $existing->plot_id !== $source->plot_id
                || $existing->geometry_hash !== $source->geometry_hash
            ), 503, 'A identidade privada do indício persistido está inconsistente. Nenhuma revisão foi alterada.');
            $values = [
                'evidence_hash' => $evidenceHash, 'job_id' => $source->job_id,
                'risk_type' => $risk['type'], 'forecast_severity' => $risk['severity'],
                'starts_at' => $this->sqlDate($risk['startsAt']), 'ends_at' => $this->sqlDate($risk['endsAt']),
                'checked_at' => $this->sqlDate($snapshot['retrievedAt']), 'valid_until' => $this->sqlDate($snapshot['validUntil']),
                'evidence_payload' => $payload, 'integrity_hash' => hash('sha256', $payload),
                'ended_at' => null, 'ended_reason' => null, 'updated_at' => $this->now(),
            ];
            if ($existing === null) {
                DB::table('weather_occurrence_alerts')->insert([
                    'id' => (string) Str::uuid(), 'recipient_id' => $user->getKey(), 'operation_id' => $source->operation_id,
                    'plot_id' => $source->plot_id, 'geometry_hash' => $source->geometry_hash, 'event_key' => $key,
                    'revision' => 1, 'review_status' => 'open', 'created_at' => $this->now(), ...$values,
                ]);
                $counts['created']++;
            } else {
                $reopen = $existing->evidence_hash !== $evidenceHash || $existing->ended_at !== null
                    || CarbonImmutable::parse($existing->valid_until, 'UTC')->lessThan($checked);
                DB::table('weather_occurrence_alerts')->where('id', $existing->id)->update([
                    ...$values, 'revision' => (int) $existing->revision + 1,
                    ...($reopen ? ['review_status' => 'open', 'reviewed_at' => null] : []),
                ]);
                $counts['updated']++;
            }
        }
        $superseded = DB::table('weather_occurrence_alerts')->where('recipient_id', $user->getKey())
            ->where('operation_id', $source->operation_id)->where('plot_id', $source->plot_id)
            ->where('geometry_hash', $source->geometry_hash)->whereNull('ended_at');
        if ($keys !== []) {
            $superseded->whereNotIn('event_key', $keys);
        }
        foreach ($superseded->lockForUpdate()->get(['id', 'valid_until', 'revision', 'checked_at']) as $row) {
            if (CarbonImmutable::parse($row->checked_at, 'UTC')->greaterThanOrEqualTo($checked)) {
                continue;
            }
            $expired = CarbonImmutable::parse($row->valid_until, 'UTC')->lessThanOrEqualTo($checked);
            DB::table('weather_occurrence_alerts')->where('id', $row->id)->update([
                'ended_at' => $expired ? $row->valid_until : $this->sqlDate($snapshot['retrievedAt']),
                'ended_reason' => $expired ? 'expired' : 'superseded',
                'revision' => (int) $row->revision + 1, 'updated_at' => $this->now(),
            ]);
            $counts['superseded']++;
        }
        $values = [
            'operation_id' => $source->operation_id, 'geometry_hash' => $source->geometry_hash, 'job_id' => $source->job_id,
            'snapshot_hash' => $source->integrity_hash, 'checked_at' => $this->sqlDate($snapshot['retrievedAt']),
            'valid_until' => $this->sqlDate($snapshot['validUntil']), 'risk_count' => count($snapshot['risks']),
            'derived_at' => $this->now(),
        ];
        if ($cursor === null) {
            DB::table('weather_occurrence_cursors')->insert([
                'recipient_id' => $user->getKey(), 'plot_id' => $source->plot_id, ...$values,
            ]);
        } else {
            $cursorQuery->update($values);
        }

        return $counts;
    }

    private function view(User $user, object $row): array
    {
        $payload = $this->readEvidence($user, $row);
        $risk = $payload['risk'];
        $until = CarbonImmutable::parse($payload['source']['validUntil'])->min(CarbonImmutable::parse($risk['endsAt']));
        $ended = $row->ended_at !== null || $until->lessThanOrEqualTo(now('UTC'));
        $from = CarbonImmutable::parse($risk['startsAt'])->toDateString();
        $to = CarbonImmutable::parse($risk['endsAt'])->subDay()->toDateString();

        return [
            'id' => 'weather-occurrence-'.$row->id, 'title' => 'Indício em previsão: '.$risk['title'],
            'message' => $risk['description'].' Previsão modelada em ponto representativo da gleba; não é observação oficial nem confirmação de ocorrência ou dano.',
            'severity' => $risk['severity'] === 'moderate' ? 'medium' : $risk['severity'],
            'status' => $row->review_status, 'module' => 'weather', 'audience' => [$user->role],
            'createdAt' => $this->isoDate($row->created_at),
            'event' => [
                'kind' => 'weather_forecast', 'phase' => $ended ? 'ended' : 'active', 'eventType' => $risk['type'],
                'startsAt' => $risk['startsAt'], 'endsAt' => $risk['endsAt'],
                'period' => ['from' => $from, 'to' => $to, 'label' => $from === $to ? $from.' (UTC)' : $from.' a '.$to.' (UTC)'],
                'municipality' => null, 'plotCount' => 1,
                'plots' => [[
                    'plotId' => $row->plot_id, 'operationId' => $row->operation_id,
                    'plotNumber' => (string) ($row->num_gleba ?? ''), 'operationRef' => $row->ref_bacen,
                ]],
                'plotsTruncated' => false, 'origin' => 'Previsão modelada · Open-Meteo Forecast API · ponto representativo',
                'lastSeenAt' => $payload['source']['retrievedAt'],
                'endedAt' => $ended ? ($row->ended_at === null ? $until->toISOString() : $this->isoDate($row->ended_at)) : null,
                'endedReason' => $ended ? ($row->ended_reason ?? 'expired') : null,
            ],
            'occurrence' => [
                'format' => self::FORMAT, 'recipientId' => (string) $user->getKey(),
                'operationId' => $row->operation_id, 'plotId' => $row->plot_id, 'geometryHash' => $row->geometry_hash,
                'nature' => 'modeled_forecast_indication', 'confirmation' => 'not_confirmed',
                'revision' => (int) $row->revision, 'source' => $payload['source'],
                'coverage' => $payload['coverage'], 'criteria' => $payload['criteria'],
                'reviewedAt' => $row->reviewed_at === null ? null : $this->isoDate($row->reviewed_at),
            ],
        ];
    }

    private function readEvidence(User $user, object $row): array
    {
        if (! is_string($row->evidence_payload) || strlen($row->evidence_payload) > 16384
            || ! is_string($row->integrity_hash) || ! hash_equals($row->integrity_hash, hash('sha256', $row->evidence_payload))
            || ! in_array($row->review_status, ['open', 'acknowledged'], true) || (int) $row->revision < 1
            || ($row->review_status === 'acknowledged') !== ($row->reviewed_at !== null)
            || ! in_array($row->ended_reason, [null, 'expired', 'superseded'], true)
            || ($row->ended_at === null) !== ($row->ended_reason === null)) {
            throw new WeatherForecastException('A evidência persistida do indício está inconsistente.');
        }
        $payload = json_decode($row->evidence_payload, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($payload) || ($payload['version'] ?? null) !== self::FORMAT
            || ($payload['recipientId'] ?? null) !== (string) $user->getKey()
            || ($payload['operationId'] ?? null) !== $row->operation_id || ($payload['plotId'] ?? null) !== $row->plot_id
            || ($payload['geometryHash'] ?? null) !== $row->geometry_hash
            || ! is_array($payload['source'] ?? null) || ! is_array($payload['risk'] ?? null)
            || ($payload['coverage'] ?? null) !== self::COVERAGE) {
            throw new WeatherForecastException('A origem privada do indício está inconsistente.');
        }
        $source = $payload['source'];
        $risk = $payload['risk'];
        $local = json_encode([
            'version' => WeatherMonitorSnapshot::FORMAT, 'retrievedAt' => $source['retrievedAt'] ?? null,
            'validUntil' => $source['validUntil'] ?? null,
            'sourceIssuedAt' => array_key_exists('sourceIssuedAt', $source) ? $source['sourceIssuedAt'] : false,
            'risks' => [$risk], 'missingFields' => [], 'riskLevel' => $row->forecast_severity,
        ], JSON_THROW_ON_ERROR);
        $this->snapshots->read((object) [
            'result_payload' => $local, 'integrity_hash' => hash('sha256', $local), 'status' => 'completed',
            'risk_level' => $row->forecast_severity, 'checked_at' => $row->checked_at, 'valid_until' => $row->valid_until,
        ]);
        if (($source['providerId'] ?? null) !== WeatherMonitorJobs::PROVIDER_ID
            || ($source['providerVersion'] ?? null) !== WeatherMonitorJobs::PROVIDER_VERSION
            || ($source['jobId'] ?? null) !== $row->job_id || ($source['timezone'] ?? null) !== 'UTC'
            || ! is_string($source['snapshotHash'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $source['snapshotHash'])
            || $risk['type'] !== $row->risk_type || $risk['severity'] !== $row->forecast_severity
            || $this->sqlDate($risk['startsAt']) !== $this->sqlDate($row->starts_at)
            || $this->sqlDate($risk['endsAt']) !== $this->sqlDate($row->ends_at)
            || ($payload['criteria'] ?? null) !== $this->criteria->forRisk($risk)
            || $row->evidence_hash !== $this->evidenceHash($risk, $payload['criteria'])
            || $row->event_key !== $this->eventKey($user, $row, $risk)) {
            throw new WeatherForecastException('Os critérios ou a proveniência do indício estão inconsistentes.');
        }

        return $payload;
    }

    private function coverage(User $user, bool $truncated, int $invalid): array
    {
        $total = DB::table('proagro_plots as plot')->join('proagro_operations as operation', 'operation.id', '=', 'plot.operation_id')
            ->where('operation.imported_by', $user->getKey())->count();
        $query = $this->sourceRows($user);
        $this->latestComplete($query, $user);
        $rows = $query->orderByDesc('result.checked_at')->orderByDesc('result.job_id')
            ->limit(self::SNAPSHOT_LIMIT + 1)->get($this->sourceColumns());
        $cursors = DB::table('weather_occurrence_cursors')->where('recipient_id', $user->getKey())
            ->whereIn('plot_id', $rows->pluck('plot_id'))->get()->keyBy('plot_id');
        $valid = 0;
        $derived = 0;
        $checkedAt = null;
        foreach ($rows->take(self::SNAPSHOT_LIMIT) as $row) {
            try {
                $snapshot = $this->readSource($row);
            } catch (WeatherForecastException) {
                $invalid++;

                continue;
            }
            if (CarbonImmutable::parse($snapshot['validUntil'])->lessThanOrEqualTo(now('UTC'))) {
                continue;
            }
            $valid++;
            $cursor = $cursors->get($row->plot_id);
            if ($cursor !== null && $cursor->operation_id === $row->operation_id && $cursor->geometry_hash === $row->geometry_hash
                && $cursor->snapshot_hash === $row->integrity_hash) {
                $derived++;
                $checkedAt = $checkedAt === null ? $snapshot['retrievedAt'] : max($checkedAt, $snapshot['retrievedAt']);
            }
        }

        return [
            'source' => 'weather', 'status' => $rows->isEmpty() && $invalid === 0 ? 'not_monitored' : 'partial',
            'checkedAt' => $checkedAt, 'validityMinutes' => 60, 'intervalMinutes' => null, 'refreshMinutes' => null,
            'message' => "{$derived} de {$total} gleba(s) com snapshot modelado local completo, vigente e derivado; {$valid} com snapshot local vigente entre os examinados. "
                .'Cobertura de ponto representativo, horizonte diário UTC de 7 dias e validade de 1 hora; não cobre toda a superfície da gleba nem observações ou avisos oficiais. '
                .'Falta de dados, expiração ou ausência de alerta não significam ausência de ocorrência ou dano. A rotina de aquisição continua dependendo do opt-in por operação e do Scheduler. '
                ."São exibidos até 50 indícios e examinados até 200 snapshots por consulta. {$invalid} registro(s) inválido(s) ou incompatível(is) foram desconsiderados."
                .($truncated || $rows->count() > self::SNAPSHOT_LIMIT ? ' Há registros fora destes limites.' : ''),
            'details' => [
                'format' => self::COVERAGE_FORMAT, 'viewerId' => (string) $user->getKey(),
                'totalPlots' => $total, 'validLocalPlots' => $valid, 'derivedPlots' => $derived,
                'unknownPlots' => max(0, $total - $derived), 'invalidRecords' => $invalid,
                'snapshotLimit' => self::SNAPSHOT_LIMIT, 'alertLimit' => self::LIMIT,
                'snapshotsTruncated' => $rows->count() > self::SNAPSHOT_LIMIT, 'alertsTruncated' => $truncated,
            ],
        ];
    }

    private function readSource(object $row): array
    {
        if ($row->status !== 'completed') {
            throw new WeatherForecastException('A gleba não possui um snapshot local completo.');
        }
        if (! $this->geometryMatches($row)) {
            throw new WeatherForecastException('A geometria não corresponde ao snapshot local.');
        }
        $snapshot = $this->snapshots->read($row);
        $keys = [];
        foreach ($snapshot['risks'] as $risk) {
            $this->criteria->forRisk($risk);
            $key = $risk['type'].'|'.$risk['startsAt'].'|'.$risk['endsAt'];
            if (isset($keys[$key])) {
                throw new WeatherForecastException('O snapshot local contém indícios repetidos.');
            }
            $keys[$key] = true;
        }

        return $snapshot;
    }

    private function sourceRows(User $user): Builder
    {
        return DB::table('weather_monitor_job_plots as result')
            ->join('weather_monitor_jobs as job', fn ($join) => $join->on('job.id', '=', 'result.job_id')
                ->on('job.operation_id', '=', 'result.operation_id'))
            ->join('proagro_operations as operation', 'operation.id', '=', 'result.operation_id')
            ->join('proagro_plots as plot', fn ($join) => $join->on('plot.id', '=', 'result.plot_id')
                ->on('plot.operation_id', '=', 'result.operation_id'))
            ->where('job.created_by', $user->getKey())->where('operation.imported_by', $user->getKey())
            ->where('job.provider_id', WeatherMonitorJobs::PROVIDER_ID)->where('job.provider_version', WeatherMonitorJobs::PROVIDER_VERSION);
    }

    private function latestComplete(Builder $query, User $user): void
    {
        $query->where('result.status', 'completed')->whereNotExists(function (Builder $newer) use ($user): void {
            $newer->selectRaw('1')->from('weather_monitor_job_plots as newer')
                ->join('weather_monitor_jobs as newer_job', fn ($join) => $join->on('newer_job.id', '=', 'newer.job_id')
                    ->on('newer_job.operation_id', '=', 'newer.operation_id'))
                ->where('newer_job.created_by', $user->getKey())->where('newer_job.provider_id', WeatherMonitorJobs::PROVIDER_ID)
                ->where('newer_job.provider_version', WeatherMonitorJobs::PROVIDER_VERSION)->where('newer.status', 'completed')
                ->whereColumn('newer.plot_id', 'result.plot_id')->whereColumn('newer.operation_id', 'result.operation_id')
                ->where(fn (Builder $later) => $later->whereColumn('newer.checked_at', '>', 'result.checked_at')
                    ->orWhere(fn (Builder $tie) => $tie->whereColumn('newer.checked_at', 'result.checked_at')->whereColumn('newer.job_id', '>', 'result.job_id')));
        });
    }

    private function alertRows(User $user): Builder
    {
        return DB::table('weather_occurrence_alerts as alert')
            ->join('proagro_operations as operation', 'operation.id', '=', 'alert.operation_id')
            ->join('proagro_plots as plot', fn ($join) => $join->on('plot.id', '=', 'alert.plot_id')
                ->on('plot.operation_id', '=', 'alert.operation_id'))
            ->join('weather_monitor_jobs as job', fn ($join) => $join->on('job.id', '=', 'alert.job_id')
                ->on('job.operation_id', '=', 'alert.operation_id')->on('job.created_by', '=', 'alert.recipient_id'))
            ->where('alert.recipient_id', $user->getKey())->where('operation.imported_by', $user->getKey())
            ->where('job.provider_id', WeatherMonitorJobs::PROVIDER_ID)->where('job.provider_version', WeatherMonitorJobs::PROVIDER_VERSION);
    }

    private function sourceColumns(): array
    {
        return ['result.*', 'plot.geometry_wkt'];
    }

    private function alertColumns(): array
    {
        return ['alert.*', 'plot.geometry_wkt', 'plot.num_gleba', 'operation.ref_bacen'];
    }

    private function actor(User $user, bool $allowSuperadmin = false): User
    {
        $fresh = User::query()->find($user->getKey());
        abort_unless($fresh instanceof User && $fresh->isAccountReady() && ($allowSuperadmin || $fresh->role !== 'superadmin'),
            403, 'Perfil sem acesso aos indícios meteorológicos privados.');

        return $fresh;
    }

    private function installed(): bool
    {
        return Schema::hasTable('weather_occurrence_alerts') && Schema::hasTable('weather_occurrence_cursors');
    }

    private function geometryMatches(object $row): bool
    {
        return is_string($row->geometry_wkt) && trim($row->geometry_wkt) !== ''
            && is_string($row->geometry_hash) && hash_equals($row->geometry_hash, hash('sha256', $row->geometry_wkt));
    }

    private function eventKey(User $user, object $row, array $risk): string
    {
        return hash('sha256', json_encode([
            (string) $user->getKey(), $row->operation_id, $row->plot_id, $row->geometry_hash,
            WeatherMonitorJobs::PROVIDER_ID, WeatherMonitorJobs::PROVIDER_VERSION,
            $risk['type'], $risk['startsAt'], $risk['endsAt'],
        ], JSON_THROW_ON_ERROR));
    }

    private function evidenceHash(array $risk, array $criteria): string
    {
        return hash('sha256', json_encode([$risk, $criteria], JSON_THROW_ON_ERROR));
    }

    private function now(): string
    {
        return now('UTC')->format('Y-m-d H:i:s.u');
    }

    private function sqlDate(string $value): string
    {
        return CarbonImmutable::parse($value, 'UTC')->utc()->format('Y-m-d H:i:s.u');
    }

    private function isoDate(string $value): string
    {
        return CarbonImmutable::parse($value, 'UTC')->toISOString();
    }
}
