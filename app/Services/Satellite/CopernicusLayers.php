<?php

namespace App\Services\Satellite;

use App\Exceptions\IntegrationException;

class CopernicusLayers
{
    public const PRODUCTS = [
        'Sentinel2L2A' => 'sentinel-2-l2a',
        'Sentinel2L1C' => 'sentinel-2-l1c',
        'Sentinel1GRD' => 'sentinel-1-grd',
        'Landsat89L1' => 'landsat-c2-l1-oli-tirs',
    ];

    public const NDVI_COMPARISON_PRODUCTS = ['Sentinel2L2A', 'Sentinel2L1C'];

    public function metadata(string $product): array
    {
        return match ($product) {
            'Sentinel2L2A' => [
                'label' => 'Sentinel-2 L2A', 'sensor' => 'optical', 'availableFrom' => '2015-06-23',
                'resolutionM' => 10, 'supportsProductivityComparison' => true,
                'note' => 'Reflectância de superfície; bandas de 10/20 m e máscara SCL. Nuvens podem impedir leituras.',
            ],
            'Sentinel2L1C' => [
                'label' => 'Sentinel-2 L1C', 'sensor' => 'optical', 'availableFrom' => '2015-06-23',
                'resolutionM' => 10, 'supportsProductivityComparison' => true,
                'note' => 'Reflectância no topo da atmosfera; índices aparentes e bandas de 10/20 m. Não substitui L2A.',
            ],
            'Sentinel1GRD' => [
                'label' => 'Sentinel-1 GRD', 'sensor' => 'radar', 'availableFrom' => '2014-10-03',
                'resolutionM' => 20, 'supportsProductivityComparison' => false,
                'note' => 'Radar IW VV/VH calibrado em sigma0, independente de luz e nuvens. Sem correção de terreno nem remoção adicional de ruído. Espaçamento de 10 m, resolução efetiva aproximada de 20 m. Não é NDVI, umidade absoluta ou gamma0 corrigido por terreno.',
            ],
            'Landsat89L1' => [
                'label' => 'Landsat 8/9 L1', 'sensor' => 'optical', 'availableFrom' => '2021-01-01',
                'resolutionM' => 30, 'supportsProductivityComparison' => false,
                'note' => 'Acervo CDSE desde 2021; bandas ópticas de 30 m e reflectância no topo da atmosfera. O acesso fica bloqueado até liberação S3 e ativação no servidor. Índices aparentes não são intercambiáveis com Sentinel-2.',
            ],
            default => abort(422, 'Selecione um produto Copernicus suportado.'),
        };
    }

    public function assertEnabled(string $product): void
    {
        abort_if($product === 'Landsat89L1' && config('services.copernicus.landsat_enabled') !== true, 403,
            'O acesso às bandas Landsat está bloqueado. É necessário liberar a leitura S3 no CDSE antes de ativar esse produto.');
    }

    public function definitions(string $product): array
    {
        abort_unless(isset(self::PRODUCTS[$product]), 422, 'Selecione um produto Copernicus suportado.');
        if ($product === 'Sentinel1GRD') {
            return [
                'S1_VV' => ['label' => 'Radar VV (contraste em dB)', 'kind' => null, 'channels' => ['VV'], 'resolutionM' => 20, 'tone' => false],
                'S1_VH' => ['label' => 'Radar VH (contraste em dB)', 'kind' => null, 'channels' => ['VH'], 'resolutionM' => 20, 'tone' => false],
                'S1_RGB' => ['label' => 'Radar VV/VH (falsa cor)', 'kind' => null, 'channels' => ['VV', 'VH'], 'resolutionM' => 20, 'tone' => false],
            ];
        }
        if ($product === 'Landsat89L1') {
            $base = ['resolutionM' => 30, 'tone' => false];

            return [
                'L89_TRUE_COLOR' => ['label' => 'Cor natural', 'kind' => null, 'channels' => ['B04', 'B03', 'B02'], ...$base],
                'L89_FALSE_COLOR' => ['label' => 'Infravermelho colorido', 'kind' => null, 'channels' => ['B05', 'B04', 'B03'], ...$base],
                'L89_NDVI' => ['label' => 'NDVI aparente', 'kind' => 'ndvi', 'channels' => ['B05', 'B04'], ...$base],
                'L89_MOISTURE' => ['label' => 'Umidade aparente do dossel', 'kind' => 'moisture', 'channels' => ['B05', 'B06'], ...$base],
                'L89_NDWI' => ['label' => 'NDWI aparente', 'kind' => 'ndwi', 'channels' => ['B03', 'B05'], ...$base],
                'L89_SWIR' => ['label' => 'Composição SWIR', 'kind' => null, 'channels' => ['B07', 'B05', 'B04'], ...$base],
            ];
        }
        $rgb = ['kind' => null, 'channels' => ['B04', 'B03', 'B02'], 'resolutionM' => 10, 'tone' => false];
        $ndvi = ['kind' => 'ndvi', 'channels' => ['B08', 'B04'], 'resolutionM' => 10, 'tone' => false];
        $moisture = ['kind' => 'moisture', 'channels' => ['B8A', 'B11'], 'resolutionM' => 20, 'tone' => false];
        $ndwi = ['kind' => 'ndwi', 'channels' => ['B03', 'B08'], 'resolutionM' => 10, 'tone' => false];
        $swir = ['kind' => null, 'channels' => ['B12', 'B8A', 'B04'], 'resolutionM' => 20, 'tone' => false];
        if ($product === 'Sentinel2L2A') {
            return [
                '1_TRUE_COLOR' => ['label' => 'Cor natural', ...$rgb],
                '2_TONEMAPPED_NATURAL_COLOR' => ['label' => 'Cor natural otimizada', ...$rgb, 'tone' => true],
                '3_NDVI' => ['label' => 'NDVI', ...$ndvi],
                '5_MOISTURE-INDEX' => ['label' => 'Índice de umidade do dossel', ...$moisture],
                '6-SWIR' => ['label' => 'Composição SWIR', ...$swir],
                '7-NDWI' => ['label' => 'NDWI', ...$ndwi],
            ];
        }

        return [
            '1_TRUE-COLOR-L1C' => ['label' => 'Cor natural', ...$rgb],
            '2_FALSE-COLOR-L1C' => ['label' => 'Infravermelho colorido', ...$rgb, 'channels' => ['B08', 'B04', 'B03']],
            '2_TONEMAPPED-NATURAL-COLOR-L1C' => ['label' => 'Cor natural otimizada', ...$rgb, 'tone' => true],
            '3_NDVI-L1C' => ['label' => 'NDVI aparente', ...$ndvi],
            '4_FALSE-COLOR-URBAN-L1C' => ['label' => 'Composição SWIR/vermelho', ...$swir, 'channels' => ['B12', 'B11', 'B04']],
            '5_MOISTURE-INDEX-L1C' => ['label' => 'Umidade aparente', ...$moisture],
            '6_SWIR-L1C' => ['label' => 'Composição SWIR', ...$swir],
            '7_NDWI-L1C' => ['label' => 'NDWI aparente', ...$ndwi],
            '8_NDSI-L1C' => ['label' => 'NDSI', 'kind' => 'ndsi', 'channels' => ['B03', 'B11'], 'resolutionM' => 20, 'tone' => false],
        ];
    }

    public function definition(string $product, string $layer): array
    {
        $definition = $this->definitions($product)[$layer] ?? null;
        abort_if($definition === null, 422, 'A camada não pertence ao produto selecionado.');

        return $definition;
    }

    public function legend(string $product, string $layer): array
    {
        $definition = $this->definition($product, $layer);
        abort_if($definition['kind'] === null, 422, 'Esta camada não é um índice espectral.');

        return [
            'kind' => $definition['kind'], 'classes' => $this->classes($definition['kind']),
            'resolutionM' => $definition['resolutionM'],
            'note' => 'Faixas numéricas do índice, não classes de dano, saúde da lavoura ou produtividade. Transparência indica ausência de amostra válida ou máscara de qualidade.',
        ];
    }

    public function classify(string $kind, ?float $value): array
    {
        if ($value === null) {
            return ['label' => 'Sem amostra válida nesta célula e passagem.', 'color' => '#6b7280'];
        }
        foreach ($this->classes($kind) as $class) {
            if ($value >= $class['min'] && ($value < $class['max'] || ($class['max'] === 1.0 && $value === 1.0))) {
                return ['label' => $class['label'], 'color' => $class['color']];
            }
        }

        throw new IntegrationException('A fonte retornou um índice fora do intervalo permitido.');
    }

    public function classes(string $kind): array
    {
        $colors = [
            'ndvi' => ['#8c510a', '#d8b365', '#c7eae5', '#5ab4ac', '#01665e'],
            'ndwi' => ['#a6611a', '#dfc27d', '#c2e0eb', '#3597c4', '#015c91'],
            'moisture' => ['#a50026', '#fdae61', '#e0f3f8', '#74add1', '#313695'],
            'ndsi' => ['#525252', '#969696', '#c6dbef', '#6baed6', '#08519c'],
        ][$kind] ?? null;
        abort_if($colors === null, 422, 'Índice espectral não suportado.');
        $edges = [-1.0, 0.0, 0.2, 0.4, 0.6, 1.0];
        $labels = ['Índice negativo', 'Próximo de zero', 'Índice baixo', 'Índice intermediário', 'Índice alto'];
        $classes = [];
        foreach ($colors as $index => $color) {
            $classes[] = ['min' => $edges[$index], 'max' => $edges[$index + 1], 'label' => $labels[$index], 'color' => $color];
        }

        return $classes;
    }

    public function settings(string $product, string $layer, bool $statistics = false): array
    {
        $definition = $this->definition($product, $layer);
        abort_if($statistics && $definition['kind'] === null, 422, 'Selecione uma camada de índice para a inspeção.');

        return [
            ...$definition,
            'classes' => $definition['kind'] === null ? [] : $this->classes($definition['kind']),
        ];
    }

    public function fingerprint(): string
    {
        return hash('sha256', $this->program().json_encode([
            self::PRODUCTS, array_map($this->definitions(...), array_keys(self::PRODUCTS)),
            array_map($this->classes(...), ['ndvi', 'ndwi', 'moisture', 'ndsi']),
        ], JSON_THROW_ON_ERROR));
    }

    private function program(): string
    {
        $program = file_get_contents(resource_path('satellite'.DIRECTORY_SEPARATOR.'copernicus-raster.py'));
        if ($program === false || $program === '') {
            throw new IntegrationException('O programa de processamento orbital não está disponível.');
        }

        return $program;
    }
}
