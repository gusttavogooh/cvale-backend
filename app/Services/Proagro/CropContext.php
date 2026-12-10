<?php

namespace App\Services\Proagro;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

class CropContext
{
    private const SACK_KG = [
        'soja' => 60, 'milho' => 60, 'trigo' => 60, 'feijao' => 60, 'cafe' => 60, 'arroz' => 50,
    ];

    private const DISCLAIMER = 'Estimativa preliminar de referência: parte da produtividade colhida do município e não foi calibrada com a colheita deste talhão. Não é laudo nem serve de decisão de crédito.';

    private const PSR_UNAVAILABLE = 'A referência do seguro rural ainda não está disponível no Laravel.';

    private const VIGOR_UNAVAILABLE = 'O índice de vigor por imagem de satélite ainda não está disponível no Laravel.';

    public function __construct(
        private PlotCrops $plotCrops,
        private ProductivityCrop $crops,
        private ProductivitySeason $seasons,
        private DeclaredProductivity $productivity,
        private IbgePamReference $pam,
        private IbgePamCatalog $catalog,
        private Geometry $geometry,
    ) {}

    public function payload(User $user, string $plotId, ?int $requestedYear): array
    {
        return DB::transaction(function () use ($user, $plotId, $requestedYear): array {
            $operation = DB::table('proagro_plots as plot')
                ->join('proagro_operations as operation', 'operation.id', '=', 'plot.operation_id')
                ->where('plot.id', $plotId)->where('operation.imported_by', $user->getKey())
                ->first(['operation.*', 'plot.id as plot_id', 'plot.geometry_wkt as plot_geometry_wkt']);
            abort_if($operation === null, 404, 'Gleba não encontrada para este perfil.');

            $financedName = trim((string) $operation->cultura);
            $financed = $this->crops->identity($financedName);
            $season = $this->seasons->derive($operation, $financed);
            $current = $this->plotCrops->currentForOperations([$operation->id])[$operation->id] ?? [];
            $entry = collect($current)->firstWhere('plotId', $plotId);
            $name = $entry !== null && ($season === null || $entry['startedOn'] <= $season['harvestDate'])
                ? $entry['crop'] : $financedName;
            $crop = $this->crops->identity($name);
            if ($crop['key'] !== $financed['key']) {
                $season = $this->seasons->derive($operation, $crop);
            }

            $reference = $this->pam->figures([
                $operation->id => ['operation' => $operation, 'crop' => $crop, 'season' => $season],
            ]);
            $detail = $reference['details'][$operation->id];
            $municipal = $this->municipal($name, $crop, $reference['reference'], $detail);
            $productivity = $this->productivity->payload($user, $operation->id);
            $lines = collect($productivity['crops'])->firstWhere('cropKey', $crop['key'])['seasons'] ?? [];
            [$producer, $producerDate] = $this->producer($name === '' ? [] : $lines);
            $sackKg = self::SACK_KG[$crop['key']] ?? null;
            $estimate = $this->estimate($municipal, $producer, $sackKg);
            $place = $detail['location']['place'] ?? null;
            [$latitude, $longitude] = $this->coordinates($operation->plot_geometry_wkt);
            $sameSeason = $requestedYear === null || ($season !== null && $requestedYear === $season['year']);
            $date = $reference['reference'] === null ? null : substr($reference['reference']['collectedAt'], 0, 10);
            $notes = [
                'A média municipal não representa a colheita desta gleba.',
                self::PSR_UNAVAILABLE.' '.self::VIGOR_UNAVAILABLE,
            ];
            if ($detail['product']?->caveat !== null) {
                $notes[] = $detail['product']->caveat;
            }
            if ($season !== null && $sameSeason && $season['estimated']) {
                $notes[] = $season['ambiguousYear']
                    ? 'A colheita estimada cai perto da virada do ano: o ano da safra pode ser o vizinho.'
                    : "O ano da safra ({$season['label']}) foi estimado pelas datas do cadastro e pelo ciclo típico da cultura.";
            }
            if (! $sameSeason) {
                $notes[] = 'A cultura considerada é a da safra da operação; o ano solicitado não confirma o cultivo nessa safra.';
            }
            if ($productivity['producer']['truncated']) {
                $notes[] = 'O histórico declarado considera no máximo 60 operações da própria carteira.';
            }

            return [
                'version' => 'crop-context/1',
                'status' => $municipal['reference'] === null ? 'unavailable' : 'partial',
                'generatedAt' => now('UTC')->toISOString(),
                'crop' => [
                    'key' => $name === '' ? null : $crop['key'],
                    'name' => $name === '' ? null : $crop['name'],
                    'sackKg' => $name === '' ? null : $sackKg,
                ],
                'location' => [
                    'municipality' => $place['name'] ?? ($operation->cidade ?: null),
                    'uf' => $place['state'] ?? ($operation->uf ? mb_strtoupper(trim($operation->uf)) : null),
                    'ibgeCode' => $place['code'] ?? null,
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                ],
                'season' => [
                    'year' => $requestedYear ?? $season['year'] ?? null,
                    'windowStart' => $sameSeason ? ($season['window']['from'] ?? null) : null,
                    'windowEnd' => $sameSeason ? ($season['window']['to'] ?? null) : null,
                ],
                'municipal' => $municipal['reference'],
                'psr' => null,
                'producer' => $producer,
                'vigor' => [
                    'status' => 'unavailable', 'index' => null, 'band' => null, 'basis' => 'none',
                    'basisLabel' => null, 'seasonsCompared' => 0, 'message' => self::VIGOR_UNAVAILABLE,
                ],
                'estimate' => $estimate['value'],
                'calibration' => [
                    'level' => $estimate['adjusted'] ? 'producer_history' : 'none',
                    'missing' => array_values(array_filter([
                        $municipal['reference'] === null ? 'Série municipal com ao menos três safras colhidas.' : null,
                        $producer['ratioToMunicipal'] === null ? 'Duas safras declaradas com médias municipais do mesmo ano.' : null,
                        'Índice de vigor por imagem de satélite.',
                        'Produtividade colhida desta gleba.',
                    ])),
                    'nextSteps' => $producer['ratioToMunicipal'] === null
                        ? ['Registrar a produtividade declarada das safras do cooperado na própria carteira.'] : [],
                ],
                'sources' => [
                    [
                        'id' => 'ibge_pam', 'label' => 'Rendimento médio municipal (IBGE PAM)',
                        'status' => $municipal['reference'] !== null ? 'used' : ($reference['reference'] === null ? 'not_configured' : 'no_data'),
                        'detail' => $municipal['reference'] !== null
                            ? count($municipal['reference']['years']).' safras colhidas de '.$municipal['reference']['label'].'.'
                            : $municipal['reason'],
                        'referenceDate' => $date,
                    ],
                    [
                        'id' => 'psr_sisser', 'label' => 'Apólices do seguro rural (PSR/SISSER)',
                        'status' => 'not_configured', 'detail' => self::PSR_UNAVAILABLE, 'referenceDate' => null,
                    ],
                    [
                        'id' => 'producer_declared', 'label' => 'Histórico declarado do cooperado',
                        'status' => $producer['seasonsDeclared'] > 0 ? 'used' : 'no_data',
                        'detail' => $producer['seasonsDeclared'].' safras declaradas na própria carteira; '
                            .count(array_filter($producer['seasons'], fn (array $item): bool => $item['municipalKgHa'] !== null))
                            .' pareadas com o mesmo ano municipal.',
                        'referenceDate' => $producerDate,
                    ],
                    [
                        'id' => 'satellite_index', 'label' => 'Índice relativo por imagem de satélite',
                        'status' => 'not_configured', 'detail' => self::VIGOR_UNAVAILABLE, 'referenceDate' => null,
                    ],
                ],
                'notes' => $notes,
            ];
        });
    }

    /** @return array{reference: ?array, reason: ?string} */
    private function municipal(string $name, array $crop, ?array $dataset, array $detail): array
    {
        $reason = null;
        if ($name === '') {
            $reason = 'A cultura da gleba não foi informada: sem série municipal para consultar.';
        } elseif ($this->catalog->product($crop['key']) === null) {
            $reason = "A cultura {$crop['name']} não tem série municipal do IBGE cadastrada.";
        } elseif ($dataset === null) {
            $reason = 'A base de médias municipais do IBGE ainda não foi carregada neste ambiente.';
        } elseif ($detail['location']['place'] === null) {
            $reason = $detail['location']['reason'];
        } elseif ($detail['product'] === null || $detail['rows'] === []) {
            $reason = "A cultura {$crop['name']} está fora da importação atual do IBGE.";
        }
        if ($reason !== null) {
            return ['reference' => null, 'reason' => $reason];
        }

        $years = [];
        foreach ($detail['rows'] as $row) {
            if ((int) $row->year >= now('UTC')->year || $row->yield_kg_ha === null) {
                continue;
            }
            if (! is_numeric($row->yield_kg_ha) || ! is_finite((float) $row->yield_kg_ha) || (float) $row->yield_kg_ha <= 0) {
                throw new UnexpectedValueException('O rendimento municipal importado é inválido.');
            }
            $years[] = ['year' => (int) $row->year, 'yieldKgHa' => (float) $row->yield_kg_ha];
        }
        usort($years, fn (array $a, array $b): int => $a['year'] <=> $b['year']);
        $years = array_slice($years, -10);
        $place = $detail['location']['place'];
        $label = $place['name'].'/'.$place['state'];
        if (count($years) < 3) {
            $count = count($years);
            $seasons = $count === 1 ? '1 safra colhida' : "{$count} safras colhidas";

            return [
                'reference' => null,
                'reason' => "A série do IBGE tem só {$seasons} com rendimento para ".mb_strtolower($crop['name'])." em {$label} (mínimo de 3).",
            ];
        }
        $values = array_column($years, 'yieldKgHa');
        $trend = null;
        if (count($years) >= 5) {
            $meanYear = array_sum(array_column($years, 'year')) / count($years);
            $meanYield = array_sum($values) / count($values);
            $covariance = 0;
            $variance = 0;
            foreach ($years as $item) {
                $offset = $item['year'] - $meanYear;
                $covariance += $offset * ($item['yieldKgHa'] - $meanYield);
                $variance += $offset * $offset;
            }
            if ($variance > 0) {
                $trend = $this->rounded($covariance / $variance, 1);
            }
        }

        return [
            'reference' => [
                'level' => 'municipality', 'label' => $label, 'ibgeCode' => $place['code'],
                'years' => $years,
                'meanKgHa' => $this->rounded(array_sum($values) / count($values)),
                'medianKgHa' => $this->rounded($this->quantile($values, 0.5)),
                'minKgHa' => $this->rounded(min($values)), 'maxKgHa' => $this->rounded(max($values)),
                'p25KgHa' => $this->rounded($this->quantile($values, 0.25)),
                'p75KgHa' => $this->rounded($this->quantile($values, 0.75)),
                'lastYear' => $years[count($years) - 1], 'trendKgHaPerYear' => $trend,
                'datasetDate' => substr($dataset['collectedAt'], 0, 10),
            ],
            'reason' => null,
        ];
    }

    /** @return array{0: array, 1: ?string} */
    private function producer(array $lines): array
    {
        $seasons = [];
        $latest = null;
        foreach ($lines as $line) {
            $declared = $line['declared'];
            if (($declared['kind'] ?? null) !== 'obtained' || $line['seasonYear'] === null) {
                continue;
            }
            $municipal = $line['municipality'];
            $seasons[] = [
                'year' => $line['seasonYear'],
                'declaredKgHa' => $this->rounded($declared['yieldKgHa'], 1),
                'municipalKgHa' => $municipal['status'] === 'ok' && $municipal['exactYear']
                    ? $this->rounded($municipal['yieldKgHa'], 1) : null,
            ];
            $date = substr($declared['declaredAt'], 0, 10);
            if ($latest === null || $date > $latest) {
                $latest = $date;
            }
        }
        usort($seasons, fn (array $a, array $b): int => ($a['year'] <=> $b['year']) ?: ($a['declaredKgHa'] <=> $b['declaredKgHa']));
        $ratios = [];
        foreach ($seasons as $season) {
            if ($season['municipalKgHa'] !== null && $season['municipalKgHa'] > 0) {
                $ratios[] = $season['declaredKgHa'] / $season['municipalKgHa'];
            }
        }

        return [[
            'seasonsDeclared' => count($seasons),
            'ratioToMunicipal' => count($ratios) >= 2 ? $this->rounded($this->quantile($ratios, 0.5), 3) : null,
            'seasons' => $seasons,
        ], $latest];
    }

    /** @return array{value: array, adjusted: bool} */
    private function estimate(array $municipal, array $producer, ?int $sackKg): array
    {
        $reference = $municipal['reference'];
        if ($reference === null) {
            return [
                'adjusted' => false,
                'value' => [
                    'status' => 'unavailable', 'kgHa' => null, 'scHa' => null, 'lowKgHa' => null,
                    'highKgHa' => null, 'lowScHa' => null, 'highScHa' => null, 'confidence' => null,
                    'method' => 'Sem método aplicável: falta série municipal suficiente e o seguro rural ainda não está disponível.',
                    'components' => [], 'disclaimer' => self::DISCLAIMER,
                    'reason' => $municipal['reason'].' '.self::PSR_UNAVAILABLE,
                ],
            ];
        }
        $values = array_column($reference['years'], 'yieldKgHa');
        $recent = array_slice($values, -5);
        $central = $this->quantile($recent, 0.5);
        $quartiles = count($values) >= 5;
        $low = $quartiles ? $this->quantile($values, 0.25) : min($values);
        $high = $quartiles ? $this->quantile($values, 0.75) : max($values);
        $observed = $producer['ratioToMunicipal'];
        $factor = $observed === null ? 1 : max(0.6, min(1.4, $observed));
        $kgHa = $this->rounded($central * $factor);
        $lowKgHa = $this->rounded(min($low * $factor, $central * $factor));
        $highKgHa = $this->rounded(max($high * $factor, $central * $factor));
        $medium = count($values) >= 7 && $observed !== null;
        $range = $quartiles ? 'o 1º e o 3º quartil' : 'a menor e a maior';
        $method = 'Mediana das '.count($recent).' últimas safras do rendimento médio municipal'
            .($observed === null ? '' : ', multiplicada pelo fator histórico do cooperado (declarado ÷ município)')
            ."; faixa entre {$range} das ".count($values).' safras.';
        $components = [
            ['label' => 'Referência municipal', 'value' => $this->number($central).' kg/ha, mediana das '.count($recent).' últimas safras.'],
            ['label' => 'Faixa da série municipal', 'value' => $this->number($low).' a '.$this->number($high)." kg/ha ({$range} das ".count($values).' safras).'],
        ];
        if ($observed !== null) {
            $description = $this->number($factor, 2).', mediana de declarado ÷ município em '
                .count(array_filter($producer['seasons'], fn (array $item): bool => $item['municipalKgHa'] !== null)).' safras';
            if ($factor !== $observed) {
                $description .= '; a razão observada ('.$this->number($observed, 2).') foi limitada a 0,6–1,4';
            }
            $components[] = ['label' => 'Fator do cooperado', 'value' => $description.'.'];
        }
        $components[] = [
            'label' => 'Confiança',
            'value' => $medium
                ? 'Média: série de pelo menos sete safras e histórico declarado do cooperado.'
                : 'Baixa: são necessárias ao menos sete safras e duas declarações pareadas para confiança média.',
        ];

        return [
            'adjusted' => $observed !== null,
            'value' => [
                'status' => 'preliminary', 'kgHa' => $kgHa,
                'scHa' => $sackKg === null ? null : $this->rounded($kgHa / $sackKg, 1),
                'lowKgHa' => $lowKgHa, 'highKgHa' => $highKgHa,
                'lowScHa' => $sackKg === null ? null : $this->rounded($lowKgHa / $sackKg, 1),
                'highScHa' => $sackKg === null ? null : $this->rounded($highKgHa / $sackKg, 1),
                'confidence' => $medium ? 'medium' : 'low', 'method' => $method, 'components' => $components,
                'disclaimer' => self::DISCLAIMER, 'reason' => null,
            ],
        ];
    }

    private function quantile(array $values, float $fraction): float
    {
        sort($values, SORT_NUMERIC);
        $position = (count($values) - 1) * $fraction;
        $lower = (int) floor($position);
        $upper = (int) ceil($position);

        return $values[$lower] + ($values[$upper] - $values[$lower]) * ($position - $lower);
    }

    private function rounded(float $value, int $digits = 0): float
    {
        $factor = 10 ** $digits;

        return floor($value * $factor + 0.5) / $factor;
    }

    private function number(float $value, int $digits = 0): string
    {
        return number_format($value, $digits, ',', '.');
    }

    /** @return array{0: float, 1: float} */
    private function coordinates(string $wkt): array
    {
        $geometry = $this->geometry->parse($wkt);
        if ($geometry === null) {
            throw new UnexpectedValueException('A geometria da gleba é inválida.');
        }
        $polygons = $geometry['type'] === 'Polygon' ? [$geometry['coordinates']] : $geometry['coordinates'];
        $latitude = 0;
        $longitude = 0;
        $count = 0;
        foreach ($polygons as $polygon) {
            foreach ($polygon as $ring) {
                foreach ($ring as $point) {
                    $longitude += $point[0];
                    $latitude += $point[1];
                    $count++;
                }
            }
        }

        return [$this->rounded($latitude / $count, 5), $this->rounded($longitude / $count, 5)];
    }
}
