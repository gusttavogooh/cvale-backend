<?php

namespace App\Services\IntegrationPortal;

use App\Models\IntegrationWorkflow;

class WorkflowGraph
{
    private const NODE_TYPES = ['trigger', 'validation', 'sandbox', 'webhook', 'output', ...WorkflowPublicQueries::TYPES];

    public static function operationalOnly(string $type): bool
    {
        return str_starts_with($type, 'portfolio_') || isset(WorkflowWeatherAndSatellite::FIELDS[$type]);
    }

    /**
     * @return array{nodes: array<int, array<string, mixed>>, edges: array<int, array<string, string>>}
     */
    public static function for(IntegrationWorkflow $workflow): array
    {
        return $workflow->canvas ?? self::default($workflow->webhook_id !== null);
    }

    /**
     * @return array{nodes: array<int, array<string, mixed>>, edges: array<int, array<string, string>>}
     */
    public static function default(bool $withWebhook = false): array
    {
        $types = ['trigger', 'validation', 'sandbox'];
        if ($withWebhook) {
            $types[] = 'webhook';
        }
        $types[] = 'output';
        $titles = [
            'trigger' => 'Receber gatilho',
            'validation' => 'Validar entrada',
            'sandbox' => 'Verificar sandbox',
            'webhook' => 'Entregar webhook',
            'output' => 'Registrar conclusão',
        ];
        $nodes = [];
        foreach ($types as $index => $type) {
            $nodes[] = [
                'id' => $type,
                'type' => $type,
                'position' => ['x' => $index * 250, 'y' => 20],
                'config' => ['title' => $titles[$type]],
            ];
        }
        $edges = [];
        for ($index = 0; $index < count($types) - 1; $index++) {
            $edges[] = [
                'id' => "edge-{$types[$index]}-{$types[$index + 1]}",
                'source' => $types[$index],
                'target' => $types[$index + 1],
            ];
        }

        return compact('nodes', 'edges');
    }

    public static function validationError(mixed $canvas): ?string
    {
        if (! is_array($canvas) || ! isset($canvas['nodes'], $canvas['edges'])
            || ! is_array($canvas['nodes']) || ! is_array($canvas['edges'])) {
            return 'O canvas deve conter as listas nodes e edges.';
        }
        $nodes = $canvas['nodes'];
        $edges = $canvas['edges'];
        if (! array_is_list($nodes) || count($nodes) < 2 || count($nodes) > 20) {
            return 'O canvas deve conter entre 2 e 20 nodes.';
        }
        if (! array_is_list($edges) || count($edges) > 40) {
            return 'O canvas deve conter no máximo 40 edges.';
        }

        $nodeIds = [];
        $types = [];
        foreach ($nodes as $node) {
            if (! is_array($node)
                || ! is_string($node['id'] ?? null) || $node['id'] === '' || strlen($node['id']) > 100
                || ! is_string($node['type'] ?? null)
                || (! in_array($node['type'], self::NODE_TYPES, true)
                    && ! isset(WorkflowPortfolio::FIELDS[$node['type']])
                    && ! isset(WorkflowFileOperations::FIELDS[$node['type']]))
                || ! is_array($node['position'] ?? null)
                || ! self::validCoordinate($node['position']['x'] ?? null)
                || ! self::validCoordinate($node['position']['y'] ?? null)
                || ! is_array($node['config'] ?? null)
                || ! is_string($node['config']['title'] ?? null)
                || trim($node['config']['title']) === ''
                || strlen($node['config']['title']) > 100) {
                return 'Cada node deve ter id, type válido, position entre -5000 e 5000 e config.title.';
            }
            if (isset($nodeIds[$node['id']])) {
                return 'Os IDs dos nodes devem ser únicos.';
            }
            if (self::operationalOnly($node['type'])) {
                return 'O conector '.$node['type'].' é exclusivo de perfis operacionais e indisponível para cvale-api.';
            }
            if (in_array($node['type'], WorkflowPublicQueries::TYPES, true)
                && ! WorkflowPublicQueries::parametersValid($node['type'], $node['config']['parameters'] ?? [], $node['config']['bindings'] ?? [])) {
                return 'Informe os parâmetros ou vincule uma origem para os campos obrigatórios de cada consulta.';
            }
            if (isset(WorkflowPortfolio::FIELDS[$node['type']]) && ! WorkflowPortfolio::valid($node)) {
                return 'Revise os parâmetros e a autorização do nó Proagro.';
            }
            if (isset(WorkflowFileOperations::FIELDS[$node['type']]) && ! WorkflowFileOperations::valid($node)) {
                return 'Informe ou vincule um UUID de arquivo e revise a autorização do nó.';
            }
            $nodeIds[$node['id']] = $node['type'];
            $types[] = $node['type'];
        }
        if (count(array_keys($types, 'trigger', true)) !== 1) {
            return 'O canvas deve conter exatamente um node do tipo trigger.';
        }
        if (! in_array('output', $types, true)) {
            return 'O canvas deve conter pelo menos um node do tipo output.';
        }

        $edgeIds = [];
        $links = [];
        $adjacency = array_fill_keys(array_keys($nodeIds), []);
        $indegree = array_fill_keys(array_keys($nodeIds), 0);
        foreach ($edges as $edge) {
            if (! is_array($edge)
                || ! is_string($edge['id'] ?? null) || $edge['id'] === '' || strlen($edge['id']) > 100
                || ! is_string($edge['source'] ?? null) || ! is_string($edge['target'] ?? null)) {
                return 'Cada edge deve ter id, source e target válidos.';
            }
            if (isset($edgeIds[$edge['id']])) {
                return 'Os IDs das edges devem ser únicos.';
            }
            $edgeIds[$edge['id']] = true;
            if (! isset($nodeIds[$edge['source']]) || ! isset($nodeIds[$edge['target']])) {
                return 'Toda edge deve referenciar nodes existentes.';
            }
            if ($edge['source'] === $edge['target']) {
                return 'Edges não podem ligar um node a ele mesmo.';
            }
            $adjacency[$edge['source']][] = $edge['target'];
            $links[] = [$edge['source'], $edge['target']];
            $indegree[$edge['target']]++;
        }

        $queue = array_keys(array_filter($indegree, fn (int $degree): bool => $degree === 0));
        $visited = 0;
        while ($queue !== []) {
            $id = array_shift($queue);
            $visited++;
            foreach ($adjacency[$id] as $target) {
                $indegree[$target]--;
                if ($indegree[$target] === 0) {
                    $queue[] = $target;
                }
            }
        }
        if ($visited !== count($nodes)) {
            return 'O canvas deve ser acíclico.';
        }

        $triggerId = $nodes[array_search('trigger', $types, true)]['id'];
        $reachable = [];
        $queue = [$triggerId];
        while ($queue !== []) {
            $id = array_shift($queue);
            if (isset($reachable[$id])) {
                continue;
            }
            $reachable[$id] = true;
            array_push($queue, ...$adjacency[$id]);
        }
        if (count($reachable) !== count($nodes)) {
            return 'Todos os nodes devem ser alcançáveis a partir do trigger.';
        }
        foreach ($nodes as $node) {
            if (! WorkflowBindings::valid($node, $nodeIds, $links)) {
                return 'Vincule cada campo a uma etapa de dados diretamente conectada, com um caminho válido.';
            }
        }

        return null;
    }

    /**
     * @param  array{nodes: array<int, array<string, mixed>>, edges: array<int, array<string, string>>}  $canvas
     * @return array<int, array<string, mixed>>
     */
    public static function topologicalNodes(array $canvas): array
    {
        $nodesById = [];
        $order = [];
        foreach ($canvas['nodes'] as $index => $node) {
            $nodesById[$node['id']] = $node;
            $order[$node['id']] = $index;
        }
        $adjacency = array_fill_keys(array_keys($nodesById), []);
        $indegree = array_fill_keys(array_keys($nodesById), 0);
        foreach ($canvas['edges'] as $edge) {
            $adjacency[$edge['source']][] = $edge['target'];
            $indegree[$edge['target']]++;
        }
        $queue = array_keys(array_filter($indegree, fn (int $degree): bool => $degree === 0));
        usort($queue, fn (string $left, string $right): int => $order[$left] <=> $order[$right]);
        $sorted = [];
        while ($queue !== []) {
            $id = array_shift($queue);
            $sorted[] = $nodesById[$id];
            foreach ($adjacency[$id] as $target) {
                $indegree[$target]--;
                if ($indegree[$target] === 0) {
                    $queue[] = $target;
                    usort($queue, fn (string $left, string $right): int => $order[$left] <=> $order[$right]);
                }
            }
        }

        return $sorted;
    }

    private static function validCoordinate(mixed $coordinate): bool
    {
        return (is_int($coordinate) || is_float($coordinate))
            && is_finite((float) $coordinate)
            && $coordinate >= -5000
            && $coordinate <= 5000;
    }
}
