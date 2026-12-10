<?php

namespace App\Services\IntegrationPortal;

use App\Exceptions\IntegrationException;
use App\Models\IntegrationWorkflow;
use App\Models\IntegrationWorkflowRun;
use App\Services\Integrations\PublicProviderException;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

class WorkflowRunner
{
    public function __construct(
        private readonly WebhookDelivery $webhookDelivery,
        private readonly WorkflowPublicQueries $queries,
        private readonly WorkflowPortfolio $portfolio,
        private readonly WorkflowFileOperations $fileOperations,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function execute(
        IntegrationWorkflow $workflow,
        array $input,
        string $triggerType,
        ?string $replayOfId = null,
    ): IntegrationWorkflowRun {
        $startedAt = now();
        $started = hrtime(true);
        $run = IntegrationWorkflowRun::query()->create([
            'workflow_id' => $workflow->id,
            'user_id' => $workflow->user_id,
            'replay_of_id' => $replayOfId,
            'correlation_id' => (string) Str::uuid(),
            'trigger_type' => $triggerType,
            'status' => 'running',
            'input' => $input,
            'steps' => [],
            'started_at' => $startedAt,
        ]);
        $steps = [];
        $values = [];
        $status = 'success';
        $output = [
            'environment' => 'sandbox',
            'status' => 'operational',
            'correlationId' => $run->correlation_id,
        ];
        $nodes = WorkflowGraph::topologicalNodes(WorkflowGraph::for($workflow));
        foreach ($nodes as $node) {
            if (WorkflowGraph::operationalOnly($node['type'])) {
                $status = 'failed';
                $steps[] = $this->step($node['id'], $node['config']['title'], 'failed', 'Conector indisponível para cvale-api. Remova a etapa operacional.');
                break;
            }
        }
        foreach ($nodes as $node) {
            if ($status === 'failed') {
                break;
            }
            $title = $node['config']['title'];
            if ($node['type'] === 'trigger') {
                $values[$node['id']] = $input;
                $steps[] = $this->step($node['id'], $title, 'success', 'Execução aceita e identificada.');
            } elseif ($node['type'] === 'validation') {
                $steps[] = $this->step($node['id'], $title, 'success', count($input).' campo(s) sintético(s) validados.');
            } elseif ($node['type'] === 'sandbox') {
                $steps[] = $this->step($node['id'], $title, 'success', 'Ambiente AgroHorizon operacional.');
            } elseif ($node['type'] === 'output') {
                if (isset($node['config']['bindings']['result'])) {
                    try {
                        $output['results'][$node['id']] = WorkflowBindings::resolve($node['config']['bindings']['result'], $values, 'resultado');
                    } catch (IntegrationException $error) {
                        $status = 'failed';
                        $steps[] = $this->step($node['id'], $title, 'failed', $error->getMessage());
                        break;
                    }
                }
                $steps[] = $this->step($node['id'], $title, 'success', 'Conclusão registrada com sucesso.');
            } elseif (in_array($node['type'], WorkflowPublicQueries::TYPES, true)
                || isset(WorkflowPortfolio::FIELDS[$node['type']]) || isset(WorkflowFileOperations::FIELDS[$node['type']])) {
                try {
                    $parameters = $node['config']['parameters'] ?? [];
                    foreach ($node['config']['bindings'] ?? [] as $field => $binding) {
                        $value = WorkflowBindings::resolve($binding, $values, $field);
                        if (is_array($value) && WorkflowPortfolio::acceptsStructuredBinding($node['type'], $field)) {
                            $parameters[$field] = $value;

                            continue;
                        }
                        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
                            throw new IntegrationException("O campo vinculado a “{$field}” deve ser texto ou número.", 422);
                        }
                        $parameters[$field] = (string) $value;
                    }
                    $isPublic = in_array($node['type'], WorkflowPublicQueries::TYPES, true);
                    $result = match (true) {
                        $isPublic => $this->queries->execute($node['type'], $parameters, (string) $workflow->user_id),
                        isset(WorkflowPortfolio::FIELDS[$node['type']]) => $this->portfolio->execute($node, $parameters, (string) $workflow->user_id, $triggerType),
                        default => $this->fileOperations->execute($node, $parameters, (string) $workflow->user_id, $triggerType),
                    };
                    $values[$node['id']] = $result;
                    $output['nodeData'][$node['id']] = $result;
                    if ($isPublic) {
                        $output['publicQueries'][$node['type']] = $result;
                    }
                    $detail = match ($node['type']) {
                        'zarc' => 'Safra localizada no catálogo oficial. Não é uma avaliação de risco.',
                        'sicor' => count($result['rows']).' registro(s) agregado(s).'.($result['truncated'] ? ' Resultado parcial.' : ''),
                        'weather' => count($result['daily']).' dia(s) de previsão retornados pela OpenWeather.',
                        'weather_summary' => 'Resumo meteorológico retornado pela OpenWeather.',
                        'weather_location' => $result['name'] === null ? 'Nenhum local encontrado.' : 'Local encontrado pela OpenWeather.',
                        'zarc_risk' => match ($result['status']) {
                            'snapshot_unavailable' => 'Não há snapshot publicado para a seleção. Isso não indica ausência de risco.',
                            default => count($result['rows']).' registro(s) do snapshot ZARC.',
                        },
                        'zarc_snapshots' => count($result['snapshots']).' snapshot(s) publicado(s) do ZARC.',
                        WorkflowPortfolio::WRITE => 'Situação da operação atualizada.',
                        'portfolio_operations', 'portfolio_map', 'portfolio_geometry' => 'Consulta realizada no escopo do perfil operacional.',
                        'official_weather_current' => 'Observações oficiais consultadas para a gleba.',
                        'official_weather_saved' => $result['history'] === null ? 'Não há histórico salvo para esta gleba e período.' : 'Histórico oficial salvo consultado.',
                        'official_weather_acquire' => 'Histórico oficial adquirido e salvo.',
                        'file_content' => 'Conteúdo disponível por referência autenticada.',
                        'portfolio_validate_spreadsheet' => 'Prévia da importação retornada.',
                        'portfolio_import_spreadsheet' => 'Importação de operações concluída.',
                        'proagro_forecast_saved' => 'Previsão salva consultada no escopo da gleba.',
                        'proagro_forecast_refresh' => 'Previsão da gleba solicitada.',
                        'forecast_configuration' => 'Configuração de previsão consultada.',
                        'forecast_intelligence' => 'Previsão consultada para as áreas autorizadas.',
                        'copernicus_configuration', 'copernicus_index_legend' => 'Metadados Copernicus consultados.',
                        'copernicus_search_scenes' => 'Busca de cenas Copernicus concluída.',
                        'copernicus_pixel_inspect' => 'Consulta de pixel Copernicus concluída.',
                    };
                    $steps[] = $this->step($node['id'], $title, 'success', $detail);
                } catch (PublicProviderException|IntegrationException $error) {
                    $status = 'failed';
                    $steps[] = $this->step($node['id'], $title, 'failed', $error->getMessage());
                    break;
                } catch (HttpException $error) {
                    if (! in_array($error->getStatusCode(), [403, 404, 409, 422, 429], true)) {
                        throw $error;
                    }
                    $status = 'failed';
                    $steps[] = $this->step($node['id'], $title, 'failed', $error->getMessage());
                    break;
                }
            } elseif ($node['type'] === 'webhook') {
                $webhook = $workflow->webhook()->first();
                if (! $webhook || ! $webhook->active) {
                    $status = 'failed';
                    $steps[] = $this->step($node['id'], $title, 'failed', 'O webhook vinculado está indisponível ou pausado.');
                    break;
                }
                $delivery = $this->webhookDelivery->test($webhook);
                $delivered = $delivery['status'] === 'delivered';
                $output['webhookDelivery'] = $delivery;
                $steps[] = $this->step(
                    $node['id'],
                    $title,
                    $delivered ? 'success' : 'failed',
                    $delivered
                        ? "Evento entregue com HTTP {$delivery['httpStatus']} em {$delivery['durationMs']} ms."
                        : ($delivery['error'] ?? 'A entrega do webhook falhou.'),
                );
                if (! $delivered) {
                    $status = 'failed';
                    break;
                }
            }
        }

        $duration = max(0, (int) round((hrtime(true) - $started) / 1_000_000));
        $run->forceFill([
            'status' => $status,
            'output' => $output,
            'steps' => $steps,
            'duration_ms' => $duration,
            'finished_at' => now(),
        ])->save();
        $workflow->forceFill([
            'last_run_status' => $status,
            'last_run_duration_ms' => $duration,
            'last_run_at' => now(),
        ])->save();

        return $run->fresh(['workflow:id,name']);
    }

    /**
     * @return array{key: string, name: string, status: string, detail: string}
     */
    private function step(string $key, string $name, string $status, string $detail): array
    {
        return compact('key', 'name', 'status', 'detail');
    }
}
