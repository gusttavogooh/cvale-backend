<?php

namespace App\Services\Proagro;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;
use UnexpectedValueException;

class DeclaredProductivity
{
    private const MAX_OPERATIONS = 60;

    private const MIN_AREA = 0.1;

    private const MAX_AREA = 1000000;

    private const MAX_PRODUCTION = 10000000000;

    private const MAX_YIELD = 1000000;

    private const SATELLITE_UNAVAILABLE = 'A análise por imagens de satélite ainda não está disponível no Laravel.';

    public function __construct(
        private PortfolioAccess $access,
        private PlotCrops $plotCrops,
        private ProductivityCrop $crops,
        private ProductivitySeason $seasons,
        private IbgePamReference $municipality,
    ) {}

    public function validateInput(mixed $body): array
    {
        if (! $body instanceof stdClass) {
            return ['issues' => [$this->issue('body', 'invalid_body', 'Informe um objeto JSON.')]];
        }

        $fields = get_object_vars($body);
        $issues = [];
        foreach (array_keys($fields) as $key) {
            if (! in_array($key, ['operationId', 'productionKg', 'areaHa', 'yieldKgHa'], true)) {
                $issues[] = $this->issue($key, 'unknown_field', 'Campo não reconhecido.');
            }
        }
        $id = is_string($body->operationId ?? null) ? trim($body->operationId) : '';
        if (! Str::isUuid($id)) {
            $issues[] = $this->issue('operationId', 'invalid_operation', 'Identificador de operação inválido.');
        }

        foreach ([
            'productionKg' => [0, self::MAX_PRODUCTION, 'A produção deve ser um número maior que zero, em kg.'],
            'areaHa' => [self::MIN_AREA, self::MAX_AREA, 'A área deve ser um número de, no mínimo, 0,1 hectare.'],
            'yieldKgHa' => [0, self::MAX_YIELD, 'A produtividade deve ser um número maior que zero, em kg/ha.'],
        ] as $field => [$min, $max, $message]) {
            $value = $fields[$field] ?? null;
            if ($value !== null && ((! is_int($value) && ! is_float($value))
                || ! is_finite((float) $value) || $value <= 0 || $value < $min || $value > $max)) {
                $issues[] = $this->issue($field, 'invalid_number', $message);
            }
        }
        if ($issues === [] && ! (($body->productionKg ?? null) !== null && ($body->areaHa ?? null) !== null)
            && ($body->yieldKgHa ?? null) === null) {
            $issues[] = $this->issue('body', 'incomplete', 'Informe a produção (kg) e a área (ha), ou a produtividade (kg/ha).');
        }
        if ($issues !== []) {
            return ['issues' => $issues];
        }

        $input = ['operationId' => strtolower($id)];
        foreach (['productionKg', 'areaHa', 'yieldKgHa'] as $field) {
            if (($fields[$field] ?? null) !== null) {
                $input[$field] = (float) $fields[$field];
            }
        }

        return ['input' => $input];
    }

    public function payload(User $user, string $operationId): array
    {
        return DB::transaction(fn (): array => $this->buildPayload($user, $operationId));
    }

    public function save(User $user, array $input): array
    {
        return DB::transaction(function () use ($user, $input): array {
            $owner = $this->access->lockImporter($user);
            $operation = $this->operation($owner, $input['operationId']);
            $model = $this->models([$operation])[$operation->id];
            $season = $model['season'];
            if ($season === null || $season['year'] < 1974 || $season['year'] > 2100) {
                return ['issues' => [$this->issue(
                    'operationId',
                    'no_season',
                    'Sem data de plantio, colheita ou vencimento válida para identificar a safra desta operação.',
                )]];
            }
            if ($season['harvestDate'] > now('UTC')->addDays(45)->toDateString()) {
                $date = CarbonImmutable::parse($season['harvestDate'], 'UTC')->format('d/m/Y');

                return ['issues' => [$this->issue(
                    'operationId',
                    'season_not_harvested',
                    "A colheita desta safra está prevista para {$date}; informe a produtividade depois da colheita.",
                )]];
            }

            $resolved = $this->resolve($input, $operation, $model['crop']);
            if (isset($resolved['issues'])) {
                return $resolved;
            }

            $query = DB::table('proagro_declared_productivities')
                ->where('owner_id', $owner->getKey())->where('operation_id', $operation->id)
                ->where('season_year', $season['year'])->where('crop_key', $model['crop']['key']);
            $previous = $query->first();
            $history = $previous === null ? [] : $this->history($previous);
            if ($previous !== null) {
                $history[] = [
                    'yieldKgHa' => (float) $previous->yield_kg_ha,
                    'areaHa' => (float) $previous->area_ha,
                    'productionKg' => (float) $previous->production_kg,
                    'declaredBy' => $previous->declared_by,
                    'declaredAt' => $this->instant($previous->declared_at),
                    'origin' => 'importer',
                    'kind' => 'obtained',
                    'mode' => $previous->mode,
                    'areaBasis' => $previous->area_basis,
                ];
                $history = array_slice($history, -10);
            }

            $now = now('UTC')->format('Y-m-d H:i:s.u');
            $values = [
                'production_kg' => $resolved['productionKg'],
                'area_ha' => $resolved['areaHa'],
                'yield_kg_ha' => $resolved['yieldKgHa'],
                'mode' => $resolved['mode'],
                'area_basis' => $resolved['areaBasis'],
                'declared_by' => $owner->getKey(),
                'declared_at' => $now,
                'history' => json_encode($history, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'updated_at' => $now,
            ];
            if ($previous === null) {
                DB::table('proagro_declared_productivities')->insert([
                    'owner_id' => $owner->getKey(),
                    'operation_id' => $operation->id,
                    'season_year' => $season['year'],
                    'crop_key' => $model['crop']['key'],
                    'created_at' => $now,
                    ...$values,
                ]);
            } else {
                $query->update($values);
            }

            return [
                'saved' => true,
                'replaced' => $previous !== null,
                ...$this->buildPayload($owner, $operation->id),
            ];
        }, attempts: 3);
    }

    private function resolve(array $input, stdClass $operation, array $crop): array
    {
        $area = $input['areaHa'] ?? null;
        $areaBasis = 'declared';
        if ($area === null && ! isset($input['productionKg'])) {
            $area = (float) $operation->area_financiada;
            $areaBasis = 'financed';
        }
        if ($area === null || $area < self::MIN_AREA || $area > self::MAX_AREA) {
            return ['issues' => [$this->issue(
                'areaHa',
                'area_required',
                'Informe a área em hectares, entre 0,1 e 1.000.000.',
            )]];
        }
        $area = round($area, 4);
        $mode = isset($input['productionKg']) ? 'production_area' : 'yield_only';
        if ($mode === 'production_area') {
            $production = round($input['productionKg'], 2);
            $yield = round($production / $area, 2);
        } else {
            $yield = round($input['yieldKgHa'], 2);
            $production = round($yield * $area, 2);
        }

        $issues = [];
        if ($mode === 'production_area' && isset($input['yieldKgHa'])
            && ($yield <= 0 || abs($input['yieldKgHa'] - $yield) / $yield > 0.01)) {
            $formatted = number_format($yield, 0, ',', '.');
            $issues[] = $this->issue(
                'yieldKgHa',
                'inconsistent',
                "A produtividade informada não confere com a produção dividida pela área ({$formatted} kg/ha).",
            );
        }
        $formatted = number_format($yield, 0, ',', '.');
        $cropName = mb_strtolower($crop['name']);
        if ($yield < $crop['min']) {
            $minimum = number_format($crop['min'], 0, ',', '.');
            $issues[] = $this->issue(
                'yieldKgHa',
                'yield_below_range',
                "{$formatted} kg/ha está abaixo do mínimo plausível para {$cropName} ({$minimum} kg/ha). Confira a unidade: informe quilos por hectare, não sacas.",
            );
        } elseif ($yield > $crop['max']) {
            $maximum = number_format($crop['max'], 0, ',', '.');
            $issues[] = $this->issue(
                'yieldKgHa',
                'yield_above_range',
                "{$formatted} kg/ha está acima do máximo plausível para {$cropName} ({$maximum} kg/ha). Confira a unidade e os valores informados.",
            );
        }
        if ($issues !== []) {
            return ['issues' => $issues];
        }

        return [
            'areaHa' => $area,
            'productionKg' => $production,
            'yieldKgHa' => $yield,
            'mode' => $mode,
            'areaBasis' => $areaBasis,
        ];
    }

    private function buildPayload(User $user, string $operationId): array
    {
        $operation = $this->operation($user, $operationId);
        $digits = (string) ($operation->cpf_cnpj_normalizado ?? '');
        $document = preg_match('/\A(?:\d{11}|\d{14})\z/', $digits) ? $digits : null;
        $query = DB::table('proagro_operations')->where('imported_by', $user->getKey());
        if ($document === null) {
            $query->where('id', $operation->id);
        } else {
            $query->where('cpf_cnpj_normalizado', $document);
        }
        $total = (clone $query)->count();
        $operations = $query
            ->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$operation->id])
            ->orderByRaw('CASE WHEN data_inicio_plantio IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('data_inicio_plantio')->orderBy('id')
            ->limit(self::MAX_OPERATIONS)->get()->all();
        $models = $this->models($operations);
        $municipality = $this->municipality->figures($models);
        $rows = DB::table('proagro_declared_productivities')->where('owner_id', $user->getKey())
            ->whereIn('operation_id', array_keys($models))->get();
        $rowsByKey = [];
        foreach ($rows as $row) {
            $rowsByKey[$this->rowKey($row->operation_id, (int) $row->season_year, $row->crop_key)] = $row;
        }

        $lines = [];
        $matched = [];
        foreach ($models as $id => $model) {
            $season = $model['season'];
            $key = $season === null ? null : $this->rowKey($id, $season['year'], $model['crop']['key']);
            $row = $key === null ? null : ($rowsByKey[$key] ?? null);
            if ($row !== null) {
                $matched[$row->id] = true;
            }
            $lines[] = $this->line($model, $operationId, $row, $municipality['figures'][$id]);
        }
        usort($lines, fn (array $a, array $b): int => (($b['seasonYear'] ?? -1) <=> ($a['seasonYear'] ?? -1))
            ?: ((int) $b['current'] <=> (int) $a['current']) ?: strcmp($a['reference'], $b['reference']));

        $grouped = [];
        foreach ($lines as $line) {
            $grouped[$line['cropKey']][] = $line;
        }
        $crops = [];
        foreach ($grouped as $cropKey => $cropLines) {
            $crops[] = $this->summary($cropKey, $cropLines);
        }
        usort($crops, function (array $a, array $b): int {
            $currentA = (int) collect($a['seasons'])->contains('current', true);
            $currentB = (int) collect($b['seasons'])->contains('current', true);
            $areaA = array_sum(array_column($a['seasons'], 'financedAreaHa'));
            $areaB = array_sum(array_column($b['seasons'], 'financedAreaHa'));

            return ($currentB <=> $currentA) ?: ($areaB <=> $areaA) ?: strcmp($a['cropName'], $b['cropName']);
        });

        $unmatched = [];
        foreach ($rows as $row) {
            if (isset($matched[$row->id])) {
                continue;
            }
            $unmatched[] = [
                'operationId' => $row->operation_id,
                'reference' => $this->reference($models[$row->operation_id]['operation']),
                'seasonYear' => (int) $row->season_year,
                'cropName' => $row->crop_key,
                'yieldKgHa' => (float) $row->yield_kg_ha,
            ];
        }
        $declaredCount = count($matched);

        return [
            'status' => 'ok',
            'generatedAt' => now('UTC')->toISOString(),
            'operationId' => $operationId,
            'producer' => [
                'documentMasked' => $this->maskDocument($document),
                'documentType' => $document === null ? null : (strlen($document) === 11 ? 'cpf' : 'cnpj'),
                'operations' => $total,
                'truncated' => $total > self::MAX_OPERATIONS,
            ],
            'crops' => $crops,
            'hasDeclared' => $declaredCount > 0,
            'unmatchedDeclared' => $unmatched,
            'calibratedEstimate' => [
                'status' => 'unavailable',
                'reason' => 'A calibração e as análises por imagens de satélite ainda não estão disponíveis no Laravel.',
                'readiness' => [
                    'declaredSeasons' => $declaredCount,
                    'satelliteSeasons' => 0,
                    'pairedSeasons' => 0,
                    'requiredPairedSeasons' => 5,
                ],
            ],
            'limitNote' => 'A média do cooperado utiliza apenas declarações obtidas na própria carteira. A referência municipal não representa a colheita da gleba.',
            'reference' => $municipality['reference'],
            'technicalSources' => array_values(array_filter([[
                'id' => 'declared',
                'name' => 'Produtividade declarada',
                'usage' => 'Produção e área informadas pelo importador para cada operação e safra.',
                'attribution' => null,
                'license' => null,
                'limits' => ['A média do cooperado é a soma da produção dividida pela soma das áreas declaradas.'],
                'version' => null,
            ], $municipality['source']])),
        ];
    }

    /** @param  list<stdClass>  $operations */
    private function models(array $operations): array
    {
        $ids = array_map(fn (stdClass $operation): string => $operation->id, $operations);
        $plots = DB::table('proagro_plots')->whereIn('operation_id', $ids)
            ->orderBy('operation_id')->orderBy('num_gleba')->orderBy('id')
            ->get(['id', 'operation_id']);
        $plotsByOperation = [];
        foreach ($plots as $plot) {
            $plotsByOperation[$plot->operation_id][] = $plot;
        }
        $current = $this->plotCrops->currentForOperations($ids);
        $models = [];
        foreach ($operations as $operation) {
            $financed = $this->crops->identity($operation->cultura);
            $crop = $financed;
            $season = $this->seasons->derive($operation, $financed);
            $currentByPlot = [];
            foreach ($current[$operation->id] ?? [] as $entry) {
                $currentByPlot[$entry['plotId']] = $entry;
            }
            $effective = [];
            foreach ($plotsByOperation[$operation->id] ?? [] as $plot) {
                $entry = $currentByPlot[$plot->id] ?? null;
                $name = $entry !== null && ($season === null || $entry['startedOn'] <= $season['harvestDate'])
                    ? $entry['crop'] : $operation->cultura;
                $identity = $this->crops->identity($name);
                $effective[$identity['key']] = $identity;
            }
            $mixed = count($effective) > 1;
            if (count($effective) === 1) {
                $chosen = reset($effective);
                if ($chosen['key'] !== $financed['key']) {
                    $crop = $chosen;
                    $season = $this->seasons->derive($operation, $crop);
                }
            }
            $models[$operation->id] = [
                'operation' => $operation,
                'crop' => $crop,
                'financedCrop' => $financed,
                'cropFromCurrent' => $crop['key'] !== $financed['key'],
                'mixed' => $mixed,
                'season' => $season,
                'plots' => count($plotsByOperation[$operation->id] ?? []),
            ];
        }

        return $models;
    }

    private function line(array $model, string $currentOperationId, ?stdClass $row, array $municipality): array
    {
        $operation = $model['operation'];
        $season = $model['season'];
        $notes = [];
        if ($season === null) {
            $notes[] = 'Sem data de plantio, colheita ou vencimento para identificar a safra.';
        } else {
            $notes = match ($season['basis']) {
                'planting_cycle' => ['Safra estimada pelo início do plantio e pelo ciclo típico da cultura.'],
                'release_month' => ['Safra estimada pelo mês de liberação do crédito e pelo ciclo típico da cultura.'],
                'due_date' => ['Safra estimada pela data de vencimento.'],
                default => [],
            };
            if ($season['ambiguousYear']) {
                $notes[] = 'Colheita perto da virada do ano: o ano da safra pode ser o vizinho.';
            }
        }
        if ($model['mixed']) {
            $notes[] = 'As glebas têm culturas diferentes; a safra usa a cultura financiada.';
        }

        return [
            'key' => $operation->id.':'.($season['year'] ?? 'sem-safra'),
            'operationId' => $operation->id,
            'reference' => $this->reference($operation),
            'current' => $operation->id === $currentOperationId,
            'seasonYear' => $season['year'] ?? null,
            'seasonLabel' => $season['label'] ?? 'Safra não identificada',
            'seasonNote' => $notes === [] ? null : implode(' ', $notes),
            'seasonEstimated' => $season['estimated'] ?? false,
            'cropKey' => $model['crop']['key'],
            'cropName' => $model['crop']['name'],
            'financedCropName' => $model['cropFromCurrent'] ? $model['financedCrop']['name'] : null,
            'cropFromCurrent' => $model['cropFromCurrent'],
            'city' => $operation->cidade,
            'state' => $operation->uf,
            'financedAreaHa' => $operation->area_financiada === null ? null : (float) $operation->area_financiada,
            'plots' => $model['plots'],
            'declared' => $row === null ? null : $this->figure($row),
            'satellite' => [
                'status' => 'unavailable',
                'reason' => self::SATELLITE_UNAVAILABLE,
                'message' => self::SATELLITE_UNAVAILABLE,
                'code' => 'not_migrated',
                'metrics' => null,
                'queriedAt' => null,
            ],
            'municipality' => $municipality,
            'regional' => null,
        ];
    }

    private function summary(string $cropKey, array $lines): array
    {
        $figures = array_values(array_filter(array_column($lines, 'declared')));
        $production = array_sum(array_column($figures, 'productionKg'));
        $area = array_sum(array_column($figures, 'areaHa'));
        $declared = $figures === []
            ? ['status' => 'none', 'reason' => 'A produtividade colhida ainda não foi informada para esta cultura.']
            : [
                'status' => 'ok',
                'averageKgHa' => $production / $area,
                'totalProductionKg' => $production,
                'totalAreaHa' => $area,
                'seasons' => count($figures),
                'excludedSeasons' => 0,
            ];

        return [
            'cropKey' => $cropKey,
            'cropName' => $lines[0]['cropName'],
            'basis' => $figures === [] ? 'estimated' : 'declared',
            'seasonCount' => count($lines),
            'declared' => $declared,
            'satellite' => [
                'status' => 'unavailable',
                'reason' => self::SATELLITE_UNAVAILABLE,
                'message' => self::SATELLITE_UNAVAILABLE,
                'seasonLabel' => null,
                'metrics' => null,
                'seasonsRead' => 0,
            ],
            'municipality' => $this->municipality->summary($lines),
            'comparison' => $this->municipality->comparison($lines),
            'seasons' => $lines,
            'regional' => null,
        ];
    }

    private function figure(stdClass $row): array
    {
        $reason = $row->mode === 'production_area'
            ? 'Produção e área informadas; a produtividade é a produção dividida pela área.'
            : ($row->area_basis === 'financed'
                ? 'Produtividade informada diretamente; a área considerada é a área financiada.'
                : 'Produtividade informada diretamente, sem a produção total.');

        return [
            'yieldKgHa' => (float) $row->yield_kg_ha,
            'areaHa' => (float) $row->area_ha,
            'productionKg' => (float) $row->production_kg,
            'kind' => 'obtained',
            'origin' => 'importer',
            'areaBasis' => $row->area_basis,
            'confidence' => ['label' => $row->mode === 'production_area' ? 'alta' : 'media', 'reason' => $reason],
            'declaredAt' => $this->instant($row->declared_at),
            'revisions' => count($this->history($row)),
        ];
    }

    private function operation(User $user, string $id): stdClass
    {
        $operation = DB::table('proagro_operations')->where('imported_by', $user->getKey())->where('id', $id)->first();
        abort_if($operation === null, 404, 'Operação não encontrada para este perfil.');

        return $operation;
    }

    private function reference(stdClass $operation): string
    {
        return $operation->ref_bacen ?? $operation->id_operacao_origem ?? 'Operação '.substr($operation->id, 0, 8);
    }

    private function maskDocument(?string $document): ?string
    {
        if ($document === null) {
            return null;
        }

        return strlen($document) === 11
            ? substr($document, 0, 3).'.***.***-'.substr($document, -2)
            : '**.***.***/****-'.substr($document, -2);
    }

    private function rowKey(string $operationId, int $year, string $cropKey): string
    {
        return $operationId.':'.$year.':'.$cropKey;
    }

    private function history(stdClass $row): array
    {
        $history = json_decode($row->history, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($history) || ! array_is_list($history)) {
            throw new UnexpectedValueException('O histórico da produtividade é inválido.');
        }

        return $history;
    }

    private function instant(string $value): string
    {
        return CarbonImmutable::parse($value, 'UTC')->format('Y-m-d\TH:i:s.v\Z');
    }

    private function issue(string $field, string $code, string $message): array
    {
        return ['field' => $field, 'code' => $code, 'message' => $message];
    }
}
