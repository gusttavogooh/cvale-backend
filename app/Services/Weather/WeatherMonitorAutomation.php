<?php

namespace App\Services\Weather;

use App\Models\User;
use App\Services\Proagro\PortfolioAccess;
use App\Services\Proagro\WeatherForecastException;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class WeatherMonitorAutomation
{
    public const FORMAT = 'weather-monitor-schedule/1.0.0-laravel';

    public const INTERVAL_SECONDS = 3600;

    public const NOTIFICATION_LIMIT = 50;

    private const STATUSES = ['disabled', 'scheduled', 'running', 'paused', 'completed', 'partial', 'failed', 'suspended'];

    public function __construct(
        private WeatherMonitorJobs $monitor,
        private PortfolioAccess $access,
    ) {}

    public function show(User $user, string $operationId): array
    {
        $this->operation($user, $operationId);
        $row = DB::table('weather_monitor_subscriptions')->where('created_by', $user->getKey())
            ->where('operation_id', $operationId)->first();

        return $this->view($user, $operationId, $row);
    }

    public function update(User $user, string $operationId, bool $enabled, int $revision): array
    {
        DB::transaction(function () use ($user, $operationId, $enabled, $revision): void {
            $operation = $this->operation($user, $operationId, true);
            $row = DB::table('weather_monitor_subscriptions')->where('created_by', $user->getKey())
                ->where('operation_id', $operationId)->lockForUpdate()->first();
            abort_if($revision !== ($row === null ? 0 : (int) $row->revision),
                409, 'O agendamento mudou. Atualize a situação antes de confirmar novamente.');
            if ($row !== null) {
                $this->assertRow($row);
                if ((bool) $row->enabled === $enabled) {
                    return;
                }
            } elseif (! $enabled) {
                return;
            }
            if ($enabled) {
                abort_unless($operation->status === 'active', 422, 'Ative a operação antes de autorizar o agendamento.');
                $this->monitor->selection($user, $operationId);
            }
            $now = $this->now();
            $values = [
                'enabled' => $enabled, 'revision' => $revision + 1,
                'status' => $enabled ? 'scheduled' : 'disabled',
                'next_run_at' => $enabled ? $now : null, 'next_attempt_at' => $enabled ? $now : null,
                'run_id' => null, 'message' => null, 'updated_at' => $now,
                ...($enabled ? ['enabled_at' => $now] : ['disabled_at' => $now]),
            ];
            if ($row === null) {
                DB::table('weather_monitor_subscriptions')->insert([
                    'id' => (string) Str::uuid(), 'created_by' => $user->getKey(), 'operation_id' => $operationId,
                    'created_at' => $now, ...$values,
                ]);
            } else {
                DB::table('weather_monitor_subscriptions')->where('id', $row->id)->update($values);
            }
        });

        return $this->show($user, $operationId);
    }

    public function runDue(int $limit = 10, ?string $subscriptionId = null): array
    {
        $query = DB::table('weather_monitor_subscriptions')->where('enabled', true)
            ->where('next_attempt_at', '<=', $this->now())
            ->where(fn (Builder $lease) => $lease->whereNull('lease_token')->orWhere('leased_at', '<=', now('UTC')->subMinutes(5)));
        if ($subscriptionId !== null) {
            $query->where('id', $subscriptionId);
        }
        $ids = $query->orderBy('next_attempt_at')->orderBy('id')->limit($limit)->pluck('id');
        $counts = ['claimed' => 0, 'completed' => 0, 'partial' => 0, 'failed' => 0, 'waiting' => 0, 'suspended' => 0, 'cancelled' => 0];
        foreach ($ids as $id) {
            $row = $this->claim($id);
            if ($row !== null) {
                $counts['claimed']++;
                $counts[$this->advance($row)]++;
            }
        }

        return $counts;
    }

    public function notifications(User $user): array
    {
        if ($user->role === 'superadmin') {
            return [];
        }
        $rows = DB::table('weather_monitor_notifications as notification')
            ->join('proagro_operations as operation', 'operation.id', '=', 'notification.operation_id')
            ->where('notification.recipient_id', $user->getKey())->where('operation.imported_by', $user->getKey())
            ->orderByDesc('notification.created_at')->orderByDesc('notification.id')->limit(self::NOTIFICATION_LIMIT)
            ->get(['notification.*']);

        return $rows->map(function (object $row) use ($user): array {
            if (! in_array($row->outcome, ['completed', 'partial', 'failed'], true)
                || ! is_string($row->message) || trim($row->message) === ''
                || ! Str::isUuid($row->id) || ! Str::isUuid($row->operation_id)
                || ($row->job_id !== null && ! Str::isUuid($row->job_id))) {
                Log::error('Notificação meteorológica indisponível.', ['stage' => 'invalid_notification']);
                throw new RuntimeException('Uma notificação meteorológica está inconsistente.');
            }

            return [
                'id' => 'weather-monitor-'.$row->id,
                'title' => match ($row->outcome) {
                    'completed' => 'Verificação horária concluída',
                    'partial' => 'Verificação horária incompleta',
                    'failed' => 'Falha na verificação horária',
                },
                'message' => $row->message, 'severity' => $row->outcome === 'completed' ? 'info' : 'medium',
                'status' => 'open', 'module' => 'system', 'audience' => [$user->role],
                'createdAt' => $this->date($row->created_at),
                'monitor' => [
                    'recipientId' => (string) $user->getKey(), 'operationId' => $row->operation_id,
                    'jobId' => $row->job_id, 'outcome' => $row->outcome,
                ],
            ];
        })->all();
    }

    private function claim(string $id): ?object
    {
        return DB::transaction(function () use ($id): ?object {
            $row = DB::table('weather_monitor_subscriptions')->where('id', $id)->lockForUpdate()->first();
            if ($row === null || ! $row->enabled || CarbonImmutable::parse($row->next_attempt_at, 'UTC')->isFuture()
                || ($row->lease_token !== null && CarbonImmutable::parse($row->leased_at, 'UTC')->greaterThan(now('UTC')->subMinutes(5)))) {
                return null;
            }
            $this->assertRow($row);
            $row->lease_token = (string) Str::uuid();
            DB::table('weather_monitor_subscriptions')->where('id', $id)->update([
                'lease_token' => $row->lease_token, 'leased_at' => $this->now(), 'updated_at' => $this->now(),
            ]);

            return $row;
        });
    }

    private function advance(object $row): string
    {
        $settled = false;
        $user = null;
        try {
            $user = User::query()->find($row->created_by);
            if (! $this->eligible($user, $row)) {
                $settled = true;

                return $this->suspend($row);
            }
            if ($row->run_id === null) {
                $startedAt = CarbonImmutable::now('UTC');
                $row->run_id = (string) Str::uuid();
                if (! $this->write($row, [
                    'run_id' => $row->run_id, 'job_id' => null, 'status' => 'running',
                    'last_started_at' => $startedAt->format('Y-m-d H:i:s.u'), 'last_finished_at' => null, 'message' => null,
                    'next_run_at' => $startedAt->addSeconds(self::INTERVAL_SECONDS)->format('Y-m-d H:i:s.u'),
                ])) {
                    $settled = true;

                    return 'cancelled';
                }
                $row->job_id = null;
            }
            try {
                if ($row->job_id === null) {
                    $job = $this->monitor->create($user, $row->operation_id, resumePending: true)['job'];
                    $row->job_id = $job['id'];
                    if (! $this->write($row, ['job_id' => $row->job_id])) {
                        $settled = true;

                        return 'cancelled';
                    }
                } else {
                    $this->monitor->detail($user, $row->job_id, $row->operation_id, 0, 1);
                }
                if (! $this->current($row)) {
                    $settled = true;

                    return 'cancelled';
                }
                $batch = $this->monitor->process($user, $row->job_id, null);
                $job = $batch['job'];
                if ($job['pending'] + $job['running'] > 0) {
                    $outcome = $this->wait($row, $batch['retryAt'], $batch['message']);
                } else {
                    $outcome = $job['completed'] === $job['totalPlots'] ? 'completed'
                        : ($job['completed'] + $job['partial'] > 0 ? 'partial' : 'failed');
                    $message = "{$job['completed']} de {$job['totalPlots']} gleba(s) com resultado atual completo. "
                        .'Consulte a operação para lacunas e indícios. Previsão modelada não confirma ocorrência ou dano.';
                    $outcome = $this->finish($user, $row, $outcome, $message);
                }
            } catch (WeatherForecastException $error) {
                if ($error->status === 429) {
                    $outcome = $this->wait($row, now('UTC')->addSeconds($error->retryAfterSeconds)->toISOString(), $error->getMessage());
                } else {
                    Log::warning('Falha em verificação meteorológica agendada.', ['stage' => 'scheduled_provider', 'status' => $error->status]);
                    $outcome = $this->finish($user, $row, 'failed', $error->getMessage());
                }
            } catch (HttpExceptionInterface $error) {
                $outcome = $this->eligible($user, $row)
                    ? $this->finish($user, $row, 'failed', $error->getMessage())
                    : $this->suspend($row);
            }
            $settled = true;

            return $outcome;
        } finally {
            try {
                if (! $settled && $user instanceof User && $row->run_id !== null && $this->current($row)) {
                    Log::error('Falha interna no monitoramento agendado.', ['stage' => 'scheduled_runner']);
                    if ($this->eligible($user, $row)) {
                        $this->finish($user, $row, 'failed', 'A verificação foi interrompida por uma falha interna. Revise a operação antes de tentar novamente.');
                    } else {
                        $this->suspend($row);
                    }
                }
            } finally {
                DB::table('weather_monitor_subscriptions')->where('id', $row->id)->where('lease_token', $row->lease_token)
                    ->update(['lease_token' => null, 'leased_at' => null]);
            }
        }
    }

    private function wait(object $row, ?string $retryAt, ?string $message): string
    {
        $next = now('UTC')->addMinute()->toImmutable();
        if ($retryAt !== null) {
            $next = $next->max(CarbonImmutable::parse($retryAt));
        }

        return $this->write($row, [
            'status' => $retryAt === null ? 'running' : 'paused', 'message' => $message,
            'next_attempt_at' => $next->format('Y-m-d H:i:s.u'),
        ]) ? 'waiting' : 'cancelled';
    }

    private function finish(User $user, object $row, string $outcome, string $message): string
    {
        return DB::transaction(function () use ($user, $row, $outcome, $message): string {
            $this->operation($user, $row->operation_id, true);
            $current = $this->claimed($row)->lockForUpdate()->first();
            if ($current === null) {
                return 'cancelled';
            }
            $next = CarbonImmutable::parse($current->next_run_at, 'UTC')->max(now('UTC')->addMinute());
            $this->claimed($row)->update([
                'run_id' => null, 'status' => $outcome, 'message' => $message, 'last_finished_at' => $this->now(),
                'next_attempt_at' => $next->format('Y-m-d H:i:s.u'), 'updated_at' => $this->now(),
            ]);
            DB::table('weather_monitor_notifications')->insert([
                'id' => $row->run_id, 'subscription_id' => $row->id, 'recipient_id' => $user->getKey(),
                'operation_id' => $row->operation_id, 'job_id' => $row->job_id, 'outcome' => $outcome,
                'message' => $message, 'created_at' => $this->now(),
            ]);

            return $outcome;
        });
    }

    private function suspend(object $row): string
    {
        $updated = $this->claimed($row)->update([
            'enabled' => false, 'revision' => DB::raw('revision + 1'), 'status' => 'suspended',
            'run_id' => null, 'next_run_at' => null, 'next_attempt_at' => null, 'disabled_at' => $this->now(),
            'message' => 'O agendamento foi suspenso porque a conta ou o acesso à operação mudou. É necessária uma nova ativação.',
            'updated_at' => $this->now(),
        ]);
        if ($updated > 0) {
            Log::warning('Agendamento meteorológico suspenso.', ['stage' => 'scheduled_authorization']);
        }

        return $updated > 0 ? 'suspended' : 'cancelled';
    }

    private function eligible(?User $user, object $row): bool
    {
        $fresh = $user === null ? null : User::query()->find($user->getKey());

        return $fresh instanceof User && $fresh->isAccountReady() && $fresh->role !== 'superadmin'
            && DB::table('proagro_operations')->where('id', $row->operation_id)
                ->where('imported_by', $fresh->getKey())->where('status', 'active')->exists();
    }

    private function operation(User $user, string $id, bool $lock = false): object
    {
        $fresh = $lock ? $this->access->lockImporter($user) : User::query()->find($user->getKey());
        abort_unless($fresh instanceof User && $fresh->isAccountReady() && $fresh->role !== 'superadmin',
            403, 'Perfil sem acesso ao agendamento meteorológico.');
        $query = DB::table('proagro_operations')->where('id', $id)->where('imported_by', $user->getKey());
        $operation = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_if($operation === null, 404, 'Operação não encontrada para este perfil.');

        return $operation;
    }

    private function claimed(object $row): Builder
    {
        return DB::table('weather_monitor_subscriptions')->where('id', $row->id)->where('enabled', true)
            ->where('revision', $row->revision)->where('lease_token', $row->lease_token);
    }

    private function current(object $row): bool
    {
        return $this->claimed($row)->exists();
    }

    private function write(object $row, array $values): bool
    {
        return $this->claimed($row)->update([...$values, 'updated_at' => $this->now()]) > 0;
    }

    private function view(User $user, string $operationId, ?object $row): array
    {
        if ($row !== null) {
            $this->assertRow($row);
        }

        return [
            'format' => self::FORMAT, 'viewerId' => (string) $user->getKey(), 'operationId' => $operationId,
            'enabled' => $row === null ? false : (bool) $row->enabled, 'revision' => $row === null ? 0 : (int) $row->revision,
            'intervalSeconds' => self::INTERVAL_SECONDS, 'notifications' => 'in_app',
            'status' => $row->status ?? 'disabled', 'jobId' => $row->job_id ?? null,
            'lastStartedAt' => $this->date($row->last_started_at ?? null), 'lastFinishedAt' => $this->date($row->last_finished_at ?? null),
            'nextRunAt' => $this->date($row->next_run_at ?? null), 'nextAttemptAt' => $this->date($row->next_attempt_at ?? null),
            'message' => $row->message ?? null,
            'providerEnabled' => config('services.open_meteo.enabled') === true, 'providerAvailability' => 'not_checked',
        ];
    }

    private function assertRow(object $row): void
    {
        if (! in_array($row->status, self::STATUSES, true) || (int) $row->revision < 1
            || ((bool) $row->enabled === in_array($row->status, ['disabled', 'suspended'], true))
            || ((bool) $row->enabled && ($row->next_run_at === null || $row->next_attempt_at === null))
            || (! $row->enabled && ($row->next_run_at !== null || $row->next_attempt_at !== null || $row->run_id !== null))) {
            Log::error('Agendamento meteorológico indisponível.', ['stage' => 'invalid_subscription']);
            throw new RuntimeException('O agendamento meteorológico está inconsistente.');
        }
    }

    private function date(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'UTC')->toISOString();
    }

    private function now(): string
    {
        return now('UTC')->format('Y-m-d H:i:s.u');
    }
}
