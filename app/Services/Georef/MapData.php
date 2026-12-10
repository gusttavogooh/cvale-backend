<?php

namespace App\Services\Georef;

use App\Exceptions\IntegrationException;
use App\Models\User;
use App\Services\Proagro\Geometry;
use App\Services\Proagro\PlotCrops;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

class MapData
{
    private const PROTECTED_FIELDS = [
        'proagro_role', 'operation_id', 'operationId', 'ref_bacen', 'num_gleba',
        'imported_by', 'target_user_ids', 'source_data', 'importedPlot',
        'cropName', 'crop', 'cultura', 'financedCrop', 'currentCrop', 'currentCropSince',
    ];

    public function __construct(private Geometry $geometry, private PlotCrops $crops) {}

    public function page(User $user, array $filters): array
    {
        $imported = $this->plots($user, $filters);
        $registered = $this->registered($user, $filters);
        $importedCount = (clone $imported)->count();
        $registeredCount = (clone $registered)->count();
        if (isset($filters['vectorId']) || isset($filters['operationId'])) {
            abort_if($importedCount + $registeredCount === 0, 404, 'Área não encontrada para este perfil.');
        }
        $offset = (int) ($filters['offset'] ?? 0);
        $limit = (int) ($filters['limit'] ?? 250);
        $importedSize = min($limit, max(0, $importedCount - $offset));
        $plots = $importedSize > 0
            ? $imported->orderBy('plot.id')->offset($offset)->limit($importedSize)->get([
                'plot.id as plot_id', 'plot.num_gleba', 'plot.geometry_wkt',
                'operation.id as operation_id', 'operation.imported_by', 'operation.categoria',
                'operation.cultura', 'operation.ref_bacen', 'operation.associado_nome',
                'operation.central', 'operation.cooperativa_nome', 'operation.cidade', 'operation.uf',
                'operation.valor_contratado', 'operation.area_financiada', 'operation.ciclo_cultivar',
                'operation.data_inicio_plantio', 'operation.data_final_plantio', 'operation.data_vencimento',
                'operation.status', 'registration.id as registration_id', 'registration.name',
                'registration.field_type', 'registration.description', 'registration.color',
                'registration.management_data',
            ])
            : collect();
        $saved = $limit > $plots->count()
            ? $registered->orderBy('vector.id')->offset(max(0, $offset - $importedCount))
                ->limit($limit - $plots->count())->get('vector.*')
            : collect();
        $currentCrops = [];
        foreach ($this->crops->currentForOperations($plots->pluck('operation_id')->unique()->all()) as $items) {
            foreach ($items as $item) {
                $currentCrops[$item['plotId']] = $item;
            }
        }
        $vectors = [];
        $points = [];
        $invalidImported = 0;
        $invalidPoints = 0;
        $targets = $saved->isEmpty() ? collect() : DB::table('georef_vector_targets')
            ->whereIn('vector_id', $saved->pluck('id'))->get()->groupBy('vector_id');
        $includeAvatar = ($filters['detail'] ?? '') === 'full' && isset($filters['vectorId']);
        foreach ($plots as $plot) {
            $shape = $this->geometry->parse($plot->geometry_wkt);
            if ($shape === null) {
                $invalidImported++;

                continue;
            }
            $metadata = $this->importedMetadata($plot, $currentCrops[$plot->plot_id] ?? null);
            if (! $includeAvatar) {
                unset($metadata['avatarImage']);
            }
            $feature = [
                'type' => 'Feature', 'id' => 'proagro-'.$plot->plot_id,
                'geometry' => $shape,
                'properties' => [
                    'id' => 'proagro-'.$plot->plot_id,
                    'name' => $plot->name ?? "{$metadata['cropName']} - ".($plot->ref_bacen ?: 'Identificação pendente')." - Gleba {$plot->num_gleba}",
                    'fieldType' => $plot->field_type ?? 'cvale_proagro',
                    'description' => $plot->description ?? 'Área importada da carteira Proagro.',
                    'color' => $plot->color ?? '#16a34a',
                    'canEdit' => $user->role === 'superadmin' || (string) $plot->imported_by === (string) $user->getKey(),
                    'managementData' => $metadata, 'source' => 'proagro', 'targetPage' => 'both',
                    'targetUserId' => (string) $plot->imported_by,
                    'targetUserIds' => [(string) $plot->imported_by],
                ],
            ];
            $vectors[] = $feature;
            $point = $this->point($feature);
            if ($point === null) {
                $invalidPoints++;
            } else {
                $points[] = $point;
            }
        }
        foreach ($saved as $row) {
            $shape = $this->geometry->fromGeoJson($this->decode($row->geometry));
            if ($shape === null) {
                $invalidPoints++;

                continue;
            }
            $assigned = ($targets[$row->id] ?? collect())->pluck('user_id')->map(fn ($id) => (string) $id)->all();
            $metadata = $this->decode($row->management_data);
            if (! $includeAvatar) {
                unset($metadata['avatarImage']);
            }
            $feature = [
                'type' => 'Feature', 'id' => $row->id, 'geometry' => $shape,
                'properties' => [
                    'id' => $row->id, 'name' => $row->name, 'fieldType' => $row->field_type,
                    'description' => $row->description, 'color' => $row->color,
                    'managementData' => (object) $metadata,
                    'source' => 'user', 'targetPage' => $row->target_page,
                    'targetUserId' => $assigned[0] ?? null, 'targetUserIds' => $assigned,
                    'canEdit' => $user->role === 'superadmin'
                        || (string) $row->created_by === (string) $user->getKey()
                        || in_array((string) $user->getKey(), $assigned, true),
                ],
            ];
            $vectors[] = $feature;
            $point = $this->point($feature);
            if ($point === null) {
                $invalidPoints++;
            } else {
                $points[] = $point;
            }
        }

        return [
            'vectors' => ['type' => 'FeatureCollection', 'features' => $vectors],
            'points' => ['type' => 'FeatureCollection', 'features' => $points],
            'talhoesLoadError' => $invalidPoints + $invalidImported > 0 ? 'Algumas áreas possuem geometria inválida e não foram exibidas.' : null,
            'importedPlotCoverage' => ['total' => $plots->count(), 'invalid' => $invalidImported],
            'vectorPointCoverage' => ['total' => $plots->count() + $saved->count(), 'invalid' => $invalidPoints + $invalidImported],
            'pagination' => ['nextOffset' => $offset + $limit < $importedCount + $registeredCount ? $offset + $limit : null],
        ];
    }

    public function areas(User $user): array
    {
        $result = [
            'features' => [], 'talhoesLoadError' => null,
            'importedPlotCoverage' => ['total' => 0, 'invalid' => 0],
            'vectorPointCoverage' => ['total' => 0, 'invalid' => 0],
        ];
        $offset = 0;
        do {
            $page = $this->page($user, ['page' => 'firepage', 'offset' => $offset, 'limit' => 250]);
            array_push($result['features'], ...$page['vectors']['features']);
            $result['talhoesLoadError'] ??= $page['talhoesLoadError'];
            foreach (['importedPlotCoverage', 'vectorPointCoverage'] as $key) {
                $result[$key]['total'] += $page[$key]['total'];
                $result[$key]['invalid'] += $page[$key]['invalid'];
            }
            $offset = $page['pagination']['nextOffset'];
        } while ($offset !== null);

        return $result;
    }

    public function update(User $user, array $data): array
    {
        return DB::transaction(function () use ($user, $data): array {
            $actor = User::query()->lockForUpdate()->findOrFail($user->getKey());
            abort_unless($actor->isAccountReady(), 403, 'Conta sem permissão para editar áreas.');
            $imported = str_starts_with($data['id'], 'proagro-');
            $plot = null;
            if ($imported) {
                $plot = $this->plots($actor, ['vectorId' => $data['id']])
                    ->lockForUpdate()->first(['plot.id', 'operation.imported_by']);
                abort_if($plot === null, 404, 'Área não encontrada para este perfil.');
                $row = DB::table('georef_vectors')->where('plot_id', $plot->id)->lockForUpdate()->first();
            } else {
                $row = $this->registered($actor, ['vectorId' => $data['id']])->lockForUpdate()->first('vector.*');
                abort_if($row === null, 404, 'Área não encontrada para este perfil.');
                $assigned = DB::table('georef_vector_targets')->where('vector_id', $row->id)
                    ->where('user_id', $actor->getKey())->exists();
                abort_unless($actor->role === 'superadmin' || $assigned
                    || (string) $row->created_by === (string) $actor->getKey(), 403, 'Você não pode editar esta área.');
            }
            $metadata = $this->decode($row?->management_data);
            $incoming = $data['managementData'] ?? [];
            foreach (self::PROTECTED_FIELDS as $key) {
                if ($imported || ! in_array($key, ['cropName', 'crop', 'cultura'], true)) {
                    unset($incoming[$key]);
                }
            }
            $payload = [
                'name' => trim($data['name']), 'field_type' => $data['fieldType'] ?? null,
                'description' => $data['description'] ?? null, 'color' => $data['color'],
                'management_data' => json_encode(array_replace($metadata, $incoming), JSON_THROW_ON_ERROR),
                'updated_by' => $actor->getKey(), 'updated_at' => now('UTC'),
            ];
            $id = $row?->id ?? (string) Str::uuid();
            if ($row === null) {
                DB::table('georef_vectors')->insert([
                    ...$payload, 'id' => $id, 'plot_id' => $plot->id,
                    'created_by' => $actor->getKey(), 'created_at' => now('UTC'),
                ]);
            } else {
                DB::table('georef_vectors')->where('id', $id)->update($payload);
            }
            DB::table('georef_vector_changes')->insert([
                'vector_id' => $id, 'actor_id' => $actor->getKey(),
                'changes' => json_encode([
                    'name' => $payload['name'], 'fieldType' => $payload['field_type'],
                    'description' => $payload['description'], 'color' => $payload['color'],
                    'managementData' => array_replace($metadata, $incoming),
                ], JSON_THROW_ON_ERROR),
                'created_at' => now('UTC'),
            ]);

            return ['ok' => true, 'id' => $data['id']];
        }, attempts: 3);
    }

    private function plots(User $user, array $filters): Builder
    {
        $query = DB::table('proagro_plots as plot')
            ->join('proagro_operations as operation', 'operation.id', '=', 'plot.operation_id')
            ->leftJoin('georef_vectors as registration', 'registration.plot_id', '=', 'plot.id');
        if ($user->role !== 'superadmin') {
            $query->where('operation.imported_by', $user->getKey());
        }
        if (isset($filters['operationId'])) {
            $query->where('operation.id', $filters['operationId']);
        }
        if (isset($filters['vectorId'])) {
            $id = $filters['vectorId'];
            $query->where(str_starts_with($id, 'proagro-') ? 'plot.id' : 'registration.id',
                str_starts_with($id, 'proagro-') ? substr($id, 8) : $id);
        }
        if (isset($filters['vectorIds'])) {
            $ids = $filters['vectorIds'];
            $query->where(function (Builder $scope) use ($ids): void {
                $scope->whereIn('plot.id', array_map(fn (string $id): string => substr($id, 8),
                    array_filter($ids, fn (string $id): bool => str_starts_with($id, 'proagro-'))))
                    ->orWhereIn('registration.id', array_filter($ids, fn (string $id): bool => ! str_starts_with($id, 'proagro-')));
            });
        }

        return $query;
    }

    private function registered(User $user, array $filters): Builder
    {
        $query = DB::table('georef_vectors as vector')->whereNull('vector.plot_id');
        if (isset($filters['operationId']) || str_starts_with($filters['vectorId'] ?? '', 'proagro-')) {
            return $query->whereRaw('1 = 0');
        }
        if (isset($filters['vectorId'])) {
            $query->where('vector.id', $filters['vectorId']);
        }
        if (isset($filters['vectorIds'])) {
            $query->whereIn('vector.id', array_filter($filters['vectorIds'], fn (string $id): bool => ! str_starts_with($id, 'proagro-')));
        }
        if (isset($filters['page'])) {
            $query->whereIn('vector.target_page', [$filters['page'], 'both']);
        }
        if ($user->role !== 'superadmin') {
            $query->where(function (Builder $scope) use ($user): void {
                $scope->where('vector.created_by', $user->getKey())
                    ->orWhereExists(function (Builder $target) use ($user): void {
                        $target->selectRaw('1')->from('georef_vector_targets as target')
                            ->whereColumn('target.vector_id', 'vector.id')
                            ->whereIn('target.user_id', array_unique([$user->getKey(), $user->owner_id ?? $user->getKey()]));
                    });
            });
        }

        return $query;
    }

    private function importedMetadata(stdClass $plot, ?array $current): array
    {
        $saved = array_diff_key($this->decode($plot->management_data), array_flip(self::PROTECTED_FIELDS));

        return [
            'cropName' => $current['crop'] ?? $plot->cultura,
            'financedCrop' => $plot->cultura, 'currentCrop' => $current['crop'] ?? '',
            'currentCropSince' => $current['startedOn'] ?? '',
            'associatedName' => $plot->associado_nome ?? '',
            'groupName' => $plot->cooperativa_nome ?: $plot->central,
            'variety' => $plot->ciclo_cultivar ?? '', 'sowingDate' => $plot->data_inicio_plantio ?? '',
            'plantingEndDate' => $plot->data_final_plantio ?? '', 'operationStatus' => $plot->status,
            'central' => $plot->central ?? '', 'cooperativeName' => $plot->cooperativa_nome ?? '',
            'operationCity' => $plot->cidade ?? '', 'operationUf' => $plot->uf ?? '',
            'contractedValue' => $plot->valor_contratado === null ? '' : (string) $plot->valor_contratado,
            'financedArea' => (string) $plot->area_financiada, 'dueDate' => $plot->data_vencimento ?? '',
            ...$saved,
            'proagro_role' => $plot->categoria, 'operation_id' => $plot->operation_id,
            'ref_bacen' => $plot->ref_bacen, 'num_gleba' => $plot->num_gleba,
            'imported_by' => (string) $plot->imported_by, 'target_user_ids' => [(string) $plot->imported_by],
            'source_data' => ['Cultura' => $plot->cultura, 'Referência Bacen' => $plot->ref_bacen, 'Gleba' => $plot->num_gleba],
        ];
    }

    private function point(array $feature): ?array
    {
        $center = $this->geometry->center($feature['geometry']);

        return $center === null ? null : [
            ...$feature, 'id' => $feature['id'].'-point',
            'geometry' => ['type' => 'Point', 'coordinates' => $center],
        ];
    }

    private function decode(?string $value): array
    {
        if ($value === null) {
            return [];
        }
        $decoded = json_decode($value, true, 64, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new IntegrationException('O cadastro da área está inconsistente. Solicite a revisão do registro.');
        }

        return $decoded;
    }
}
