<?php

namespace App\Services\Weather;

use App\Exceptions\IntegrationException;
use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;

class WeatherValues
{
    public static function json(array $response, bool $list = true, bool $allowNoContent = false): array
    {
        if ($allowNoContent && $response['status'] === 204 && trim($response['body']) === '') {
            return [];
        }
        try {
            $payload = json_decode($response['body'], true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new IntegrationException('A fonte meteorológica retornou JSON inválido.');
        }
        if (! is_array($payload) || ! str_starts_with(ltrim($response['body']), $list ? '[' : '{')
            || ($list && ! array_is_list($payload))) {
            throw new IntegrationException('A fonte meteorológica retornou um formato inesperado.');
        }

        return $payload;
    }

    public static function number(mixed $value, float $minimum, float $maximum): ?float
    {
        if ((! is_int($value) && ! is_float($value) && ! is_string($value))
            || ! is_numeric($value)) {
            return null;
        }
        $number = (float) $value;

        return is_finite($number) && $number >= $minimum && $number <= $maximum ? $number : null;
    }

    public static function text(mixed $value, int $maximum = 1000): ?string
    {
        if (! is_string($value) || strlen($value) > $maximum) {
            return null;
        }
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($value))
            ?? throw new IntegrationException('A fonte contém um texto meteorológico inválido.'));

        return $text === '' ? null : $text;
    }

    public static function instant(mixed $value, ?string $defaultZone = null): ?string
    {
        if (is_int($value) && $value > 0 && $value < 7258118400) {
            $date = new DateTimeImmutable('@'.$value);
        } elseif (is_string($value) && preg_match(
            '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}[ T][0-9]{2}:[0-9]{2}(?::[0-9]{2}(?:\.[0-9]{1,6})?)?(Z|[+-][0-9]{2}:?[0-9]{2})?\z/',
            $value, $match
        ) && ($defaultZone !== null || isset($match[1]))) {
            try {
                $date = new DateTimeImmutable($value, new DateTimeZone($defaultZone ?? 'UTC'));
            } catch (DateMalformedStringException) {
                return null;
            }
            $errors = DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                return null;
            }
        } else {
            return null;
        }

        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    public static function nearby(array $stations, float $latitude, float $longitude, float $radiusKm, int $limit): array
    {
        $nearby = [];
        foreach ($stations as $station) {
            $deltaLatitude = deg2rad($station['latitude'] - $latitude);
            $deltaLongitude = deg2rad($station['longitude'] - $longitude);
            $a = sin($deltaLatitude / 2) ** 2 + cos(deg2rad($latitude))
                * cos(deg2rad($station['latitude'])) * sin($deltaLongitude / 2) ** 2;
            $distance = 6371.0088 * 2 * asin(sqrt(max(0, min(1, $a))));
            if ($distance <= $radiusKm) {
                $nearby[] = [...$station, 'distanceKm' => $distance];
            }
        }
        usort($nearby, fn (array $left, array $right): int => $left['distanceKm'] <=> $right['distanceKm']
            ?: strcmp($left['code'], $right['code']));

        return array_slice($nearby, 0, $limit);
    }
}
