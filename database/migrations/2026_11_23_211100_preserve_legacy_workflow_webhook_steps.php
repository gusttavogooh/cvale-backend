<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('integration_workflows')->whereNotNull('canvas')->whereNotNull('webhook_id')->orderBy('id')
            ->chunk(100, function ($workflows): void {
                foreach ($workflows as $workflow) {
                    $canvas = json_decode($workflow->canvas, true);
                    if (! $this->isNormalizedLegacyCanvas($canvas)) {
                        continue;
                    }
                    $outputIndex = array_search('output', array_column($canvas['nodes'], 'id'), true);
                    $output = $canvas['nodes'][$outputIndex];
                    array_splice($canvas['nodes'], $outputIndex, 0, [[
                        'id' => 'webhook',
                        'type' => 'webhook',
                        'position' => [
                            'x' => ($canvas['nodes'][$outputIndex - 1]['position']['x'] + $output['position']['x']) / 2,
                            'y' => $output['position']['y'],
                        ],
                        'config' => ['title' => 'Entregar webhook'],
                    ]]);
                    $canvas['edges'] = array_values(array_filter(
                        $canvas['edges'],
                        fn (array $edge): bool => ! ($edge['source'] === 'sandbox' && $edge['target'] === 'output')
                    ));
                    $canvas['edges'][] = ['id' => 'edge-sandbox-webhook', 'source' => 'sandbox', 'target' => 'webhook'];
                    $canvas['edges'][] = ['id' => 'edge-webhook-output', 'source' => 'webhook', 'target' => 'output'];
                    DB::table('integration_workflows')->where('id', $workflow->id)->update([
                        'canvas' => json_encode($canvas, JSON_THROW_ON_ERROR),
                    ]);
                }
            });
    }

    public function down(): void
    {
        // The executable webhook step preserves behavior and must not be removed.
    }

    private function isNormalizedLegacyCanvas(mixed $canvas): bool
    {
        if (! is_array($canvas)
            || array_column($canvas['nodes'] ?? [], 'id') !== ['trigger', 'validation', 'sandbox', 'output']) {
            return false;
        }

        return array_column($canvas['edges'] ?? [], 'id') === [
            'edge-trigger-validation',
            'edge-validation-sandbox',
            'edge-sandbox-output',
        ];
    }
};
