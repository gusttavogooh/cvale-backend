<?php

namespace App\Services\Satellite;

use App\Exceptions\IntegrationException;
use Illuminate\Support\Facades\Log;
use JsonException;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

class CopernicusRaster
{
    public function run(array $payload): array
    {
        $python = config('services.geospatial.python');
        if (! is_string($python) || ! is_file($python) || ! is_executable($python)) {
            $this->failed('python_unavailable');
        }
        $input = json_encode($payload, JSON_THROW_ON_ERROR);
        if (strlen($input) > 8388608) {
            $this->failed('input_limit');
        }
        $process = new Process([
            $python, '-I', '-B', '-X', 'utf8',
            resource_path('satellite'.DIRECTORY_SEPARATOR.'copernicus-raster.py'),
        ], base_path(), [
            'PROJ_NETWORK' => 'OFF',
            'COPERNICUS_S3_ACCESS_KEY' => config('services.copernicus.s3_access_key'),
            'COPERNICUS_S3_SECRET_KEY' => config('services.copernicus.s3_secret_key'),
            'PYTHONWARNINGS' => 'default',
        ], $input, 90);
        $bytes = 0;
        try {
            $process->run(function (string $type, string $chunk) use (&$bytes): void {
                $bytes += strlen($chunk);
                if ($bytes > 2097152) {
                    throw new IntegrationException('A resposta do processamento orbital excedeu o limite permitido.');
                }
            });
        } catch (IntegrationException $error) {
            $process->stop(0);
            Log::error('Falha no processamento orbital nativo.', ['stage' => 'output_limit']);
            throw $error;
        } catch (ProcessException $error) {
            $this->failed('process', ['type' => class_basename($error)]);
        }
        if (! $process->isSuccessful()) {
            $this->failed('exit', ['exit_code' => $process->getExitCode()]);
        }
        try {
            $result = json_decode($process->getOutput(), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->failed('invalid_output');
        }
        if (! is_array($result) || ! str_starts_with(ltrim($process->getOutput()), '{')) {
            $this->failed('invalid_output');
        }

        return $result;
    }

    private function failed(string $stage, array $context = []): never
    {
        Log::error('Falha no processamento orbital nativo.', ['stage' => $stage, ...$context]);
        throw new IntegrationException('Não foi possível ler e processar as bandas reais do CDSE. Confira o acesso S3 e o ambiente geoespacial do servidor.');
    }
}
