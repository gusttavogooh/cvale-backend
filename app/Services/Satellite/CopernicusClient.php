<?php

namespace App\Services\Satellite;

use App\Exceptions\IntegrationException;
use App\Services\ProviderHttp;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use JsonException;

class CopernicusClient
{
    public const CATALOG = 'https://stac.dataspace.copernicus.eu/v1/search';

    public function __construct(private ProviderHttp $http, private CopernicusRaster $raster) {}

    public function configuration(): array
    {
        $enabled = config('services.copernicus.enabled') === true;
        $configured = $this->configured();

        return [
            'enabled' => $enabled, 'configured' => $configured, 'canQuery' => $enabled && $configured,
            'availability' => 'not_checked', 'mode' => 'native_stac_s3', 'provider' => 'copernicus-data-space',
            'unavailableProducts' => config('services.copernicus.landsat_enabled') === true ? [] : ['Landsat89L1'],
            'message' => ! $enabled
                ? 'O processamento orbital está desabilitado no servidor. Nenhuma consulta ao Copernicus foi realizada.'
                : ($configured
                    ? 'Leitura nativa habilitada. O catálogo STAC é público; bandas originais são lidas pelo S3 oficial e processadas no servidor. A disponibilidade remota é verificada a cada aquisição.'
                    : 'Revise as credenciais S3, o Python geoespacial, as cotas e o suporte PNG/GD; mantenha APP_DEBUG=false.'),
            'commercialProcessing' => false, 'externalProcessing' => false, 'sceneExclusive' => true, 'rendering' => 'selected-product',
            'note' => 'O recorte usa exclusivamente as bandas do produto STAC selecionado. Índices não confirmam dano, água absoluta ou produtividade; ampliar o mapa não aumenta a resolução nativa.',
        ];
    }

    /** @return array<string, bool> Local checks only; does not contact the data provider. */
    public function configurationChecks(): array
    {
        $id = config('services.copernicus.s3_access_key');
        $secret = config('services.copernicus.s3_secret_key');
        $python = config('services.geospatial.python');

        return [
            'debugDisabled' => config('app.debug') === false,
            's3AccessKeyPresent' => is_string($id) && trim($id) !== '',
            's3SecretKeyPresent' => is_string($secret) && trim($secret) !== '',
            's3AccessKeyFormatAcceptedByGate' => is_string($id) && preg_match('/\A[A-Za-z0-9._:-]{3,256}\z/', $id) === 1,
            's3SecretKeyFormatAcceptedByGate' => is_string($secret) && preg_match('/\A[\x21-\x7e]{8,2048}\z/', $secret) === 1
                && ! preg_match('/\A<.*>\z/', $secret),
            'perMinuteValid' => $this->validLimit(config('services.copernicus.per_minute'), 600),
            'perDayValid' => $this->validLimit(config('services.copernicus.per_day'), 10000),
            'pngAvailable' => extension_loaded('gd') && function_exists('imagepng'),
            'rasterEngineReadable' => is_readable(resource_path('satellite'.DIRECTORY_SEPARATOR.'copernicus-raster.py')),
            'pythonAvailable' => is_string($python) && is_file($python) && is_executable($python),
        ];
    }

    private function configured(): bool
    {
        return ! in_array(false, $this->configurationChecks(), true);
    }

    private function validLimit(mixed $value, int $maximum): bool
    {
        return (is_int($value) || (is_string($value) && ctype_digit($value)))
            && (int) $value >= 1 && (int) $value <= $maximum;
    }

    public function assertEnabled(): void
    {
        if (config('services.copernicus.enabled') !== true) {
            throw new IntegrationException('O processamento orbital está desabilitado no backend.');
        }
        if (! $this->configured()) {
            throw new IntegrationException('Revise o acesso S3, o Python geoespacial, as cotas e o suporte PNG/GD; mantenha APP_DEBUG=false.');
        }
    }

    private function scope(): string
    {
        $this->assertEnabled();

        return 'copernicus:provider:'.hash_hmac('sha256',
            config('services.copernicus.s3_access_key')."\0".config('services.copernicus.s3_secret_key'), config('app.key'));
    }

    public function fingerprint(): string
    {
        return hash('sha256', $this->scope().':native-raster-v1:'.config('services.geospatial.python').':'.config('services.copernicus.per_minute').':'.config('services.copernicus.per_day').':'.json_encode(config('services.copernicus.landsat_enabled')));
    }

    public function catalog(array $body): array
    {
        $body['fields'] = ['exclude' => ['assets', 'geometry', 'bbox', 'links', 'properties._private', 'properties.auth:schemes', 'properties.storage:schemes']];

        return $this->json($this->operation(fn () => $this->send($body)));
    }

    public function statistics(array $body): array
    {
        return $this->operation(fn () => $this->raster->run([...$body, 'version' => 1, 'operation' => 'statistics']));
    }

    public function render(array $body): string
    {
        $response = $this->operation(fn () => $this->raster->run([...$body, 'version' => 1, 'operation' => 'render']));
        $png = isset($response['png']) && is_string($response['png']) ? base64_decode($response['png'], true) : false;
        if (! is_string($png) || strlen($png) > 1048576 || ! str_starts_with($png, "\x89PNG\r\n\x1a\n")) {
            throw new IntegrationException('O processamento nativo não retornou uma imagem PNG válida.');
        }

        return $png;
    }

    private function operation(callable $run): array
    {
        $scope = $this->scope();
        $slot = null;
        $waitMilliseconds = config('services.copernicus.slot_wait_milliseconds');
        if (! is_int($waitMilliseconds) || $waitMilliseconds < 0 || $waitMilliseconds > 60000) {
            throw new IntegrationException('Revise o tempo de espera da fila orbital na configuração do backend.');
        }
        $deadline = microtime(true) + ($waitMilliseconds / 1000);
        do {
            for ($index = 0; $index < 2; $index++) {
                $candidate = Cache::lock($scope.':slot:'.$index, 110);
                if ($candidate->get()) {
                    $slot = $candidate;
                    break 2;
                }
            }
            if ($waitMilliseconds > 0 && microtime(true) < $deadline) {
                usleep(100000);
            }
        } while (microtime(true) < $deadline);
        if ($slot === null) {
            throw new IntegrationException('Há processamentos orbitais em andamento. Tente novamente.', retryAfterSeconds: 5);
        }
        try {
            $this->quota($scope);

            return $run();
        } finally {
            $slot->release();
        }
    }

    private function send(array $body): array
    {
        $response = $this->http->post(self::CATALOG, $body, ['Accept' => 'application/geo+json'], 2097152, 20);
        if ($response['status'] === 429) {
            $value = $response['retryAfter'];
            $retry = is_string($value) && ctype_digit($value) ? max(1, min(86400, (int) $value)) : 60;
            $this->pause($this->scope(), $retry);
            throw new IntegrationException('A fonte orbital limitou as consultas. Aguarde antes de tentar novamente.', 429, $retry);
        }
        if ($response['status'] !== 200) {
            Log::warning('Consulta orbital recusada.', ['status' => $response['status'], 'stage' => 'stac']);
            throw new IntegrationException('O catálogo STAC do Copernicus recusou a consulta. Verifique a disponibilidade e as cotas.');
        }

        return $response;
    }

    private function quota(string $scope): void
    {
        $lock = Cache::lock($scope.':quota-lock', 5);
        try {
            $lock->block(3);
        } catch (LockTimeoutException) {
            throw new IntegrationException('A cota orbital está sendo atualizada.', retryAfterSeconds: 5);
        }
        try {
            $pause = Cache::get($scope.':pause');
            if ($pause !== null && ! is_int($pause)) {
                throw new IntegrationException('O controle de consultas orbitais está inconsistente.');
            }
            if (is_int($pause) && $pause > now('UTC')->timestamp) {
                throw new IntegrationException('As consultas orbitais estão temporariamente pausadas.', 429, $pause - now('UTC')->timestamp);
            }
            foreach ([['minute', (int) config('services.copernicus.per_minute')], ['day', (int) config('services.copernicus.per_day')]] as [$period, $maximum]) {
                if (RateLimiter::tooManyAttempts($scope.':'.$period, $maximum)) {
                    throw new IntegrationException('O limite local de consultas orbitais foi atingido.', 429, max(1, RateLimiter::availableIn($scope.':'.$period)));
                }
            }
            RateLimiter::hit($scope.':minute', 60);
            RateLimiter::hit($scope.':day', 86400);
        } finally {
            $lock->release();
        }
    }

    private function pause(string $scope, int $seconds): void
    {
        $lock = Cache::lock($scope.':quota-lock', 5);
        try {
            $lock->block(3);
        } catch (LockTimeoutException) {
            throw new IntegrationException('Não foi possível registrar a pausa das consultas orbitais.');
        }
        try {
            $previous = Cache::get($scope.':pause');
            if ($previous !== null && ! is_int($previous)) {
                throw new IntegrationException('O controle de pausa orbital está inconsistente.');
            }
            $until = max($previous ?? 0, now('UTC')->timestamp + $seconds);
            Cache::put($scope.':pause', $until, max(1, $until - now('UTC')->timestamp));
        } finally {
            $lock->release();
        }
    }

    private function json(array $response): array
    {
        try {
            $data = json_decode($response['body'], true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new IntegrationException('A fonte orbital retornou JSON inválido.');
        }
        if (! is_array($data) || ! str_starts_with(ltrim($response['body']), '{')) {
            throw new IntegrationException('A fonte orbital retornou um formato inesperado.');
        }

        return $data;
    }

    public function assertPublic(array $data): void
    {
        $encoded = json_encode($data, JSON_THROW_ON_ERROR);
        foreach (['s3_access_key', 's3_secret_key'] as $name) {
            $value = config('services.copernicus.'.$name);
            if (is_string($value) && $value !== '' && str_contains($encoded, $value)) {
                throw new IntegrationException('A fonte orbital retornou dados públicos inconsistentes.');
            }
        }
    }
}
