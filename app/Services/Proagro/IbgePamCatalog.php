<?php

namespace App\Services\Proagro;

class IbgePamCatalog
{
    private const CROPS = [
        'soja' => ['1612', '81', '2713', 'Soja (em grão)', null],
        'milho' => ['1612', '81', '2711', 'Milho (em grão)', 'A média municipal reúne a 1ª e a 2ª safra de milho no ano.'],
        'trigo' => ['1612', '81', '2716', 'Trigo (em grão)', null],
        'cebola' => ['1612', '81', '2697', 'Cebola', null],
        'feijao' => ['1612', '81', '2702', 'Feijão (em grão)', 'A média municipal reúne todas as safras de feijão no ano.'],
        'arroz' => ['1612', '81', '2692', 'Arroz (em casca)', null],
        'aveia' => ['1612', '81', '2693', 'Aveia (em grão)', null],
        'cevada' => ['1612', '81', '2699', 'Cevada (em grão)', null],
        'sorgo' => ['1612', '81', '2714', 'Sorgo (em grão)', null],
        'girassol' => ['1612', '81', '109179', 'Girassol (em grão)', null],
        'canola' => ['1612', '81', '83384', 'Canola', null],
        'algodao' => ['1612', '81', '2689', 'Algodão herbáceo (em caroço)', null],
        'batata' => ['1612', '81', '2695', 'Batata-inglesa', 'A média municipal reúne todas as safras de batata no ano.'],
        'tomate' => ['1612', '81', '2715', 'Tomate', null],
        'alho' => ['1612', '81', '2690', 'Alho', null],
        'fumo' => ['1612', '81', '2703', 'Fumo (em folha)', null],
        'cafe' => ['1613', '82', '2723', 'Café (em grão) Total', null],
        'maca' => ['1613', '82', '2735', 'Maçã', null],
        'uva' => ['1613', '82', '2748', 'Uva', null],
        'laranja' => ['1613', '82', '2733', 'Laranja', null],
        'banana' => ['1613', '82', '2720', 'Banana (cacho)', null],
    ];

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys(self::CROPS);
    }

    /** @return array{key: string, table: string, classification: string, code: string, name: string, caveat: ?string}|null */
    public function product(string $key): ?array
    {
        if (! isset(self::CROPS[$key])) {
            return null;
        }
        [$table, $classification, $code, $name, $caveat] = self::CROPS[$key];

        return compact('key', 'table', 'classification', 'code', 'name', 'caveat');
    }
}
