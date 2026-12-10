<?php

namespace App\Services\IntegrationPortal;

use App\Exceptions\IntegrationException;

class WorkflowBindings
{
    public static function valid(array $node, array $nodesById, array $edges): bool
    {
        $bindings = $node['config']['bindings'] ?? [];
        $fields = $node['type'] === 'output' ? ['result'] : (WorkflowPublicQueries::FIELDS[$node['type']] ?? WorkflowPortfolio::FIELDS[$node['type']] ?? WorkflowFileOperations::FIELDS[$node['type']] ?? []);
        if (! is_array($bindings) || array_diff(array_keys($bindings), $fields)) {
            return false;
        }
        foreach ($bindings as $binding) {
            if (! is_array($binding) || count($binding) !== 2 || ! array_key_exists('path', $binding)
                || ! is_string($source = $binding['source'] ?? null)
                || ! in_array($nodesById[$source] ?? null, ['trigger', ...WorkflowPublicQueries::TYPES, ...array_keys(WorkflowPortfolio::FIELDS), ...array_keys(WorkflowFileOperations::FIELDS)], true)
                || ! is_string($path = $binding['path'] ?? '') || strlen($path) > 160
                || ($path !== '' && ! preg_match('/\A[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+){0,11}\z/', $path))
                || ($node['type'] !== 'output' && $path === '')
                || ! in_array([$source, $node['id']], $edges, true)) {
                return false;
            }
        }

        return true;
    }

    public static function resolve(array $binding, array $values, string $field): mixed
    {
        $path = $binding['path'] ?? '';
        $segments = [$binding['source'], ...($path === '' ? [] : explode('.', $path))];
        $value = $values;
        foreach ($segments as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                throw new IntegrationException("O campo vinculado a “{$field}” não foi encontrado na etapa de origem.", 422);
            }
            $value = $value[$segment];
        }

        return $value;
    }
}
