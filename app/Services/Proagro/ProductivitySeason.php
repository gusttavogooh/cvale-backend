<?php

namespace App\Services\Proagro;

use Carbon\CarbonImmutable;
use JsonException;
use stdClass;
use UnexpectedValueException;

class ProductivitySeason
{
    /**
     * @param  array{cycleDays: ?int}  $crop
     * @return array{year: int, label: string, harvestDate: string, estimated: bool, basis: string, ambiguousYear: bool, window: ?array{from: string, to: string}}|null
     *
     * @throws JsonException
     */
    public function derive(stdClass $operation, array $crop): ?array
    {
        $source = $operation->dados_origem === null
            ? [] : json_decode($operation->dados_origem, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($source)) {
            throw new UnexpectedValueException('Os dados de origem da operação são inválidos.');
        }

        $planting = $this->date($operation->data_inicio_plantio) ?? $this->date($operation->data_final_plantio);
        $due = $this->date($operation->data_vencimento);
        $harvest = $this->date($source['data_inicio_colheita'] ?? null);
        $release = $this->releaseMonth($source['ano_mes_liberacao'] ?? null);
        $cycle = $crop['cycleDays'];
        $basis = null;

        if ($harvest !== null && ($planting === null || $harvest > $planting)) {
            $basis = 'harvest_date';
        } elseif ($cycle !== null && $planting !== null) {
            $harvest = $planting->addDays($cycle);
            $basis = 'planting_cycle';
        } elseif ($cycle !== null && $release !== null) {
            $harvest = $release->addDays($cycle);
            $basis = 'release_month';
        } elseif ($due !== null) {
            $harvest = $due;
            $basis = 'due_date';
        } else {
            return null;
        }

        $year = $harvest->year;
        $plantingSource = $planting ?? ($basis === 'release_month' ? $release : null);
        $plantingYear = $plantingSource !== null && $plantingSource->year <= $year ? $plantingSource->year : null;
        $label = $plantingYear !== null && $plantingYear !== $year
            ? $plantingYear.'/'.substr((string) $year, -2) : (string) $year;
        $startOfYear = $harvest->startOfYear();

        return [
            'year' => $year,
            'label' => $label,
            'harvestDate' => $harvest->toDateString(),
            'estimated' => $basis !== 'harvest_date',
            'basis' => $basis,
            'ambiguousYear' => $harvest <= $startOfYear->addDays(15)
                || $harvest >= $startOfYear->addYear()->subDays(15),
            'window' => $this->window($planting, $harvest, $due, $cycle, $basis !== 'harvest_date'),
        ];
    }

    private function window(
        ?CarbonImmutable $planting,
        CarbonImmutable $harvest,
        ?CarbonImmutable $due,
        ?int $cycle,
        bool $estimated,
    ): ?array {
        if ($cycle === null) {
            return null;
        }
        $from = $planting ?? $harvest->subDays($cycle);
        $to = $harvest->addDays($estimated ? 14 : 7);
        if ($due !== null && $due < $to && $due >= $from->addDays(60)) {
            $to = $due;
        }
        if ($to < $from->addDays(30)) {
            return null;
        }
        if ($to > $from->addDays(330)) {
            $from = $to->subDays(330);
        }

        return ['from' => $from->toDateString(), 'to' => $to->toDateString()];
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return CarbonImmutable::create((int) $parts[1], (int) $parts[2], (int) $parts[3], 0, 0, 0, 'UTC');
    }

    private function releaseMonth(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/\A(\d{4})-?(0[1-9]|1[0-2])\z/', trim($value), $parts)) {
            return null;
        }

        return $this->date("{$parts[1]}-{$parts[2]}-01");
    }
}
