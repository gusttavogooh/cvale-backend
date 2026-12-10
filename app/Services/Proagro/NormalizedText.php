<?php

namespace App\Services\Proagro;

use Normalizer;
use RuntimeException;

class NormalizedText
{
    public static function key(string $text): string
    {
        $decomposed = Normalizer::normalize($text, Normalizer::FORM_D);
        if ($decomposed === false) {
            throw new RuntimeException('Não foi possível normalizar o texto.');
        }
        $withoutAccents = preg_replace('/[\x{0300}-\x{036f}]/u', '', $decomposed)
            ?? throw new RuntimeException('Não foi possível normalizar o texto.');

        return trim(preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($withoutAccents))
            ?? throw new RuntimeException('Não foi possível normalizar o texto.'));
    }
}
