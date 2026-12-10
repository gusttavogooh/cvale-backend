<?php

namespace App\Services\ZarcRisks;

use Closure;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class ZarcRiskFiles
{
    private string $root;

    public function __construct(?string $root = null)
    {
        $this->root = $root ?? storage_path('app'.DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'zarc-risks');
    }

    public function object(string $name): string
    {
        if (! preg_match('/\A[a-f0-9]{64}\.(?:csv|pdf|json)\z/', $name)) {
            throw new \LogicException('Invalid ZARC object name.');
        }

        return $this->directory('objects').DIRECTORY_SEPARATOR.$name;
    }

    public function pending(): string
    {
        return $this->directory('pending').DIRECTORY_SEPARATOR.Str::uuid().'.part';
    }

    public function assertCapacity(int $csvBytes): void
    {
        $free = disk_free_space($this->directory('objects'));
        if ($free === false || $free < $csvBytes * 16 + 1_073_741_824) {
            throw new ZarcRiskException('ZARC_DISK_BUDGET', 'Espaço livre insuficiente para o CSV, staging e margem conservadora de índices; nenhuma versão publicada foi removida.');
        }
    }

    public function withLock(string $name, Closure $work): mixed
    {
        if (! preg_match('/\A(?:acquire|import)-[0-9]{4}\z/', $name)) {
            throw new \LogicException('Invalid ZARC lock name.');
        }
        $lock = fopen($this->directory('locks').DIRECTORY_SEPARATOR.$name.'.lock', 'c+b');
        if ($lock === false) {
            throw new ZarcRiskException('ZARC_STORAGE_UNAVAILABLE', 'Não foi possível abrir o bloqueio privado da importação.');
        }
        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                throw new ZarcRiskException('ZARC_IMPORT_BUSY', 'Já existe uma aquisição ou importação desta safra neste servidor.');
            }

            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function retain(string $pending, string $hash, string $extension): string
    {
        $destination = $this->object($hash.'.'.$extension);
        if (is_file($destination)) {
            if (! hash_equals($hash, (string) hash_file('sha256', $destination))) {
                throw new ZarcRiskException('ZARC_OBJECT_CORRUPTED', 'Um objeto privado existente falhou na verificação de integridade.');
            }
            unlink($pending);
        } elseif (! rename($pending, $destination)) {
            throw new ZarcRiskException('ZARC_STORAGE_UNAVAILABLE', 'Não foi possível preservar o objeto privado verificado.');
        }

        return $destination;
    }

    public function saveManifest(array $manifest): void
    {
        $destination = $this->object($manifest['snapshotId'].'.json');
        if (! is_file($destination)) {
            $pending = $this->pending();
            try {
                $json = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                if (file_put_contents($pending, $json, LOCK_EX) !== strlen($json) || ! rename($pending, $destination)) {
                    throw new ZarcRiskException('ZARC_STORAGE_UNAVAILABLE', 'Não foi possível preservar a proveniência do snapshot.');
                }
            } finally {
                if (is_file($pending)) {
                    unlink($pending);
                }
            }
        }
        $receiptPath = $this->receipt($manifest['resourceId'], $manifest['resourceRevisionId'], $manifest['csvBytes']);
        if (is_file($receiptPath)) {
            if (file_get_contents($receiptPath) !== $manifest['snapshotId']) {
                throw new ZarcRiskException('ZARC_SOURCE_IMMUTABILITY', 'A revisão pública já possui outro objeto adquirido. Nenhuma proveniência foi sobrescrita.');
            }
        } else {
            $receipt = fopen($receiptPath, 'x+b');
            if ($receipt === false) {
                throw new ZarcRiskException('ZARC_STORAGE_UNAVAILABLE', 'Não foi possível preservar o recibo privado da aquisição.');
            }
            try {
                if (fwrite($receipt, $manifest['snapshotId']) !== 64) {
                    throw new ZarcRiskException('ZARC_STORAGE_UNAVAILABLE', 'O recibo privado não foi gravado integralmente.');
                }
            } finally {
                fclose($receipt);
            }
        }
    }

    public function acquired(string $resource, string $revision, int $bytes): ?array
    {
        $path = $this->receipt($resource, $revision, $bytes);
        if (! is_file($path)) {
            return null;
        }
        if (filesize($path) !== 64) {
            throw new ZarcRiskException('ZARC_MANIFEST_INVALID', 'O recibo privado de aquisição está incompleto.');
        }

        return $this->readManifest((string) file_get_contents($path));
    }

    public function readManifest(string $id): array
    {
        if (! ZarcRiskContract::validHash($id)) {
            throw new ZarcRiskException('ZARC_MANIFEST_INVALID', 'Identificador de snapshot inválido.');
        }
        $path = $this->object($id.'.json');
        if (! is_file($path) || filesize($path) > 65_536) {
            throw new ZarcRiskException('ZARC_MANIFEST_INVALID', 'Manifesto privado ausente ou fora do limite.');
        }
        try {
            $manifest = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ZarcRiskException('ZARC_MANIFEST_INVALID', 'O manifesto privado não é um documento válido.');
        }
        if (! is_array($manifest) || ($manifest['snapshotId'] ?? null) !== $id) {
            throw new ZarcRiskException('ZARC_MANIFEST_INVALID', 'O manifesto não corresponde ao snapshot solicitado.');
        }

        return $manifest;
    }

    private function directory(string $name): string
    {
        $path = $this->root.DIRECTORY_SEPARATOR.$name;
        if (! is_dir($path)) {
            File::makeDirectory($path, 0700, true, true);
        }

        return $path;
    }

    private function receipt(string $resource, string $revision, int $bytes): string
    {
        $key = hash('sha256', implode("\n", [ZarcRiskContract::VERSION, $resource, $revision, (string) $bytes]));

        return $this->directory('receipts').DIRECTORY_SEPARATOR.$key.'.ref';
    }
}
