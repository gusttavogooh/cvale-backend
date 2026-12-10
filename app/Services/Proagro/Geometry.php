<?php

namespace App\Services\Proagro;

class Geometry
{
    public function fromGeoJson(mixed $value): ?array
    {
        $wkt = $this->toWkt($value);

        return $wkt === null ? null : $this->parse($wkt);
    }

    public function toWkt(mixed $value): ?string
    {
        if (! is_array($value) || ! in_array($value['type'] ?? null, ['Polygon', 'MultiPolygon'], true)
            || ! is_array($value['coordinates'] ?? null)) {
            return null;
        }
        $polygons = $value['type'] === 'Polygon' ? [$value['coordinates']] : $value['coordinates'];
        $groups = [];
        foreach ($polygons as $polygon) {
            if (! is_array($polygon) || $polygon === []) {
                return null;
            }
            $rings = [];
            foreach ($polygon as $ring) {
                if (! is_array($ring) || $ring === []) {
                    return null;
                }
                $positions = [];
                foreach ($ring as $point) {
                    if (! is_array($point) || ! array_is_list($point) || count($point) < 2 || count($point) > 3) {
                        return null;
                    }
                    foreach ($point as $number) {
                        if ((! is_int($number) && ! is_float($number)) || ! is_finite((float) $number)) {
                            return null;
                        }
                    }
                    $positions[] = implode(' ', array_map(
                        fn ($number) => json_encode($number, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                        $point,
                    ));
                }
                $rings[] = '('.implode(',', $positions).')';
            }
            $groups[] = '('.implode(',', $rings).')';
        }
        $wkt = $value['type'] === 'Polygon' ? ($groups[0] ?? '') : '('.implode(',', $groups).')';

        return strtoupper($value['type']).' '.$wkt;
    }

    public function center(array $geometry): ?array
    {
        $polygons = $geometry['type'] === 'Polygon' ? [$geometry['coordinates']] : $geometry['coordinates'];
        $west = $south = INF;
        $east = $north = -INF;
        foreach ($polygons as $polygon) {
            foreach ($polygon[0] ?? [] as $point) {
                $west = min($west, $point[0]);
                $east = max($east, $point[0]);
                $south = min($south, $point[1]);
                $north = max($north, $point[1]);
            }
        }

        return is_finite($west) && is_finite($south) ? [($west + $east) / 2, ($south + $north) / 2] : null;
    }

    public function parse(string $value): ?array
    {
        $pattern = '/\A(?:SRID\s*=\s*(\d+)\s*;\s*)?(POLYGON|MULTIPOLYGON)(?:\s+(Z))?\s*([\s\S]*)\z/i';
        if (! preg_match($pattern, trim($value), $match) || ($match[1] !== '' && $match[1] !== '4326')) {
            return null;
        }

        $dimension = strtoupper($match[3]) === 'Z' ? 3 : null;
        $parseRing = function (string $input) use (&$dimension): ?array {
            $contents = $this->unwrapGroup($input);
            if ($contents === null || $contents === '') {
                return null;
            }
            $positions = array_map('trim', explode(',', $contents));
            $number = '[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?';
            $positionPattern = '/\A'.$number.'(?:\s+'.$number.'){1,2}\z/';
            if (count($positions) < 4) {
                return null;
            }

            $ring = [];
            foreach ($positions as $position) {
                if (! preg_match($positionPattern, $position)) {
                    return null;
                }
                $point = array_map('floatval', preg_split('/\s+/', $position));
                $dimension ??= count($point);
                if (count($point) !== $dimension || ! is_finite($point[0]) || ! is_finite($point[1])
                    || $point[0] < -180 || $point[0] > 180 || $point[1] < -90 || $point[1] > 90) {
                    return null;
                }
                if (count($point) === 3 && ! is_finite($point[2])) {
                    return null;
                }
                $ring[] = $point;
            }

            $first = $ring[0];
            $last = $ring[count($ring) - 1];
            if ($first !== $last) {
                return null;
            }

            $twiceArea = 0.0;
            for ($index = 1; $index < count($ring); $index++) {
                $twiceArea += ($ring[$index - 1][0] - $first[0]) * ($ring[$index][1] - $first[1])
                    - ($ring[$index][0] - $first[0]) * ($ring[$index - 1][1] - $first[1]);
            }

            return is_finite($twiceArea) && $twiceArea !== 0.0 ? $ring : null;
        };

        $parsePolygon = function (string $input) use ($parseRing): ?array {
            $contents = $this->unwrapGroup($input);
            $groups = $contents === null ? null : $this->splitGroups($contents);
            if ($groups === null) {
                return null;
            }
            $rings = [];
            foreach ($groups as $group) {
                $ring = $parseRing($group);
                if ($ring === null) {
                    return null;
                }
                $rings[] = $ring;
            }

            return $rings;
        };

        if (strtoupper($match[2]) === 'POLYGON') {
            $coordinates = $parsePolygon($match[4]);

            return $coordinates === null ? null : ['type' => 'Polygon', 'coordinates' => $coordinates];
        }

        $contents = $this->unwrapGroup($match[4]);
        $groups = $contents === null ? null : $this->splitGroups($contents);
        if ($groups === null) {
            return null;
        }
        $polygons = [];
        foreach ($groups as $group) {
            $polygon = $parsePolygon($group);
            if ($polygon === null) {
                return null;
            }
            $polygons[] = $polygon;
        }

        return ['type' => 'MultiPolygon', 'coordinates' => $polygons];
    }

    private function unwrapGroup(string $value): ?string
    {
        $value = trim($value);
        if (! str_starts_with($value, '(') || ! str_ends_with($value, ')')) {
            return null;
        }
        $depth = 0;
        $length = strlen($value);
        for ($index = 0; $index < $length; $index++) {
            $depth += $value[$index] === '(' ? 1 : ($value[$index] === ')' ? -1 : 0);
            if ($depth < 0 || ($depth === 0 && $index < $length - 1)) {
                return null;
            }
        }

        return $depth === 0 ? trim(substr($value, 1, -1)) : null;
    }

    private function splitGroups(string $value): ?array
    {
        $groups = [];
        $depth = 0;
        $start = 0;
        $length = strlen($value);
        for ($index = 0; $index < $length; $index++) {
            $depth += $value[$index] === '(' ? 1 : ($value[$index] === ')' ? -1 : 0);
            if ($depth < 0) {
                return null;
            }
            if ($value[$index] === ',' && $depth === 0) {
                $group = trim(substr($value, $start, $index - $start));
                if ($group === '') {
                    return null;
                }
                $groups[] = $group;
                $start = $index + 1;
            }
        }
        $last = trim(substr($value, $start));
        if ($depth !== 0 || $last === '') {
            return null;
        }
        $groups[] = $last;

        return $groups;
    }
}
