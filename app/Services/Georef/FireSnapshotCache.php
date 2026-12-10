<?php

namespace App\Services\Georef;

use App\Exceptions\IntegrationException;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use PDO;
use PDOException;

class FireSnapshotCache
{
    private const LEASE_SECONDS = 900;

    /** @return array{PDO, string} */
    public function temporary(): array
    {
        $path = tempnam(sys_get_temp_dir(), 'cvale-fire-');
        if ($path === false) {
            throw new IntegrationException('Não foi possível preparar o armazenamento de focos.');
        }
        try {
            $database = $this->connection($path, false);
            $database->exec('PRAGMA journal_mode = MEMORY; PRAGMA synchronous = OFF; PRAGMA temp_store = FILE; PRAGMA cache_size = -16384');

            return [$database, $path];
        } catch (IntegrationException|PDOException $error) {
            $this->discard($path);
            throw $error;
        }
    }

    public function open(string $key): PDO
    {
        return $this->connection($this->path($key), true);
    }

    public function path(string $key): string
    {
        if (! preg_match('/\A[a-f0-9]{64}\z/', $key)) {
            throw new IntegrationException('O índice do armazenamento de focos está inconsistente.');
        }

        return storage_path('framework/cache/georef-fire/'.$key.'.sqlite');
    }

    public function publish(string $temporary, string $key): void
    {
        $this->locked('georef-fire:file:'.$key, function () use ($temporary, $key): void {
            $path = $this->path($key);
            File::ensureDirectoryExists(dirname($path), 0750);
            if (! is_file($path)) {
                $stage = tempnam(dirname($path), '.pending-');
                if ($stage === false) {
                    throw new IntegrationException('Não foi possível publicar o armazenamento de focos.');
                }
                try {
                    if (! File::copy($temporary, $stage) || File::size($stage) !== File::size($temporary)
                        || ! File::move($stage, $path)) {
                        throw new IntegrationException('Não foi possível publicar o armazenamento completo de focos.');
                    }
                } finally {
                    $this->discard($stage);
                }
            }
            $this->renewFile($path);
        });
    }

    public function get(string $scope, string $version): ?array
    {
        return $this->locked($scope.':index-lock', function () use ($scope, $version): ?array {
            $key = $scope.':snapshot:'.$version;
            $entry = Cache::get($key);
            if ($entry === null) {
                return null;
            }
            if (! is_array($entry) || ($entry['version'] ?? null) !== $version
                || ! is_string($entry['storageKey'] ?? null)) {
                throw new IntegrationException('O cache do armazenamento de focos está inconsistente.');
            }
            $available = $this->locked('georef-fire:file:'.$entry['storageKey'], function () use ($entry): bool {
                $path = $this->path($entry['storageKey']);
                if (! is_file($path)) {
                    return false;
                }
                $this->renewFile($path);

                return true;
            });
            if (! $available) {
                Cache::forget($key);
                Log::warning('Um arquivo de cache de focos não está mais disponível.');

                return null;
            }
            Cache::put($key, $entry, self::LEASE_SECONDS);

            return $entry;
        });
    }

    public function latest(string $scope): ?array
    {
        $versions = Cache::get($scope.':versions', []);
        if (! is_array($versions)) {
            throw new IntegrationException('O índice de snapshots está inconsistente.');
        }
        foreach (array_reverse(array_keys($versions)) as $version) {
            if (! is_string($version) || ! preg_match('/\A[a-f0-9]{64}\z/', $version)) {
                throw new IntegrationException('O índice de snapshots está inconsistente.');
            }
            $entry = $this->get($scope, $version);
            if ($entry !== null) {
                return $entry;
            }
        }

        return null;
    }

    public function remember(string $scope, string $version, array $entry): void
    {
        $this->locked($scope.':index-lock', function () use ($scope, $version, $entry): void {
            $versions = Cache::get($scope.':versions', []);
            if (! is_array($versions)) {
                throw new IntegrationException('O índice de snapshots está inconsistente.');
            }
            Cache::put($scope.':snapshot:'.$version, [...$entry, 'version' => $version], self::LEASE_SECONDS);
            $versions[$version] = true;
            foreach ($versions as $item => $retained) {
                if (! is_string($item) || ! preg_match('/\A[a-f0-9]{64}\z/', $item) || $retained !== true) {
                    throw new IntegrationException('O índice de snapshots está inconsistente.');
                }
                if (! Cache::has($scope.':snapshot:'.$item)) {
                    Cache::forget($scope.':snapshot:'.$item);
                    unset($versions[$item]);
                }
            }
            Cache::forever($scope.':versions', $versions);
        });
        $this->pruneFiles();
    }

    public function promote(string $scope, string $version): void
    {
        $this->locked($scope.':index-lock', function () use ($scope, $version): void {
            $key = $scope.':snapshot:'.$version;
            $entry = Cache::get($key);
            if (! is_array($entry) || ($entry['version'] ?? null) !== $version) {
                throw new IntegrationException('Não foi possível promover o snapshot atual de focos.');
            }
            $previous = Cache::get($scope.':current');
            if (is_string($previous) && $previous !== $version) {
                $previousEntry = Cache::get($scope.':snapshot:'.$previous);
                if (is_array($previousEntry)) {
                    Cache::put($scope.':snapshot:'.$previous, $previousEntry, self::LEASE_SECONDS);
                }
            }
            Cache::forever($key, $entry);
            Cache::forever($scope.':current', $version);
        });
    }

    public function discard(string $path): void
    {
        if (is_file($path) && ! File::delete($path)) {
            Log::warning('Não foi possível limpar um arquivo temporário do cache de focos.');
        }
    }

    private function connection(string $path, bool $readonly): PDO
    {
        if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new IntegrationException('O armazenamento de focos requer a extensão PHP PDO SQLite.');
        }
        try {
            return new PDO('sqlite:'.$path, options: [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 5,
                PDO::SQLITE_ATTR_OPEN_FLAGS => $readonly ? PDO::SQLITE_OPEN_READONLY : PDO::SQLITE_OPEN_READWRITE,
            ]);
        } catch (PDOException) {
            Log::error('Falha ao abrir o armazenamento SQLite de focos.');
            throw new IntegrationException('O armazenamento de focos está indisponível. Verifique o espaço e as permissões do cache.');
        }
    }

    private function renewFile(string $path): void
    {
        if (! touch($path, now('UTC')->timestamp)) {
            throw new IntegrationException('Não foi possível manter o snapshot de focos disponível para paginação.');
        }
    }

    private function pruneFiles(): void
    {
        $lock = Cache::lock('georef-fire:cleanup', 60);
        if (! $lock->get()) {
            return;
        }
        try {
            $directory = storage_path('framework/cache/georef-fire');
            if (! is_dir($directory)) {
                return;
            }
            foreach (File::files($directory) as $file) {
                if (! preg_match('/\A([a-f0-9]{64})\.sqlite\z/', $file->getFilename(), $match)) {
                    continue;
                }
                $fileLock = Cache::lock('georef-fire:file:'.$match[1], 30);
                if (! $fileLock->get()) {
                    continue;
                }
                try {
                    $path = $file->getPathname();
                    clearstatcache(true, $path);
                    if (is_file($path) && filemtime($path) <= now('UTC')->timestamp - self::LEASE_SECONDS) {
                        $this->discard($path);
                    }
                } finally {
                    $fileLock->release();
                }
            }
        } finally {
            $lock->release();
        }
    }

    private function locked(string $key, Closure $callback): mixed
    {
        try {
            return Cache::lock($key, 30)->block(5, $callback);
        } catch (LockTimeoutException) {
            throw new IntegrationException('O armazenamento de focos está em atualização. Aguarde e tente novamente.', retryAfterSeconds: 5);
        }
    }
}
