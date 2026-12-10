<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $types = ['trigger', 'validation', 'sandbox', 'output'];
        $titles = [
            'trigger' => 'Receber gatilho',
            'validation' => 'Validar entrada',
            'sandbox' => 'Verificar sandbox',
            'output' => 'Registrar conclusão',
        ];

        DB::table('integration_workflows')->whereNotNull('canvas')->orderBy('id')
            ->chunk(100, function ($workflows) use ($types, $titles): void {
                foreach ($workflows as $workflow) {
                    $canvas = json_decode($workflow->canvas, true);
                    if (! is_array($canvas) || count($canvas['nodes'] ?? []) !== 4 || isset($canvas['edges'])) {
                        continue;
                    }
                    $nodeTypes = array_column($canvas['nodes'], 'id');
                    if ($nodeTypes !== $types) {
                        continue;
                    }
                    $legacy = collect($canvas['nodes'])->every(
                        fn (array $node): bool => array_keys($node) === ['id', 'position']
                    );
                    if (! $legacy) {
                        continue;
                    }
                    $nodes = array_map(fn (array $node): array => [
                        'id' => $node['id'],
                        'type' => $node['id'],
                        'position' => $node['position'],
                        'config' => ['title' => $titles[$node['id']]],
                    ], $canvas['nodes']);
                    $edges = [];
                    for ($index = 0; $index < count($types) - 1; $index++) {
                        $edges[] = [
                            'id' => "edge-{$types[$index]}-{$types[$index + 1]}",
                            'source' => $types[$index],
                            'target' => $types[$index + 1],
                        ];
                    }
                    DB::table('integration_workflows')->where('id', $workflow->id)->update([
                        'canvas' => json_encode(compact('nodes', 'edges'), JSON_THROW_ON_ERROR),
                    ]);
                }
            });
    }

    public function down(): void
    {
        // Normalized canvases remain valid and must not be made lossy again.
    }
};
