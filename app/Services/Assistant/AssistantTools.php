<?php

namespace App\Services\Assistant;

use App\Exceptions\IntegrationException;
use App\Models\User;
use App\Services\Proagro\PortfolioAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AssistantTools
{
    private const PAGE_SIZE = 50;

    private const CROPS = [
        'algodao', 'alho', 'amendoim', 'arroz', 'aveia', 'banana', 'batata', 'cafe', 'cana-de-acucar',
        'canola', 'cebola', 'centeio', 'cevada', 'feijao', 'fumo', 'girassol', 'laranja', 'maca',
        'mandioca', 'milho', 'soja', 'sorgo', 'tomate', 'trigo', 'triticale', 'uva',
    ];

    private const MONITORING_STATES = ['pending', 'running', 'completed', 'partial', 'failed', 'skipped', 'changed', 'expired', 'inaccessible'];

    public function __construct(private PortfolioAccess $access) {}

    public function choices(User $user, int $offset): array
    {
        return DB::transaction(function () use ($user, $offset): array {
            $owner = $this->actor($user);
            $rows = DB::table('proagro_plots as plot')
                ->join('proagro_operations as operation', 'operation.id', '=', 'plot.operation_id')
                ->where('operation.imported_by', $owner->getKey())->orderBy('plot.id')
                ->offset($offset)->limit(self::PAGE_SIZE + 1)->get(['plot.id', 'plot.num_gleba']);

            return [
                'items' => $rows->take(self::PAGE_SIZE)->map(fn (object $row): array => [
                    'plotId' => $row->id, 'plotNumber' => mb_substr((string) $row->num_gleba, 0, 100),
                ])->all(),
                'nextOffset' => $rows->count() > self::PAGE_SIZE ? $offset + self::PAGE_SIZE : null,
            ];
        });
    }

    public function authorize(User $user, ToolConsent $consent): AuthorizedToolScope
    {
        return DB::transaction(function () use ($user, $consent): AuthorizedToolScope {
            [$operationId, $geometryHash] = $this->currentPlot($user, $consent);

            return new AuthorizedToolScope($consent, $operationId, $geometryHash);
        });
    }

    public function revalidate(User $user, AuthorizedToolScope $scope): void
    {
        DB::transaction(fn () => $this->assertScope($user, $scope));
    }

    public function execute(User $user, AuthorizedToolScope $scope, string $name, ToolArguments $arguments): ToolResult
    {
        if (! in_array($name, $scope->consent->tools, true) || ! in_array($name, ToolPolicy::NAMES, true)) {
            throw new IntegrationException('A IA solicitou uma ferramenta sem consentimento. Nada foi salvo.', 502);
        }
        try {
            return DB::transaction(function () use ($user, $scope, $name, $arguments): ToolResult {
                $this->assertScope($user, $scope);
                [$rows, $coverage] = match ($name) {
                    'read_saved_monitoring' => $this->monitoring($user, $scope, $arguments),
                    'read_declared_agronomy' => $this->agronomy($user, $scope, $arguments),
                    'read_report_metadata' => $this->reports($user, $scope, $arguments),
                };
                if (count($rows) > $arguments->limit) {
                    throw new IntegrationException('A consulta técnica excede o limite de linhas. Reduza o período; nenhum resultado parcial foi salvo.', 422);
                }

                return new ToolResult($name, $rows, $coverage, now('UTC')->toISOString());
            });
        } catch (QueryException) {
            throw new IntegrationException('Não foi possível ler os dados técnicos salvos. Isto é uma falha de consulta, não ausência de registros. Nada foi salvo.', 503);
        }
    }

    private function actor(User $user): User
    {
        $current = $this->access->lockImporter($user);
        abort_unless($current->role === $user->role, 409, 'O perfil da conta mudou. Atualize a sessão.');

        return $current;
    }

    private function currentPlot(User $user, ToolConsent $consent): array
    {
        $owner = $this->actor($user);
        $plot = DB::table('proagro_plots as plot')
            ->join('proagro_operations as operation', 'operation.id', '=', 'plot.operation_id')
            ->where('plot.id', $consent->plotId)->where('operation.imported_by', $owner->getKey())
            ->lockForUpdate()->first(['plot.operation_id']);
        abort_if($plot === null, 404, 'Gleba não encontrada para esta conta.');
        $snapshot = $this->access->plotSnapshot($owner, $consent->plotId);
        abort_if($snapshot === null, 404, 'Gleba não encontrada para esta conta.');

        return [$plot->operation_id, hash('sha256', (string) $snapshot->geometry_wkt)];
    }

    private function assertScope(User $user, AuthorizedToolScope $scope): void
    {
        [$operationId, $geometryHash] = $this->currentPlot($user, $scope->consent);
        abort_unless($operationId === $scope->operationId && hash_equals($scope->geometryHash, $geometryHash),
            409, 'A gleba autorizada mudou. Confira a área e autorize uma nova consulta.');
    }

    private function monitoring(User $user, AuthorizedToolScope $scope, ToolArguments $arguments): array
    {
        $rows = DB::table('weather_monitor_job_plots as result')
            ->join('weather_monitor_jobs as job', 'job.id', '=', 'result.job_id')
            ->where('job.created_by', $user->getKey())->where('job.operation_id', $scope->operationId)
            ->where('result.operation_id', $scope->operationId)->where('result.plot_id', $scope->consent->plotId)
            ->where('job.created_at', '>=', $arguments->from.' 00:00:00')
            ->where('job.created_at', '<', $this->after($arguments->to))
            ->orderByDesc('job.created_at')->orderBy('job.id')->limit($arguments->limit + 1)
            ->get(['result.status', 'result.geometry_hash', 'result.checked_at', 'result.valid_until', 'job.created_at']);
        $data = [];
        foreach ($rows as $row) {
            if (! in_array($row->status, self::MONITORING_STATES, true)) {
                $this->inconsistent();
            }
            $state = $row->status;
            $checked = $this->instant($row->checked_at);
            $valid = $this->instant($row->valid_until);
            if (! hash_equals($scope->geometryHash, (string) $row->geometry_hash)) {
                $state = 'changed';
                $checked = $valid = null;
            } elseif (in_array($state, ['completed', 'partial'], true)) {
                if ($checked === null || $valid === null) {
                    $this->inconsistent();
                }
                if (CarbonImmutable::parse($valid)->lessThanOrEqualTo(now('UTC'))) {
                    $state = 'expired';
                }
            }
            $data[] = [
                'state' => $state, 'recordedAt' => $this->instant($row->created_at, false),
                'checkedAt' => $checked, 'validUntil' => $valid,
            ];
        }

        return [$data, 'Estados meteorológicos persistidos da gleba escolhida, pela data de criação da verificação. Sem medições, conteúdo de previsões ou confirmação de risco atual; registros vencidos permanecem históricos.'];
    }

    private function agronomy(User $user, AuthorizedToolScope $scope, ToolArguments $arguments): array
    {
        $crops = DB::table('proagro_plot_crops')->where('plot_id', $scope->consent->plotId)
            ->where('operation_id', $scope->operationId)->whereBetween('started_on', [$arguments->from, $arguments->to])
            ->orderByDesc('started_on')->orderByDesc('seq')->limit($arguments->limit + 1)
            ->get(['crop', 'started_on', 'created_at']);
        $yields = DB::table('proagro_declared_productivities')->where('owner_id', $user->getKey())
            ->where('operation_id', $scope->operationId)->where('declared_at', '>=', $arguments->from.' 00:00:00')
            ->where('declared_at', '<', $this->after($arguments->to))
            ->orderByDesc('declared_at')->orderByDesc('id')->limit($arguments->limit + 1)
            ->get(['season_year', 'crop_key', 'yield_kg_ha', 'declared_at']);
        $data = [];
        foreach ($crops as $row) {
            $data[] = [
                'kind' => 'plot_crop_change', 'crop' => $this->crop($row->crop),
                'startedOn' => $this->day($row->started_on), 'recordedAt' => $this->instant($row->created_at, false),
            ];
        }
        foreach ($yields as $row) {
            $year = filter_var($row->season_year, FILTER_VALIDATE_INT);
            if ($year === false || $year < 1974 || $year > 2100
                || ! is_numeric($row->yield_kg_ha) || ! is_finite((float) $row->yield_kg_ha)
                || (float) $row->yield_kg_ha <= 0 || (float) $row->yield_kg_ha > 1000000) {
                $this->inconsistent();
            }
            $data[] = [
                'kind' => 'declared_operation_yield', 'crop' => $this->crop($row->crop_key),
                'seasonYear' => $year, 'yieldKgHa' => (float) $row->yield_kg_ha,
                'recordedAt' => $this->instant($row->declared_at, false),
            ];
        }
        usort($data, fn (array $left, array $right): int => strcmp($right['recordedAt'], $left['recordedAt']));

        return [$data, 'Mudanças de cultura da gleba pelo início de vigência no período; produtividade obtida declarada da operação correspondente pela data da declaração. Não é produtividade medida da gleba, previsão, estimativa ou histórico de terceiros. Culturas fora do catálogo aparecem como other, sem texto livre.'];
    }

    private function reports(User $user, AuthorizedToolScope $scope, ToolArguments $arguments): array
    {
        $rows = DB::table('climate_occurrence_reports')->where('user_id', $user->getKey())
            ->where('operation_id', $scope->operationId)->where('plot_id', $scope->consent->plotId)
            ->where('from_date', '>=', $arguments->from)->where('to_date', '<=', $arguments->to)
            ->orderByDesc('created_at')->orderBy('id')->limit($arguments->limit + 1)
            ->get(['from_date', 'to_date', 'created_at', 'geometry_hash']);
        $data = [];
        foreach ($rows as $row) {
            $from = $this->day($row->from_date);
            $to = $this->day($row->to_date);
            if ($from > $to) {
                $this->inconsistent();
            }
            $data[] = [
                'kind' => 'saved_climate_occurrence_report', 'from' => $from, 'to' => $to,
                'createdAt' => $this->instant($row->created_at, false),
                'matchesCurrentGeometry' => hash_equals($scope->geometryHash, (string) $row->geometry_hash),
            ];
        }

        return [$data, 'Somente metadados de relatórios de ocorrências climáticas já salvos, inteiramente contidos no período. Não inclui laudos, PDFs, nomes, identificadores, arquivos privados, séries ou conteúdo dos relatórios.'];
    }

    private function crop(mixed $value): string
    {
        if (! is_string($value) || strlen($value) > 160) {
            return 'other';
        }
        $key = str_replace([' ', '_'], '-', strtolower(Str::ascii(trim($value))));

        return in_array($key, self::CROPS, true) ? $key : 'other';
    }

    private function after(string $day): string
    {
        return CarbonImmutable::parse($day, 'UTC')->addDay()->format('Y-m-d H:i:s');
    }

    private function day(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $this->inconsistent();
        }

        return $value;
    }

    private function instant(mixed $value, bool $nullable = true): ?string
    {
        if ($value === null && $nullable) {
            return null;
        }
        if (! is_string($value)
            || ! preg_match('/\A(\d{4}-\d{2}-\d{2})[ T](\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?(?:Z|\+00:00)?\z/', $value, $parts)
            || (int) $parts[2] > 23 || (int) $parts[3] > 59 || (int) $parts[4] > 59) {
            $this->inconsistent();
        }
        $this->day($parts[1]);

        return CarbonImmutable::parse($value, 'UTC')->toISOString();
    }

    private function inconsistent(): never
    {
        throw new IntegrationException('Os dados técnicos salvos estão inconsistentes. Isto não é ausência de registros; nada foi salvo.', 503);
    }
}
