<?php

namespace App\Services\Satellite;

use App\Exceptions\IntegrationException;
use App\Models\User;
use App\Services\Georef\MapData;
use App\Services\Proagro\CropContext;
use App\Services\Proagro\ProductivityCrop;
use App\Services\Weather\ClimateReports;
use App\Services\Weather\WeatherAreas;
use App\Services\Weather\WeatherValues;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

class ProductivityAnalysis
{
    public const VERSION = 'productivity-analysis/2.0.0-laravel';

    private const NO_MODEL = 'Previsão quantitativa indisponível: não há modelo treinado e validado para esta gleba.';

    public function __construct(
        private CopernicusInsights $copernicus, private CopernicusCache $cache, private CopernicusGeometry $geometry,
        private MapData $maps, private WeatherAreas $areas, private ClimateReports $reports,
        private CropContext $cropContext, private ProductivityCrop $crops,
    ) {}

    public function analyze(User $user, array $input): array
    {
        $startedAt = now('UTC')->timestamp;
        $selections = [];
        foreach (['left', 'right'] as $side) {
            $observation = $input[$side];
            $selection = $this->copernicus->selection($user, $observation['queryId'], $observation['imageId'], $observation['layerId']);
            abort_unless($selection['entry']['data']['areaId'] === $input['fieldId']
                && $selection['entry']['data']['itemType'] === $observation['satelliteId']
                && substr($selection['scene']['acquired'], 0, 10) === $observation['acquisitionDate']
                && $selection['definition']['kind'] === 'ndvi', 422, 'A observação não corresponde à gleba, ao produto ou à data selecionada.');
            $cloud = $selection['scene']['cloud_cover'];
            abort_unless($cloud !== null && $cloud <= 0.2, 422, 'As duas cenas precisam ter qualidade Excelente, verificada no catálogo do servidor.');
            $this->geometry->statisticsGrid($selection['context']['spatial']);
            $selections[$side] = $selection;
        }
        $dates = array_map(fn (array $selection): string => substr($selection['scene']['acquired'], 0, 10), $selections);
        $first = min($dates);
        $last = max($dates);
        abort_if(CarbonImmutable::parse($first)->diffInDays(CarbonImmutable::parse($last)) > 400,
            422, 'Escolha observações com até 400 dias entre as datas para esta comparação.');
        $context = $this->context($user, $input['fieldId'], $first, $last);
        $contextHash = hash('sha256', json_encode([
            self::VERSION, $context['hash'], array_column(array_column($selections, 'context'), 'hash'),
        ], JSON_THROW_ON_ERROR));
        $selectionKey = array_map(fn (array $selection): array => [
            $selection['entry']['receiptId'], $selection['scene']['id'], $selection['layer'],
        ], $selections);
        $key = hash('sha256', json_encode([$contextHash, $selectionKey], JSON_THROW_ON_ERROR));
        $validate = function () use ($user, $selections, $context, $input, $first, $last): void {
            foreach ($selections as $selection) {
                $this->copernicus->currentSelection($user, $selection);
            }
            $current = $this->context($user, $input['fieldId'], $first, $last);
            abort_unless(hash_equals($context['hash'], $current['hash']), 409, 'O cadastro ou o histórico da gleba mudou. Atualize a análise.');
        };
        $cached = $this->cache->get($key, $user->id, 'productivity');
        if ($cached !== null) {
            $validate();

            return $cached['data'] + ['cache' => 'HIT'];
        }
        $lock = Cache::lock('copernicus:productivity:'.$key, 120);
        if (! $lock->get()) {
            throw new IntegrationException('A comparação desta seleção já está em andamento.', retryAfterSeconds: 5);
        }
        try {
            $cached = $this->cache->get($key, $user->id, 'productivity');
            if ($cached !== null) {
                $validate();

                return $cached['data'] + ['cache' => 'HIT'];
            }
            $pins = array_values(array_unique(array_column(array_column($selections, 'entry'), 'key')));
            $observations = [];
            foreach ($selections as $side => $selection) {
                $statistics = $this->copernicus->polygonStatistics($user, $selection, pinnedCatalogs: $pins);
                $stats = $statistics['rows'][0]['stats'] ?? null;
                $product = $selection['entry']['data']['itemType'];
                $observations[$side] = [
                    'side' => $side, 'queryId' => $selection['entry']['receiptId'], 'satelliteId' => $product,
                    'satelliteLabel' => $product === 'Sentinel2L2A' ? 'Sentinel-2 L2A (reflectância de superfície)' : 'Sentinel-2 L1C (topo da atmosfera)',
                    'layer' => 'NDVI', 'layerId' => $selection['layer'], 'acquisitionDate' => $dates[$side],
                    'acquired' => $selection['scene']['acquired'], 'sceneId' => $selection['scene']['id'],
                    'cloudCover' => $selection['scene']['cloud_cover'], 'quality' => ['id' => 'excellent', 'label' => 'Excelente'],
                    'maskedBy' => $product === 'Sentinel2L2A' ? 'SCL' : 'MSK_CLASSI/MSK_CLOUDS', 'resolutionMeters' => 10,
                    'stats' => $stats, 'usable' => $stats !== null && $stats['validCoverage'] >= 0.5,
                    'note' => $stats === null ? 'Não houve amostras NDVI válidas na geometria e na janela da aquisição.'
                        : ($stats['validCoverage'] < 0.5 ? 'Menos de 50% das células da geometria têm leitura válida após a máscara.' : null),
                ];
            }
            $evolution = $this->evolution($user, $selections, $context, $first, $last, $pins, $startedAt);
            if ($evolution['status'] === 'processing') {
                $validate();

                return [
                    ...$evolution, 'retryAfterSeconds' => 1,
                    'message' => 'Processando as aquisições reais da série. O progresso está salvo no cache privado.',
                ];
            }
            $result = $this->report($context, $observations, $evolution, $key);
            $stored = $this->cache->put($key, $user->id, 'productivity', $contextHash, $result, $validate, pinnedKeys: $pins);

            return $stored['data'] + ['cache' => 'MISS'];
        } finally {
            $lock->release();
        }
    }

    private function fieldData(User $user, string $id): array
    {
        $page = $this->maps->page($user, ['page' => 'layers', 'vectorId' => $id, 'limit' => 1]);
        $feature = $page['vectors']['features'][0] ?? null;
        abort_if($feature === null || $page['talhoesLoadError'] !== null, 422, 'A gleba não tem geometria válida para esta comparação.');

        return [
            'id' => $id, 'name' => $feature['properties']['name'], 'geometry' => $feature['geometry'],
            'management' => (array) $feature['properties']['managementData'], 'source' => $feature['properties']['source'],
        ];
    }

    private function context(User $user, string $id, string $first, string $last): array
    {
        $raw = $this->fieldData($user, $id);
        $metadata = $raw['management'];
        $area = $this->areas->one($user, $id);
        abort_unless($raw['geometry'] === $area['geometry'] && $raw['name'] === $area['name'],
            409, 'A gleba mudou durante a leitura do cadastro. Atualize a análise.');
        $cropName = WeatherValues::text($metadata['cropName'] ?? null, 500);
        $field = [
            'id' => $id, 'name' => $raw['name'], 'areaHectares' => $this->geometry->areaHectares($raw['geometry']),
            'associatedName' => WeatherValues::text($metadata['associatedName'] ?? null, 500),
            'groupName' => WeatherValues::text($metadata['groupName'] ?? null, 500),
            'municipality' => $area['city'] === null ? null : $area['city'].($area['uf'] === null ? '' : '/'.$area['uf']),
            'crop' => ['name' => $cropName, 'soybean' => $this->crops->identity($cropName)['key'] === 'soja'],
            'season' => WeatherValues::text($metadata['seasonName'] ?? null, 500),
            'plantingDate' => $this->date($metadata['sowingDate'] ?? null),
            'expectedHarvestDate' => $this->date($metadata['harvestDate'] ?? null),
            'centroid' => ['lat' => $area['area']['latitude'], 'lng' => $area['area']['longitude']],
        ];
        $seasonStart = $field['plantingDate'];
        $seasonNote = null;
        if ($seasonStart !== null && ($seasonStart > $last || CarbonImmutable::parse($seasonStart)->diffInDays(CarbonImmutable::parse($last)) > 300)) {
            $seasonStart = null;
            $seasonNote = 'A semeadura cadastrada está fora da janela de 300 dias anterior à última observação; não foi usada como início da safra.';
        }
        $ownImported = $raw['source'] === 'proagro' && ($metadata['imported_by'] ?? null) === (string) $user->id;
        $plotId = $ownImported ? substr($id, strlen('proagro-')) : null;
        $cropContext = $plotId === null ? null : $this->cropContext->payload($user, $plotId, null);
        $climate = $this->climate($user, $plotId, $first, $last, $seasonStart);
        $stableCrop = $cropContext;
        unset($stableCrop['generatedAt']);

        return [
            'field' => $field, 'management' => $metadata, 'seasonStart' => $seasonStart, 'seasonNote' => $seasonNote,
            'climate' => $climate, 'cropContext' => $cropContext,
            'hash' => hash('sha256', json_encode([self::VERSION, $raw, $field, $seasonStart, $climate, $stableCrop], JSON_THROW_ON_ERROR)),
        ];
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $date = substr(trim($value), 0, 10);
        if (! preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return $date;
    }

    private function evolution(User $user, array $selections, array $context, string $first, string $last, array $pins, int $startedAt): array
    {
        $left = $selections['left']['entry']['data']['itemType'];
        if ($left !== $selections['right']['entry']['data']['itemType']) {
            return ['status' => 'unavailable', 'reason' => 'Não se monta uma série única substituindo produtos L1C e L2A entre si.'];
        }
        if (now('UTC')->timestamp - $startedAt >= 65) {
            throw new IntegrationException('A comparação atingiu o limite de processamento. Tente novamente: as observações já salvas serão reutilizadas.');
        }
        $from = min($first, $context['seasonStart'] ?? CarbonImmutable::parse($first)->subDays(60)->toDateString());
        $from = max($from, CarbonImmutable::parse($last)->subDays(400)->toDateString(), '2015-01-01');
        $series = $this->copernicus->polygonStatistics($user, $selections['left'], ['from' => $from, 'to' => $last], $pins);
        if (isset($series['processing'])) {
            return ['status' => 'processing', ...$series['processing']];
        }
        $points = $discarded = [];
        foreach ($series['rows'] as $row) {
            $stats = $row['stats'];
            if ($stats === null || $stats['validCoverage'] < 0.5) {
                $discarded[] = $row['date'];
            } else {
                $points[] = ['date' => $row['date'], 'mean' => $stats['mean'], 'min' => $stats['min'], 'max' => $stats['max'], 'validCoverage' => $stats['validCoverage']];
            }
        }
        if (count($points) < 3) {
            return ['status' => 'unavailable', 'reason' => 'Há menos de três datas com pelo menos 50% de cobertura válida na série consultada.'];
        }

        return [
            'status' => 'available', 'satelliteId' => $left, 'period' => compact('from') + ['to' => $last],
            'points' => $points, 'discardedDates' => $discarded, 'selectedDates' => [$first, $last],
        ];
    }

    private function climate(User $user, ?string $plotId, string $first, string $last, ?string $seasonStart): array
    {
        if ($plotId === null) {
            return ['status' => 'unavailable', 'reason' => 'O histórico climático persistente desta comparação exige uma gleba importada da própria carteira.'];
        }
        $from = min($first, $seasonStart ?? $first);
        $period = ['fromDate' => $from, 'toDate' => $last];
        $period['requestedDays'] = (int) CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($last)) + 1;
        $saved = $this->reports->savedSeries($user, $plotId, $period);
        if ($saved === null) {
            return ['status' => 'unavailable', 'reason' => 'Não há histórico climático salvo cobrindo a comparação. Consulte-o na operação; esta análise não adquire clima automaticamente.'];
        }
        $byDate = array_column($saved['days'], null, 'date');
        $daily = [];
        for ($offset = 0; $offset < $period['requestedDays']; $offset++) {
            $date = CarbonImmutable::parse($from)->addDays($offset)->toDateString();
            $row = $byDate[$date] ?? null;
            $daily[] = [
                'date' => $date, 'rainMm' => $row['rainMm'] ?? null, 'tMax' => $row['maxTemp'] ?? null,
                'tMin' => $row['minTemp'] ?? null, 'radiationMjM2' => null, 'et0Mm' => null,
            ];
        }
        $windows = [$this->climateWindow($daily, 'between_observations', 'Entre as imagens', $first, $last)];
        if ($seasonStart !== null) {
            $windows[] = $this->climateWindow($daily, 'season_to_date', 'Do plantio até a imagem mais recente', $seasonStart, $last);
        }

        return [
            'status' => 'partial',
            'source' => [
                'provider' => 'Open-Meteo Archive salvo no MySQL', 'dataset' => $saved['sourceModel'], 'point' => $saved['point'],
                'variables' => ['Precipitação diária (mm)', 'Temperatura mínima (°C)', 'Temperatura máxima (°C)'],
                'note' => 'Série modelada de grade, não medições na gleba. Fuso dos dias: '.$saved['timezone'].'. As datas das imagens são UTC.',
                'snapshotId' => $saved['snapshotId'], 'integrityHash' => $saved['integrityHash'],
                'retrievedAt' => $saved['retrievedAt'], 'version' => $saved['version'],
            ],
            'period' => ['from' => $from, 'to' => $last], 'windows' => $windows, 'daily' => $daily,
            'notes' => [
                'Radiação e ET₀ não estão na série persistida atual; não há balanço hídrico calculado.',
                'Uma variável faltante impede totais e extremos completos dessa variável; ausência de dado nunca vira zero.',
            ],
        ];
    }

    private function climateWindow(array $daily, string $id, string $label, string $from, string $to): array
    {
        $rows = array_values(array_filter($daily, fn (array $day): bool => $day['date'] >= $from && $day['date'] <= $to));
        $days = count($rows);
        $values = [];
        foreach (['rainMm', 'tMax', 'tMin'] as $variable) {
            $column = array_column($rows, $variable);
            $values[$variable] = count(array_filter($column, fn ($value): bool => $value !== null)) === $days ? $column : null;
        }
        $dryRun = $longestDryRun = 0;
        if ($values['rainMm'] !== null) {
            foreach ($values['rainMm'] as $rain) {
                $dryRun = $rain < 1 ? $dryRun + 1 : 0;
                $longestDryRun = max($longestDryRun, $dryRun);
            }
        }

        return [
            'id' => $id, 'label' => $label, 'from' => $from, 'to' => $to, 'days' => $days,
            'daysWithData' => count(array_filter($rows, fn (array $row): bool => $row['rainMm'] !== null && $row['tMax'] !== null && $row['tMin'] !== null)),
            'rainTotalMm' => $values['rainMm'] === null ? null : array_sum($values['rainMm']),
            'rainyDays' => $values['rainMm'] === null ? null : count(array_filter($values['rainMm'], fn ($value): bool => $value >= 1)),
            'longestDrySpellDays' => $values['rainMm'] === null ? null : $longestDryRun,
            'meanTMax' => $values['tMax'] === null ? null : array_sum($values['tMax']) / $days,
            'meanTMin' => $values['tMin'] === null ? null : array_sum($values['tMin']) / $days,
            'maxTMax' => $values['tMax'] === null ? null : max($values['tMax']),
            'minTMin' => $values['tMin'] === null ? null : min($values['tMin']),
            'heatDays' => $values['tMax'] === null ? null : count(array_filter($values['tMax'], fn ($value): bool => $value >= 35)),
            'radiationTotalMjM2' => null, 'et0TotalMm' => null, 'climateWaterBalanceMm' => null,
        ];
    }

    private function comparison(array $observations): ?array
    {
        ['left' => $left, 'right' => $right] = $observations;
        if (! $left['usable'] || ! $right['usable']) {
            return null;
        }
        $earlierSide = $left['acquisitionDate'] === $right['acquisitionDate'] ? null
            : ($left['acquisitionDate'] < $right['acquisitionDate'] ? 'left' : 'right');
        $earlier = $earlierSide === 'right' ? $right : $left;
        $later = $earlierSide === 'right' ? $left : $right;
        $delta = round($later['stats']['mean'] - $earlier['stats']['mean'], 4);
        $sameProduct = $left['satelliteId'] === $right['satelliteId'];
        $days = (int) abs(CarbonImmutable::parse($left['acquisitionDate'])->diffInDays(CarbonImmutable::parse($right['acquisitionDate']), false));
        $caveats = [
            $days === 0 ? 'As observações são do mesmo dia; não se conclui evolução temporal.'
                : 'A variação espectral pode refletir fase da cultura, atmosfera e máscaras; não mede variação de produtividade.',
            'As médias podem cobrir conjuntos diferentes de células válidas nas duas datas, não uma máscara de pixels pareados.',
        ];
        if (! $sameProduct) {
            $caveats[] = 'L1C e L2A têm correções atmosféricas diferentes e não são diretamente comparáveis.';
        }

        return [
            'daysBetween' => $days, 'earlierSide' => $earlierSide, 'deltaMean' => $delta,
            'deltaPercent' => $earlier['stats']['mean'] >= 0.1 ? round($delta / $earlier['stats']['mean'] * 100, 1) : null,
            'direction' => $delta >= 0.01 ? 'increase' : ($delta <= -0.01 ? 'decrease' : 'stable'),
            'sameSatellite' => $sameProduct, 'caveats' => $caveats,
        ];
    }

    private function history(array $field, array $metadata): array
    {
        $actualRaw = $metadata['actualYield'] ?? null;
        $targetRaw = $metadata['targetProductivity'] ?? null;
        $actual = $this->registeredYield($actualRaw);
        $target = $this->registeredYield($targetRaw);
        if ($actual === null) {
            return [
                'status' => 'unavailable',
                'message' => $actualRaw !== null && $actualRaw !== ''
                    ? 'O rendimento do cadastro deve ser positivo e válido em t/ha; o valor registrado não foi usado.'
                    : 'Sem produtividade colhida registrada para a gleba. Metas e médias regionais não são colheita observada.',
            ];
        }
        $sacks = fn (?float $tons): ?float => $tons !== null && $field['crop']['soybean'] ? round($tons * 1000 / 60, 1) : null;

        return [
            'status' => 'available', 'scale' => 'field', 'yieldTonHa' => $actual, 'yieldScHa' => $sacks($actual),
            'targetTonHa' => $target, 'targetScHa' => $sacks($target),
            'source' => 'Cadastro da área: rendimento em t/ha declarado pelo usuário, não verificado.'
                .($target === null && $targetRaw !== null && $targetRaw !== '' ? ' A meta cadastrada é inválida e não foi usada.' : ''),
            'period' => $field['season'], 'verified' => false,
        ];
    }

    private function registeredYield(mixed $raw): ?float
    {
        $value = WeatherValues::number(is_string($raw) ? str_replace(',', '.', trim($raw)) : $raw, 0, 1000);

        return $value !== null && $value > 0 ? $value : null;
    }

    private function report(array $context, array $observations, array $evolution, string $key): array
    {
        $field = $context['field'];
        $comparison = $this->comparison($observations);
        $last = max(array_column($observations, 'acquisitionDate'));
        $harvest = $field['expectedHarvestDate'];
        $signals = [];
        if ($comparison !== null && $comparison['sameSatellite']) {
            $title = $comparison['daysBetween'] === 0 ? 'Diferença espectral no mesmo dia' : match ($comparison['direction']) {
                'increase' => 'Aumento do NDVI médio', 'decrease' => 'Redução do NDVI médio', default => 'NDVI médio estável',
            };
            $signals[] = [
                'id' => 'ndvi-'.$comparison['direction'], 'title' => $title,
                'evidence' => 'Diferença de NDVI médio: '.number_format($comparison['deltaMean'], 4, ',', '.').'. Não é estimativa de produção.',
                'period' => min(array_column($observations, 'acquisitionDate')).' a '.$last, 'kind' => 'indication',
            ];
        }
        if ($context['climate']['status'] !== 'unavailable') {
            $window = $context['climate']['windows'][0];
            if ($window['heatDays'] !== null && $window['heatDays'] > 0) {
                $signals[] = ['id' => 'heat-days', 'title' => 'Dias com máxima modelada de pelo menos 35 °C',
                    'evidence' => $window['heatDays'].' dia(s) na série salva; não confirma calor ou dano na gleba.',
                    'period' => $window['from'].' a '.$window['to'], 'kind' => 'indication'];
            }
            if ($window['longestDrySpellDays'] !== null && $window['longestDrySpellDays'] >= 10) {
                $signals[] = ['id' => 'dry-spell', 'title' => 'Sequência de pouca chuva modelada',
                    'evidence' => $window['longestDrySpellDays'].' dia(s) consecutivos com chuva inferior a 1 mm na série salva.',
                    'period' => $window['from'].' a '.$window['to'], 'kind' => 'indication'];
            }
        }
        $complete = $observations['left']['usable'] && $observations['right']['usable'];
        $conclusions = [
            $comparison === null ? 'A comparação exige pelo menos 50% de células válidas em cada observação.'
                : 'As estatísticas e diferenças exibidas descrevem o NDVI das duas aquisições selecionadas; não confirmam alteração de rendimento.',
            self::NO_MODEL,
        ];
        if ($context['climate']['status'] === 'unavailable') {
            $conclusions[] = $context['climate']['reason'];
        }
        $limitations = [
            'NDVI não determina kg/ha, sacas, perda, dano, causalidade ou enquadramento no Proagro.',
            'Cada observação usa exclusivamente as bandas do ID e horário selecionados no catálogo STAC oficial.',
            'A série temporal usa mosaicos diários do mesmo produto, não substitui as duas janelas selecionadas e pode ter lacunas.',
            'A cobertura válida é a fração de células da geometria, incluindo o recorte de furos e multipartes; não é um percentual exato da área em solo.',
            'A grade tem no máximo 2.400 × 2.400 células e resolução nominal projetada de aproximadamente 10 m em EPSG:3857. A distância em solo varia com a latitude e a ampliação não cria resolução nativa.',
            'SCL e MSK_CLASSI/MSK_CLOUDS são máscaras aproximadas. Nuvens da cena não medem a cobertura limpa da gleba; as máscaras L1C são mais grosseiras e não garantem ausência de nuvem ou sombra.',
            'Área em hectares é uma aproximação local do polígono, não uma medida geodésica certificada. A coordenada cadastral é um ponto representativo.',
            'Cadastro, datas ausentes ou inválidas e rendimento declarado não foram confirmados por vistoria. Sacas de 60 kg são convertidas apenas para soja.',
            'Clima e referências regionais vêm somente de dados já persistidos e autorizados; esta análise não adquire clima nem calibra modelos.',
        ];
        if ($context['seasonNote'] !== null) {
            $limitations[] = $context['seasonNote'];
        }
        $sources = [[
            'name' => 'Copernicus Data Space / STAC e S3', 'role' => 'NDVI mascarado por geometria',
            'detail' => 'Bandas originais processadas localmente; amostras válidas divididas por geometryPixelCount, não pelos pixels do retângulo.',
        ], ['name' => 'MySQL / cadastro da área', 'role' => 'Cadastro e rendimento declarado', 'detail' => 'Somente dados da área autorizada; não são evidência de colheita verificada.']];
        if ($context['climate']['status'] !== 'unavailable') {
            $sources[] = ['name' => $context['climate']['source']['provider'], 'role' => 'Clima salvo',
                'detail' => $context['climate']['source']['dataset'].'; snapshot '.$context['climate']['source']['snapshotId']];
        }

        return [
            'status' => $complete ? 'spectral_only' : 'insufficient_data',
            'dataCompleteness' => $complete ? 'partial' : 'insufficient',
            'generatedAt' => now('UTC')->toISOString(), 'processingVersion' => self::VERSION, 'requestKey' => $key,
            'field' => $field, 'observations' => $observations, 'comparison' => $comparison, 'evolution' => $evolution,
            'climate' => $context['climate'], 'cropContext' => $context['cropContext'],
            'productivity' => [
                'history' => $this->history($field, $context['management']),
                'estimate' => ['status' => 'unavailable', 'reason' => 'no_validated_model', 'message' => self::NO_MODEL],
                'signals' => $signals, 'timing' => [
                    'expectedHarvestDate' => $harvest,
                    'daysToHarvest' => $harvest === null ? null : (int) CarbonImmutable::parse($last)->diffInDays(CarbonImmutable::parse($harvest), false),
                    'note' => $harvest === null ? 'Sem data de colheita válida no cadastro.' : 'Data do cadastro, não uma previsão por satélite.',
                ],
            ],
            'conclusions' => $conclusions,
            'recommendations' => ['Interpretar as imagens junto ao estágio da cultura e à evidência de campo.', 'Conferir as máscaras, a cobertura e o cadastro antes de comparar.', 'Registrar produtividade colhida e validar um modelo antes de prever rendimento.'],
            'limitations' => $limitations,
            'traceability' => [
                'fieldId' => $field['id'], 'fieldName' => $field['name'], 'sources' => $sources,
                'observations' => array_map(fn (array $observation): array => [
                    'side' => $observation['side'], 'queryId' => $observation['queryId'],
                    'satelliteLabel' => $observation['satelliteLabel'], 'acquisitionDate' => $observation['acquisitionDate'],
                    'acquired' => $observation['acquired'], 'sceneId' => $observation['sceneId'], 'quality' => 'Excelente',
                    'cloudCover' => $observation['cloudCover'], 'validCoverage' => $observation['stats']['validCoverage'] ?? null,
                ], array_values($observations)),
                'climatePeriod' => $context['climate']['period'] ?? null, 'processingVersion' => self::VERSION,
                'model' => ['status' => 'none', 'version' => null],
            ],
        ];
    }
}
