<?php

namespace App\Services\Proagro;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

class IbgePamReference
{
    private const NO_DATASET = 'A base de médias municipais do IBGE ainda não foi carregada neste ambiente.';

    public function __construct(private IbgePamLocations $locations, private IbgePamCatalog $catalog) {}

    /**
     * @param  array<string, array>  $models
     * @return array{reference: ?array, figures: array<string, array>, details: array<string, array>, source: ?array}
     */
    public function figures(array $models): array
    {
        $active = DB::table('ibge_pam_active as active')
            ->leftJoin('ibge_pam_datasets as dataset', 'active.dataset_id', '=', 'dataset.id')
            ->where('active.id', 1)
            ->first([
                'active.dataset_id', 'dataset.sha256', 'dataset.year_from', 'dataset.year_to',
                'dataset.tables', 'dataset.collected_at',
            ]);
        if ($active === null) {
            throw new UnexpectedValueException('O apontamento da base ativa do IBGE não existe.');
        }
        if ($active->dataset_id === null) {
            $figures = [];
            $details = [];
            foreach ($models as $id => $model) {
                $figures[$id] = $this->unavailable(self::NO_DATASET);
                $details[$id] = ['location' => null, 'product' => null, 'rows' => []];
            }

            return ['reference' => null, 'figures' => $figures, 'details' => $details, 'source' => null];
        }
        if ($active->collected_at === null || $active->year_from === null || $active->year_to === null
            || ! is_string($active->tables)
            || ! is_string($active->sha256) || ! preg_match('/\A[0-9a-f]{64}\z/', $active->sha256)) {
            throw new UnexpectedValueException('A versão ativa da base do IBGE está incompleta.');
        }
        $tables = json_decode($active->tables, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($tables) || ! array_is_list($tables) || $tables === []) {
            throw new UnexpectedValueException('As tabelas da base ativa do IBGE são inválidas.');
        }
        $collectedAt = CarbonImmutable::parse($active->collected_at, 'UTC')->format('Y-m-d\TH:i:s.v\Z');
        $reference = [
            'datasetId' => $active->dataset_id,
            'collectedAt' => $collectedAt,
            'yearFrom' => (int) $active->year_from,
            'yearTo' => (int) $active->year_to,
            'tables' => $tables,
        ];
        $records = DB::table('ibge_pam_municipalities')->where('dataset_id', $active->dataset_id)->get();
        $places = [];
        foreach ($records as $record) {
            $places[] = [
                'code' => $record->code,
                'name' => $record->name,
                'state' => $record->state,
                'nameKey' => $record->name_key,
                'ambiguous' => (bool) $record->ambiguous,
            ];
        }
        $index = $this->locations->index($places);
        $resolved = [];
        $pairs = [];
        $cropKeys = [];
        foreach ($models as $id => $model) {
            $resolved[$id] = $this->locations->resolve($model['operation'], $index);
            $cropKey = $model['crop']['key'];
            $cropKeys[$cropKey] = true;
            $place = $resolved[$id]['place'];
            if ($place !== null) {
                $pairs[$place['code'].'|'.$cropKey] = [$place['code'], $cropKey];
            }
        }
        $products = DB::table('ibge_pam_products')->where('dataset_id', $active->dataset_id)
            ->whereIn('crop_key', array_keys($cropKeys))->get()->keyBy('crop_key');
        $rows = [];
        if ($pairs !== []) {
            $query = DB::table('ibge_pam_values')->where('dataset_id', $active->dataset_id)
                ->where(function (Builder $query) use ($pairs): void {
                    foreach ($pairs as [$code, $cropKey]) {
                        $query->orWhere(function (Builder $pair) use ($code, $cropKey): void {
                            $pair->where('municipality_code', $code)->where('crop_key', $cropKey);
                        });
                    }
                });
            foreach ($query->get() as $row) {
                $rows[$row->municipality_code.'|'.$row->crop_key][(int) $row->year] = $row;
            }
        }
        $figures = [];
        $details = [];
        foreach ($models as $id => $model) {
            $product = $products->get($model['crop']['key']);
            $place = $resolved[$id]['place'];
            $series = $place === null ? [] : ($rows[$place['code'].'|'.$model['crop']['key']] ?? []);
            $figures[$id] = $this->figure($model, $resolved[$id], $product, $series, $collectedAt);
            $details[$id] = ['location' => $resolved[$id], 'product' => $product, 'rows' => $series];
        }

        return [
            'reference' => $reference,
            'figures' => $figures,
            'details' => $details,
            'source' => [
                'id' => 'ibge_pam',
                'name' => 'IBGE, Produção Agrícola Municipal (SIDRA)',
                'usage' => 'Rendimento médio municipal por cultura e ano, obtido de uma versão local importada.',
                'attribution' => 'Fonte: IBGE, Produção Agrícola Municipal.',
                'license' => null,
                'limits' => [
                    'Média municipal, não produtividade observada na gleba.',
                    'Valores indisponíveis ou sob sigilo não são considerados zero.',
                    'A comparação usa somente safras declaradas e referências do mesmo ano.',
                ],
                'version' => [
                    'datasetId' => $active->dataset_id,
                    'sha256' => $active->sha256,
                    'collectedAt' => $collectedAt,
                ],
            ],
        ];
    }

    /** @param  list<array>  $lines */
    public function summary(array $lines): array
    {
        $usable = [];
        foreach ($lines as $line) {
            if ($line['municipality']['status'] !== 'ok') {
                continue;
            }
            $area = $line['declared']['areaHa'] ?? $line['financedAreaHa'] ?? 0;
            $usable[] = ['figure' => $line['municipality'], 'area' => (float) $area];
        }
        if ($usable === []) {
            $current = collect($lines)->firstWhere('current', true) ?? $lines[0] ?? null;

            return $this->unavailable($current['municipality']['reason'] ?? 'Sem média municipal para esta cultura.');
        }
        $areaWeighted = ! collect($usable)->contains(fn (array $item): bool => $item['area'] <= 0);
        $weight = 0;
        $sum = 0;
        $years = [];
        $exact = true;
        $confidence = null;
        $ranks = ['baixa' => 0, 'media' => 1, 'alta' => 2];
        foreach ($usable as $item) {
            $figure = $item['figure'];
            $itemWeight = $areaWeighted ? $item['area'] : 1;
            $sum += $figure['yieldKgHa'] * $itemWeight;
            $weight += $itemWeight;
            $years[$figure['referenceYear']] = true;
            $exact = $exact && $figure['exactYear'];
            if ($confidence === null || $ranks[$figure['confidence']['label']] < $ranks[$confidence['label']]) {
                $confidence = $figure['confidence'];
            }
        }
        $referenceYears = array_map('intval', array_keys($years));
        sort($referenceYears, SORT_NUMERIC);

        return [
            'status' => 'ok',
            'averageKgHa' => $sum / $weight,
            'seasons' => count($usable),
            'years' => $referenceYears,
            'exactYears' => $exact,
            'areaWeighted' => $areaWeighted,
            'confidence' => $confidence,
        ];
    }

    /** @param  list<array>  $lines */
    public function comparison(array $lines): array
    {
        $production = 0;
        $area = 0;
        $expected = 0;
        $count = 0;
        foreach ($lines as $line) {
            $declared = $line['declared'];
            $municipality = $line['municipality'];
            if ($declared === null || $municipality['status'] !== 'ok' || ! $municipality['exactYear']) {
                continue;
            }
            $production += $declared['productionKg'];
            $area += $declared['areaHa'];
            $expected += $declared['areaHa'] * $municipality['yieldKgHa'];
            $count++;
        }
        if ($count === 0 || $area <= 0 || $expected <= 0) {
            return $this->unavailable('Não há safras com produtividade declarada e média municipal do mesmo ano para comparar.');
        }
        $ratio = $production / $expected;

        return [
            'status' => 'ok',
            'ratio' => round($ratio, 4),
            'differencePercent' => round(($ratio - 1) * 100, 1),
            'pairedSeasons' => $count,
            'cooperadoKgHa' => $production / $area,
            'municipalityKgHa' => $expected / $area,
        ];
    }

    private function figure(array $model, array $location, mixed $product, array $rows, string $collectedAt): array
    {
        $crop = $model['crop'];
        if ($this->catalog->product($crop['key']) === null) {
            return $this->unavailable("A cultura {$crop['name']} não tem série municipal do IBGE cadastrada.");
        }
        if ($location['place'] === null) {
            return $this->unavailable($location['reason']);
        }
        if ($model['season'] === null) {
            return $this->unavailable('Sem data de plantio, colheita ou vencimento para identificar o ano da safra.');
        }
        if ($product === null) {
            return $this->unavailable("A cultura {$crop['name']} está fora da importação atual do IBGE.");
        }
        $year = $model['season']['year'];
        if ($year < (int) $product->year_from) {
            return $this->unavailable("O ano {$year} está fora do período importado do IBGE ({$product->year_from} a {$product->year_to}).");
        }
        $exact = $year <= (int) $product->year_to;
        if ($exact) {
            $row = $rows[$year] ?? null;
            if ($row === null) {
                return $this->unavailable("Sem registro do IBGE para {$crop['name']} em {$year} na importação atual.");
            }
            if ($row->yield_kg_ha === null) {
                $name = mb_strtolower($crop['name']);
                $reason = match ($row->yield_symbol) {
                    '-' => "O IBGE não registra produção de {$name} neste município em {$year}.",
                    'X' => "O IBGE omitiu o dado de {$name} neste município em {$year} por sigilo estatístico.",
                    default => "Dado do IBGE não disponível para {$name} neste município em {$year}.",
                };

                return $this->unavailable($reason);
            }
        } else {
            krsort($rows, SORT_NUMERIC);
            $row = null;
            foreach ($rows as $candidate) {
                if ($candidate->yield_kg_ha !== null && (int) $candidate->year <= (int) $product->year_to) {
                    $row = $candidate;
                    break;
                }
            }
            if ($row === null) {
                return $this->unavailable("O IBGE ainda não divulgou {$year} e não há ano anterior com produção nesta importação.");
            }
        }
        $area = $row->harvested_area_ha === null ? null : (float) $row->harvested_area_ha;

        return [
            'status' => 'ok',
            'yieldKgHa' => (float) $row->yield_kg_ha,
            'referenceYear' => (int) $row->year,
            'exactYear' => $exact,
            'harvestedAreaHa' => $area,
            'municipalityName' => $location['place']['name'],
            'confidence' => $this->confidence($model['season'], $product->caveat, $area, (int) $row->year, $exact),
            'queriedAt' => $collectedAt,
        ];
    }

    private function confidence(array $season, ?string $caveat, ?float $area, int $year, bool $exact): array
    {
        $notes = [];
        if ($area === null) {
            $rank = 0;
            $notes[] = "Área colhida do município em {$year} não informada.";
        } elseif ($area >= 200) {
            $rank = 2;
            $notes[] = "Área colhida no município em {$year}: ".number_format($area, 0, ',', '.').' ha.';
        } elseif ($area >= 20) {
            $rank = 1;
            $notes[] = "Área colhida no município em {$year}: ".number_format($area, 0, ',', '.').' ha.';
        } else {
            $rank = 0;
            $notes[] = "Área colhida pequena no município em {$year} (".number_format($area, 0, ',', '.').' ha); a média pode refletir poucos produtores.';
        }
        if (! $exact) {
            $rank = max(0, $rank - 1);
            $notes[] = "Ano {$year} usado: o dado de {$season['year']} ainda não foi divulgado.";
        }
        if ($season['ambiguousYear']) {
            $rank = max(0, $rank - 1);
            $notes[] = 'Colheita estimada na virada do ano; o ano de referência pode ser o vizinho.';
        }
        if (in_array($season['basis'], ['due_date', 'release_month'], true)) {
            $rank = max(0, $rank - 1);
            $notes[] = $season['basis'] === 'due_date'
                ? 'Ano da safra estimado pela data de vencimento.'
                : 'Ano da safra estimado pelo mês de liberação.';
        }
        if ($caveat !== null) {
            $rank = min($rank, 1);
            $notes[] = $caveat;
        }

        return ['label' => ['baixa', 'media', 'alta'][$rank], 'reason' => implode(' ', $notes)];
    }

    private function unavailable(string $reason): array
    {
        return ['status' => 'unavailable', 'reason' => $reason];
    }
}
