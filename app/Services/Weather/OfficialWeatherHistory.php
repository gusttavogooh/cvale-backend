<?php

namespace App\Services\Weather;

use App\Exceptions\IntegrationException;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;

class OfficialWeatherHistory
{
    public const VERSION = 'official-weather-history/1';

    public function __construct(
        private WeatherAreas $areas,
        private OfficialWeatherHistoryArchive $archive,
        private OfficialWeatherHistoryData $data,
    ) {}

    public function saved(User $user, array $selection): array
    {
        $actor = $this->actor($user);
        $snapshot = $this->areas->snapshot($actor, $selection['areaId']);
        $saved = DB::table('official_weather_histories')->where('user_id', $actor->getKey())
            ->where('area_id', $selection['areaId'])->where('from_date', $selection['fromDate'])
            ->where('to_date', $selection['toDate'])->orderByDesc('retrieved_at')->orderByDesc('id')->first();
        $history = null;
        if ($saved !== null) {
            abort_unless(hash_equals($snapshot['hash'], $saved->area_hash), 409, 'A gleba mudou desde a aquisição salva. Consulte manualmente outra vez.');
            if (! hash_equals($saved->integrity_hash, hash('sha256', $saved->payload))) {
                throw new IntegrationException('O histórico salvo falhou na verificação de integridade. Nenhuma aquisição automática foi realizada.');
            }
            try {
                $history = json_decode($saved->payload, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new IntegrationException('O histórico salvo está ilegível. Nenhuma aquisição automática foi realizada.');
            }
            if (! is_array($history) || ($history['version'] ?? null) !== self::VERSION
                || ($history['viewerId'] ?? null) !== (string) $actor->getKey() || ($history['selection'] ?? null) !== $selection) {
                throw new IntegrationException('O histórico salvo é incompatível com a identidade e a seleção atuais.');
            }
        }
        $this->areas->revalidate($this->actor($user), $snapshot);

        return $this->envelope($actor, $selection, $history);
    }

    public function acquire(User $user, array $selection): array
    {
        $actor = $this->actor($user);
        $snapshot = $this->areas->one($actor, $selection['areaId']);
        $lock = Cache::lock('official-history:manual:'.hash('sha256', json_encode([
            (string) $actor->getKey(), $selection, $snapshot['hash'],
        ], JSON_THROW_ON_ERROR)), 100);
        if (! $lock->get()) {
            throw new IntegrationException('Uma aquisição manual deste histórico já está em andamento. Nenhuma consulta adicional foi enviada.', 409);
        }
        try {
            $acquired = $this->archive->acquire((int) substr($selection['fromDate'], 0, 4), $snapshot['area']);
            $parsed = $this->data->read($acquired, $snapshot['area'], $selection);
            $retrievedAt = now('UTC');
            $history = [
                'version' => self::VERSION, 'viewerId' => (string) $actor->getKey(), 'selection' => $selection,
                'id' => (string) Str::uuid(), 'retrievedAt' => $retrievedAt->format('Y-m-d\TH:i:s\Z'), ...$parsed,
            ];
            $payload = json_encode($history, JSON_THROW_ON_ERROR);
            DB::transaction(function () use ($user, $snapshot, $selection, $history, $payload, $retrievedAt): void {
                $actor = $this->actor($user);
                $this->areas->revalidate($actor, $snapshot);
                DB::table('official_weather_histories')->insert([
                    'id' => $history['id'], 'user_id' => $actor->getKey(), 'area_id' => $selection['areaId'],
                    'area_hash' => $snapshot['hash'], 'from_date' => $selection['fromDate'], 'to_date' => $selection['toDate'],
                    'retrieved_at' => $retrievedAt->format('Y-m-d H:i:s.u'),
                    'payload' => $payload, 'integrity_hash' => hash('sha256', $payload),
                ]);
            });
            $this->areas->revalidate($this->actor($user), $snapshot);

            return $this->envelope($actor, $selection, $history);
        } finally {
            $lock->release();
        }
    }

    private function actor(User $user): User
    {
        $actor = User::query()->find($user->getKey());
        abort_unless($actor instanceof User && $actor->isAccountReady()
            && in_array($actor->role, ['cvale_proagro', 'cvale_vale_do_piquiri', 'cvale_dexis'], true),
            403, 'Histórico de medições restrito ao acesso operacional autorizado.');

        return $actor;
    }

    private function envelope(User $actor, array $selection, ?array $history): array
    {
        return ['version' => self::VERSION, 'viewerId' => (string) $actor->getKey(), 'selection' => $selection, 'history' => $history];
    }
}
