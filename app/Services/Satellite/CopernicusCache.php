<?php

namespace App\Services\Satellite;

use App\Exceptions\IntegrationException;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;

class CopernicusCache
{
    private const TABLE = 'copernicus_insights_cache_entries';

    private const MAX_ENTRY = 2097152;

    private const USER_BYTES = 33554432;

    private const GLOBAL_BYTES = 134217728;

    public function get(string $key, int $userId, string $kind): ?array
    {
        $row = DB::table(self::TABLE)->where('key', $key)->where('user_id', $userId)->where('kind', $kind)
            ->where('expires_at', '>', now('UTC'))->first();

        return $row === null ? null : $this->read($row);
    }

    public function receipt(string $id, int $userId): ?array
    {
        $row = DB::table(self::TABLE)->where('receipt_id', $id)->where('user_id', $userId)->where('kind', 'catalog')
            ->where('expires_at', '>', now('UTC'))->first();

        return $row === null ? null : $this->read($row);
    }

    private function read(object $row): array
    {
        if (! is_string($row->payload) || strlen($row->payload) > self::MAX_ENTRY || strlen($row->payload) !== (int) $row->size_bytes
            || ! hash_equals($row->payload_hash, hash('sha256', $row->payload))
            || ($row->kind === 'catalog' && ! Str::isUuid($row->receipt_id))) {
            $this->corrupt($row);
        }
        try {
            $data = json_decode($row->payload, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->corrupt($row);
        }
        if (! is_array($data) || array_is_list($data)) {
            $this->corrupt($row);
        }
        DB::table(self::TABLE)->where('key', $row->key)->update(['last_used_at' => now('UTC')]);

        return [
            'key' => $row->key, 'contextHash' => $row->context_hash, 'receiptId' => $row->receipt_id, 'data' => $data,
            'expiresAt' => CarbonImmutable::parse($row->expires_at, 'UTC')->toISOString(),
        ];
    }

    private function corrupt(object $row): never
    {
        DB::table(self::TABLE)->where('key', $row->key)->where('user_id', $row->user_id)->delete();
        throw new IntegrationException('O cache orbital inconsistente foi descartado. Refaça a consulta explicitamente.');
    }

    public function put(
        string $key, int $userId, string $kind, string $contextHash, array $data, callable $validate,
        ?string $receiptId = null, array $pinnedKeys = [],
    ): array {
        $payload = json_encode($data, JSON_THROW_ON_ERROR);
        $size = strlen($payload);
        if ($size > self::MAX_ENTRY) {
            throw new IntegrationException('O resultado orbital excedeu o limite de armazenamento.');
        }
        $lock = Cache::lock('copernicus:cache-write', 15);
        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            throw new IntegrationException('O cache orbital está ocupado. Tente novamente.', retryAfterSeconds: 5);
        }
        try {
            return DB::transaction(function () use ($key, $userId, $kind, $contextHash, $payload, $size, $validate, $receiptId, $pinnedKeys, $data): array {
                $validate();
                $existing = DB::table(self::TABLE)->where('key', $key)->first(['user_id', 'context_hash']);
                if ($existing !== null && ((int) $existing->user_id !== $userId || ! hash_equals($existing->context_hash, $contextHash))) {
                    throw new IntegrationException('O identificador do cache orbital está inconsistente.');
                }
                DB::table(self::TABLE)->where('expires_at', '<=', now('UTC'))->delete();
                DB::table(self::TABLE)->where('key', $key)->where('user_id', $userId)->delete();
                $this->makeRoom($userId, $size, self::USER_BYTES, $pinnedKeys);
                $this->makeRoom(null, $size, self::GLOBAL_BYTES, $pinnedKeys);
                $now = now('UTC');
                $expires = $now->copy()->addHours(6);
                DB::table(self::TABLE)->insert([
                    'key' => $key, 'user_id' => $userId, 'kind' => $kind, 'context_hash' => $contextHash,
                    'receipt_id' => $receiptId, 'payload' => $payload, 'payload_hash' => hash('sha256', $payload),
                    'size_bytes' => $size, 'expires_at' => $expires, 'last_used_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);

                return ['key' => $key, 'contextHash' => $contextHash, 'receiptId' => $receiptId, 'data' => $data, 'expiresAt' => $expires->toISOString()];
            });
        } finally {
            $lock->release();
        }
    }

    private function makeRoom(?int $userId, int $size, int $maximum, array $pinnedKeys): void
    {
        $scope = DB::table(self::TABLE)->when($userId !== null, fn ($query) => $query->where('user_id', $userId));
        $usage = (clone $scope)->selectRaw('COUNT(*) AS total, COALESCE(SUM(size_bytes), 0) AS bytes')->first();
        $count = (int) $usage->total;
        $bytes = (int) $usage->bytes;
        while ($bytes + $size > $maximum || ($userId === null && $count >= 2048)) {
            $oldest = (clone $scope)->when($pinnedKeys !== [], fn ($query) => $query->whereNotIn('key', $pinnedKeys))
                ->orderBy('last_used_at')->orderBy('key')->first(['key', 'size_bytes']);
            if ($oldest === null) {
                throw new IntegrationException('Não há espaço no cache orbital para esta consulta.');
            }
            DB::table(self::TABLE)->where('key', $oldest->key)->delete();
            $bytes -= (int) $oldest->size_bytes;
            $count--;
        }
    }
}
