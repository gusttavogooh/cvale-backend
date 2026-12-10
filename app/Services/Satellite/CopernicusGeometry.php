<?php

namespace App\Services\Satellite;

use App\Exceptions\IntegrationException;
use GdImage;

class CopernicusGeometry
{
    private const EXTENT = 20037508.342789244;

    public function prepare(array $geometry): array
    {
        abort_unless(in_array($geometry['type'] ?? null, ['Polygon', 'MultiPolygon'], true), 422, 'A consulta orbital exige uma área poligonal.');
        $source = $geometry['type'] === 'Polygon' ? [$geometry['coordinates']] : $geometry['coordinates'];
        abort_if(count($source) > 128 || strlen(json_encode($geometry, JSON_THROW_ON_ERROR)) > 262144, 422, 'A geometria excede o limite da consulta orbital.');
        $polygons = [];
        $vertices = 0;
        $west = $south = INF;
        $east = $north = -INF;
        foreach ($source as $polygon) {
            $rings = [];
            foreach ($polygon as $ring) {
                $projected = [];
                foreach ($ring as $point) {
                    abort_if(++$vertices > 10000, 422, 'A geometria possui coordenadas demais para a consulta orbital.');
                    [$x, $y] = $this->project((float) $point[0], (float) $point[1]);
                    $west = min($west, $x);
                    $east = max($east, $x);
                    $south = min($south, $y);
                    $north = max($north, $y);
                    $projected[] = [$x, $y];
                }
                $rings[] = $projected;
            }
            $polygons[] = $rings;
        }
        abort_if(! is_finite($west) || $east <= $west || $north <= $south || $east - $west > self::EXTENT, 422, 'A área não é compatível com a projeção da consulta orbital.');

        return [
            'geometry' => ['type' => $geometry['type'], 'coordinates' => $geometry['type'] === 'Polygon' ? $polygons[0] : $polygons],
            'bbox' => [$west, $south, $east, $north],
        ];
    }

    public function project(float $longitude, float $latitude): array
    {
        abort_if(! is_finite($longitude) || ! is_finite($latitude) || abs($longitude) > 180 || abs($latitude) > 85.0511287798066,
            422, 'Coordenadas fora da projeção orbital suportada.');

        return [$longitude * self::EXTENT / 180, log(tan(M_PI / 4 + deg2rad($latitude) / 2)) * self::EXTENT / M_PI];
    }

    public function statisticsGrid(array $spatial): array
    {
        [$west, $south, $east, $north] = $spatial['bbox'];
        $width = max(1, (int) ceil(($east - $west) / 10));
        $height = max(1, (int) ceil(($north - $south) / 10));
        abort_if(max($width, $height) > 2400, 422, 'A área excede a grade de 2.400 células por lado. Selecione uma gleba menor.');

        return ['width' => $width, 'height' => $height];
    }

    public function areaHectares(array $geometry): float
    {
        $polygons = $geometry['type'] === 'Polygon' ? [$geometry['coordinates']] : $geometry['coordinates'];
        $total = 0.0;
        foreach ($polygons as $polygon) {
            [$longitude, $latitude] = $polygon[0][0];
            $metersLongitude = 111320 * cos(deg2rad($latitude));
            foreach ($polygon as $index => $ring) {
                $twiceArea = 0.0;
                for ($position = 1; $position < count($ring); $position++) {
                    $twiceArea += ($ring[$position - 1][0] - $longitude) * $metersLongitude * ($ring[$position][1] - $latitude) * 110574
                        - ($ring[$position][0] - $longitude) * $metersLongitude * ($ring[$position - 1][1] - $latitude) * 110574;
                }
                $total += ($index === 0 ? 1 : -1) * abs($twiceArea) / 2;
            }
        }
        abort_if(! is_finite($total) || $total <= 0, 422, 'A geometria não permite calcular a área aproximada da gleba.');

        return $total / 10000;
    }

    public function tile(int $zoom, int $x, int $y): array
    {
        abort_if($zoom < 7 || $zoom > 22 || min($x, $y) < 0 || max($x, $y) >= (1 << $zoom), 422, 'Coordenadas do tile orbital inválidas.');
        $span = 2 * self::EXTENT / (1 << $zoom);
        $west = -self::EXTENT + $x * $span;
        $north = self::EXTENT - $y * $span;

        return [$west, $north - $span, $west + $span, $north];
    }

    public function cell(float $longitude, float $latitude, int $resolution): array
    {
        [$x, $y] = $this->project($longitude, $latitude);
        $west = floor($x / $resolution) * $resolution;
        $south = floor($y / $resolution) * $resolution;

        return [$west, $south, $west + $resolution, $south + $resolution];
    }

    public function covers(array $geometry, float $x, float $y): bool
    {
        $polygons = $geometry['type'] === 'Polygon' ? [$geometry['coordinates']] : $geometry['coordinates'];
        foreach ($polygons as $polygon) {
            $outer = $this->ringPosition($polygon[0], $x, $y);
            if ($outer === 0) {
                return true;
            }
            if ($outer < 0) {
                continue;
            }
            $inside = true;
            foreach (array_slice($polygon, 1) as $hole) {
                $position = $this->ringPosition($hole, $x, $y);
                if ($position === 0) {
                    return true;
                }
                if ($position > 0) {
                    $inside = false;
                    break;
                }
            }
            if ($inside) {
                return true;
            }
        }

        return false;
    }

    private function ringPosition(array $ring, float $x, float $y): int
    {
        $inside = false;
        for ($index = 1; $index < count($ring); $index++) {
            [$ax, $ay] = $ring[$index - 1];
            [$bx, $by] = $ring[$index];
            $cross = ($x - $ax) * ($by - $ay) - ($y - $ay) * ($bx - $ax);
            if ($cross === 0.0 && $x >= min($ax, $bx) && $x <= max($ax, $bx) && $y >= min($ay, $by) && $y <= max($ay, $by)) {
                return 0;
            }
            if (($ay > $y) !== ($by > $y) && $x < ($bx - $ax) * ($y - $ay) / ($by - $ay) + $ax) {
                $inside = ! $inside;
            }
        }

        return $inside ? 1 : -1;
    }

    public function mask(array $geometry, array $bbox): GdImage
    {
        $mask = imagecreatetruecolor(256, 256);
        if (! $mask instanceof GdImage) {
            throw new IntegrationException('Não foi possível preparar o recorte orbital.');
        }
        $polygons = $geometry['type'] === 'Polygon' ? [$geometry['coordinates']] : $geometry['coordinates'];
        foreach ($polygons as $polygon) {
            $part = imagecreatetruecolor(256, 256);
            if (! $part instanceof GdImage) {
                throw new IntegrationException('Não foi possível preparar o recorte orbital.');
            }
            foreach ($polygon as $index => $ring) {
                $points = [];
                foreach ($ring as [$x, $y]) {
                    $points[] = (int) round(($x - $bbox[0]) / ($bbox[2] - $bbox[0]) * 256);
                    $points[] = (int) round(($bbox[3] - $y) / ($bbox[3] - $bbox[1]) * 256);
                }
                imagefilledpolygon($part, $points, $index === 0 ? 0xFFFFFF : 0x000000);
            }
            imagecolortransparent($part, 0x000000);
            imagecopy($mask, $part, 0, 0, 0, 0, 256, 256);
            unset($part);
        }

        return $mask;
    }

    public function emptyMask(GdImage $mask): bool
    {
        for ($y = 0; $y < 256; $y++) {
            for ($x = 0; $x < 256; $x++) {
                if (imagecolorat($mask, $x, $y) !== 0) {
                    return false;
                }
            }
        }

        return true;
    }

    public function clip(?string $bytes, GdImage $mask): string
    {
        if ($bytes === null) {
            $image = imagecreatetruecolor(256, 256);
        } else {
            $this->assertPng($bytes);
            $image = @imagecreatefromstring($bytes);
        }
        if (! $image instanceof GdImage || imagesx($image) !== 256 || imagesy($image) !== 256
            || (! imageistruecolor($image) && ! imagepalettetotruecolor($image))) {
            throw new IntegrationException('A fonte orbital não retornou um PNG íntegro de 256 pixels.');
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
        for ($y = 0; $y < 256; $y++) {
            for ($x = 0; $x < 256; $x++) {
                if ($bytes === null || imagecolorat($mask, $x, $y) === 0) {
                    imagesetpixel($image, $x, $y, $transparent);
                }
            }
        }
        ob_start();
        try {
            $written = imagepng($image, null, 6);
            $png = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (! $written || ! is_string($png)) {
            throw new IntegrationException('Não foi possível codificar o recorte orbital.');
        }
        $this->assertPng($png);

        return $png;
    }

    public function assertPng(string $bytes): void
    {
        if (strlen($bytes) < 45 || strlen($bytes) > 1048576 || ! str_starts_with($bytes, "\x89PNG\r\n\x1a\n")
            || substr($bytes, 12, 4) !== 'IHDR' || substr($bytes, 16, 8) !== pack('NN', 256, 256)
            || ! str_ends_with($bytes, "\x00\x00\x00\x00IEND\xaeB\x60\x82")) {
            throw new IntegrationException('A fonte orbital não retornou um PNG válido de 256 pixels.');
        }
    }
}
