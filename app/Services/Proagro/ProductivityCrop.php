<?php

namespace App\Services\Proagro;

class ProductivityCrop
{
    // Faixas e ciclos do catálogo de produtividade da API anterior.
    private const CROPS = [
        ['soja', 'Soja', ['soja'], [], 300, 7000, 125],
        ['milho', 'Milho', ['milho'], ['verde', 'pipoca', 'doce', 'silagem', 'forragem'], 500, 18000, 150],
        ['trigo', 'Trigo', ['trigo'], ['mourisco', 'sarraceno'], 300, 9000, 135],
        ['cebola', 'Cebola', ['cebola'], [], 3000, 80000, 150],
        ['feijao', 'Feijão', ['feijao'], ['vagem'], 200, 5000, 90],
        ['arroz', 'Arroz', ['arroz'], [], 1000, 13000, 135],
        ['aveia', 'Aveia', ['aveia'], [], 300, 6000, 140],
        ['cevada', 'Cevada', ['cevada'], [], 300, 8000, 140],
        ['sorgo', 'Sorgo', ['sorgo'], ['forrageiro', 'silagem'], 500, 10000, 130],
        ['girassol', 'Girassol', ['girassol'], [], 300, 4500, 120],
        ['canola', 'Canola', ['canola'], [], 300, 4500, 150],
        ['algodao', 'Algodão', ['algodao'], [], 500, 7000, 180],
        ['batata', 'Batata-inglesa', ['batata'], ['doce'], 5000, 70000, 110],
        ['tomate', 'Tomate', ['tomate'], [], 10000, 250000, 120],
        ['alho', 'Alho', ['alho'], [], 2000, 25000, 170],
        ['fumo', 'Fumo', ['fumo', 'tabaco'], [], 800, 4000, 150],
        ['cafe', 'Café', ['cafe'], [], 300, 6000, null],
        ['maca', 'Maçã', ['maca'], [], 5000, 80000, null],
        ['uva', 'Uva', ['uva'], [], 2000, 50000, null],
        ['laranja', 'Laranja', ['laranja'], [], 5000, 80000, null],
        ['banana', 'Banana', ['banana'], [], 3000, 60000, null],
    ];

    /**
     * @return array{key: string, name: string, min: int, max: int, cycleDays: ?int}
     */
    public function identity(?string $name): array
    {
        $text = trim($name ?? '');
        $normalized = NormalizedText::key($text);
        $tokens = array_filter(explode(' ', $normalized));
        $matches = array_values(array_filter(self::CROPS, function (array $crop) use ($tokens): bool {
            return array_intersect($crop[2], $tokens) !== [] && array_intersect($crop[3], $tokens) === [];
        }));

        if (count($matches) === 1) {
            [$key, $label, , , $min, $max, $cycle] = $matches[0];

            return ['key' => $key, 'name' => $label, 'min' => $min, 'max' => $max, 'cycleDays' => $cycle];
        }

        $key = rtrim(substr(str_replace(' ', '_', $normalized), 0, 40), '_');
        $lower = mb_strtolower($text);
        $label = $lower === '' ? 'Cultura não informada' : mb_strtoupper(mb_substr($lower, 0, 1)).mb_substr($lower, 1);

        return [
            'key' => strlen($key) >= 2 ? $key : 'outra',
            'name' => $label,
            'min' => 50,
            'max' => 300000,
            'cycleDays' => 150,
        ];
    }
}
