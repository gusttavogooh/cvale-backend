<?php

namespace App\Services\Proagro;

use App\Models\User;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use JsonException;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

class AreaValidation
{
    private const MAX_PLOTS = 1000;

    private const MAX_GEOMETRY_BYTES = 8 * 1024 * 1024;

    private const MAX_COORDINATES = 200000;

    private const MAX_OUTPUT_BYTES = 1024 * 1024;

    private const METHOD = 'GEOS/PROJ: união das geometrias WGS84 completas e área geodésica em hectares';

    public function __construct(private PortfolioAccess $access) {}

    public function calculate(User $user, string $operationId): array
    {
        $snapshot = DB::transaction(function () use ($user, $operationId): array {
            $owner = $this->access->lockImporter($user);
            $operation = DB::table('proagro_operations')->where('id', $operationId)
                ->where('imported_by', $owner->getKey())->first(['area_financiada']);
            abort_if($operation === null, 404, 'Operação não encontrada para este perfil.');

            $query = DB::table('proagro_plots')->where('operation_id', $operationId);
            $sizes = (clone $query)->selectRaw(
                'COUNT(*) AS total, COALESCE(SUM(LENGTH(geometry_wkt)), 0) AS bytes'
            )->first();
            if ((int) $sizes->total > self::MAX_PLOTS || (int) $sizes->bytes > self::MAX_GEOMETRY_BYTES) {
                $this->limitExceeded();
            }

            $plots = $query->orderBy('num_gleba')->orderBy('id')
                ->limit(self::MAX_PLOTS + 1)->get(['id', 'num_gleba', 'geometry_wkt'])->all();
            $bytes = 0;
            $coordinates = 0;
            foreach ($plots as $plot) {
                $bytes += strlen($plot->geometry_wkt);
                $coordinates += substr_count($plot->geometry_wkt, ',') + 1;
            }
            if (count($plots) > self::MAX_PLOTS || $bytes > self::MAX_GEOMETRY_BYTES
                || $coordinates > self::MAX_COORDINATES) {
                $this->limitExceeded();
            }

            return ['financedHa' => (float) $operation->area_financiada, 'plots' => $plots];
        });

        $geometries = array_map(fn ($plot): string => $plot->geometry_wkt, $snapshot['plots']);
        $result = $this->runEngine(['geometries' => $geometries]);
        $areas = $result['plots'] ?? null;
        if (! is_array($areas) || ! array_is_list($areas) || count($areas) !== count($snapshot['plots'])) {
            $this->engineFailed('invalid_output');
        }

        $plots = [];
        $sum = 0.0;
        $valid = 0;
        foreach ($snapshot['plots'] as $index => $plot) {
            $area = $areas[$index];
            if (! is_array($area) || ! array_key_exists('areaHa', $area) || ! array_key_exists('reason', $area)) {
                $this->engineFailed('invalid_output');
            }
            if ($area['reason'] === null && $this->positiveNumber($area['areaHa'])) {
                $valid++;
                $sum += $area['areaHa'];
                $plots[] = [
                    'plotId' => $plot->id, 'plotNumber' => $plot->num_gleba,
                    'status' => 'valid', 'areaHa' => $area['areaHa'], 'reason' => null,
                ];
            } elseif ($area['areaHa'] === null && is_string($area['reason'])
                && $area['reason'] !== '' && strlen($area['reason']) <= 500) {
                $plots[] = [
                    'plotId' => $plot->id, 'plotNumber' => $plot->num_gleba,
                    'status' => 'invalid', 'areaHa' => null, 'reason' => $area['reason'],
                ];
            } else {
                $this->engineFailed('invalid_output');
            }
        }

        if (! array_key_exists('unionHa', $result)) {
            $this->engineFailed('invalid_output');
        }
        $complete = count($plots) > 0 && $valid === count($plots);
        $union = $result['unionHa'];
        if (($complete && ! $this->positiveNumber($union)) || (! $complete && $union !== null)) {
            $this->engineFailed('invalid_output');
        }
        $financed = $snapshot['financedHa'];

        return [
            'status' => $complete ? 'complete' : 'incomplete',
            'operationId' => $operationId,
            'financedHa' => $financed,
            'totalPlots' => count($plots),
            'validPlots' => $valid,
            'plots' => $plots,
            'sumHa' => $complete ? $sum : null,
            'unionHa' => $union,
            'overlapHa' => $complete ? $sum - $union : null,
            'differenceHa' => $complete ? $union - $financed : null,
            'differencePercent' => $complete && $financed > 0 ? ($union - $financed) / $financed * 100 : null,
            'method' => self::METHOD,
        ];
    }

    /** @return array{latitude: float, longitude: float} */
    public function representativePoint(string $geometry): array
    {
        return $this->representativePoints([$geometry])[0];
    }

    /** @param list<string> $geometries
     * @return list<array{latitude: float, longitude: float}>
     */
    public function representativePoints(array $geometries): array
    {
        $bytes = 0;
        $coordinates = 0;
        foreach ($geometries as $geometry) {
            $bytes += strlen($geometry);
            $coordinates += substr_count($geometry, ',') + 1;
        }
        if ($geometries === [] || count($geometries) > self::MAX_PLOTS
            || $bytes > self::MAX_GEOMETRY_BYTES || $coordinates > self::MAX_COORDINATES) {
            $this->limitExceeded();
        }

        $result = $this->runEngine(['geometries' => array_values($geometries)]);
        $plots = $result['plots'] ?? null;
        if (! is_array($plots) || ! array_is_list($plots) || count($plots) !== count($geometries)) {
            $this->engineFailed('invalid_point_output');
        }
        $points = [];
        foreach ($plots as $plot) {
            if (! is_array($plot)) {
                $this->engineFailed('invalid_point_output');
            }
            if (($plot['areaHa'] ?? null) === null && is_string($plot['reason'] ?? null)
                && ($plot['point'] ?? null) === null) {
                throw new AreaValidationException('A geometria da gleba não permite calcular um ponto para a consulta.', 422);
            }
            $point = $plot['point'] ?? null;
            if (($plot['reason'] ?? null) !== null || ! $this->positiveNumber($plot['areaHa'] ?? null)
                || ! is_array($point) || ! array_is_list($point) || count($point) !== 2
                || ! $this->coordinate($point[0], -180, 180) || ! $this->coordinate($point[1], -90, 90)) {
                $this->engineFailed('invalid_point_output');
            }
            $points[] = ['latitude' => (float) $point[1], 'longitude' => (float) $point[0]];
        }

        return $points;
    }

    public function analyzeFires(array $areas, array $fires): array
    {
        $this->validateFireAreas($areas);
        if (count($fires) > 25000) {
            $this->limitExceeded();
        }

        return $this->fireResult(['operation' => 'fire', 'areas' => $areas, 'fires' => $fires], count($areas));
    }

    public function analyzeFireSnapshot(array $areas, string $pointsDatabase, string $alertsDatabase): array
    {
        $this->validateFireAreas($areas);
        if (! is_file($pointsDatabase) || ! is_file($alertsDatabase)) {
            $this->engineFailed('fire_snapshot_unavailable');
        }

        return $this->fireResult([
            'operation' => 'fire-snapshot', 'areas' => $areas,
            'pointsDatabase' => $pointsDatabase, 'alertsDatabase' => $alertsDatabase,
        ], count($areas));
    }

    private function validateFireAreas(array $areas): void
    {
        $bytes = 0;
        $coordinates = 0;
        foreach ($areas as $area) {
            $bytes += strlen($area['wkt']);
            $coordinates += substr_count($area['wkt'], ',') + 1;
        }
        if (count($areas) > self::MAX_PLOTS || $bytes > self::MAX_GEOMETRY_BYTES
            || $coordinates > self::MAX_COORDINATES) {
            $this->limitExceeded();
        }
    }

    private function fireResult(array $payload, int $totalAreas): array
    {
        $result = $this->runEngine($payload);
        if (! is_array($result['alerts'] ?? null) || ! array_is_list($result['alerts'])
            || ($result['totalAreas'] ?? null) !== $totalAreas
            || ! is_int($result['invalidAreas'] ?? null)
            || ! is_array($result['invalidAreaDetails'] ?? null) || ! array_is_list($result['invalidAreaDetails'])
            || ! is_int($result['invalidPoints'] ?? null)
            || ! is_int($result['missingDetectionTimes'] ?? null)
            || ($result['geometryValidation'] ?? null) !== 'topological') {
            $this->engineFailed('invalid_fire_output');
        }

        return $result;
    }

    private function runEngine(array $payload): array
    {
        $python = config('services.geospatial.python');
        if (! is_string($python) || ! is_file($python) || ! is_executable($python)) {
            $this->engineFailed('python_unavailable');
        }

        try {
            $input = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->engineFailed('invalid_geometry_encoding');
        }

        $slot = $this->acquireSlot();
        try {
            try {
                $process = new Process([
                    $python, '-I', '-B', '-X', 'utf8',
                    resource_path('geospatial'.DIRECTORY_SEPARATOR.'area_diagnostics.py'),
                ], base_path(), ['PROJ_NETWORK' => 'OFF'], $input, 20);
                $outputBytes = 0;
                try {
                    $process->run(function (string $type, string $chunk) use (&$outputBytes): void {
                        $outputBytes += strlen($chunk);
                        if ($outputBytes > self::MAX_OUTPUT_BYTES) {
                            throw new AreaValidationException('A resposta do cálculo de área excedeu o limite permitido.');
                        }
                    });
                } catch (AreaValidationException $error) {
                    $process->stop(0);
                    Log::error('Falha no mecanismo geoespacial.', ['stage' => 'output_limit']);
                    throw $error;
                }
            } catch (ProcessException $error) {
                Log::error('Falha no mecanismo geoespacial.', ['stage' => 'process', 'type' => class_basename($error)]);
                throw new AreaValidationException('A conferência de área está indisponível. Verifique a configuração geoespacial e tente novamente.');
            }

            if (! $process->isSuccessful()) {
                Log::error('Falha no mecanismo geoespacial.', [
                    'stage' => 'exit', 'exit_code' => $process->getExitCode(),
                ]);
                throw new AreaValidationException('A conferência de área está indisponível. Verifique a configuração geoespacial e tente novamente.');
            }
            try {
                $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $this->engineFailed('invalid_output');
            }
            if (! is_array($result)) {
                $this->engineFailed('invalid_output');
            }

            return $result;
        } finally {
            $slot->release();
        }
    }

    private function acquireSlot(): Lock
    {
        for ($index = 0; $index < 3; $index++) {
            $slot = Cache::lock("geospatial:area:slot:{$index}", 45);
            if ($slot->get()) {
                return $slot;
            }
        }

        throw new AreaValidationException('Há cálculos de área em andamento. Aguarde e tente novamente.', retryAfterSeconds: 5);
    }

    private function positiveNumber(mixed $value): bool
    {
        return (is_float($value) || is_int($value)) && is_finite((float) $value) && $value > 0;
    }

    private function coordinate(mixed $value, int $min, int $max): bool
    {
        return (is_float($value) || is_int($value)) && is_finite((float) $value)
            && $value >= $min && $value <= $max;
    }

    private function limitExceeded(): never
    {
        throw new AreaValidationException(
            'A operação excede o limite de 1.000 glebas, 8 MiB de geometria ou 200.000 posições para cálculo de área.',
            413,
        );
    }

    private function engineFailed(string $stage): never
    {
        Log::error('Falha no mecanismo geoespacial.', ['stage' => $stage]);
        throw new AreaValidationException('A conferência de área está indisponível. Verifique a configuração geoespacial e tente novamente.');
    }
}
