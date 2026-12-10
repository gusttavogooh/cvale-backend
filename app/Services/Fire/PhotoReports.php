<?php

namespace App\Services\Fire;

use App\Exceptions\IntegrationException;
use App\Models\FirePhotoReport;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

class PhotoReports
{
    public const VERSION = 'fire-photo/1.0.0-laravel';

    public function listing(User $user, array $bounds): array
    {
        $query = FirePhotoReport::query()->with(['file', 'creator'])->whereHas('file')
            ->where('created_at', '>=', now()->subHours($this->ttl()))
            ->whereBetween('latitude', [(float) $bounds['south'], (float) $bounds['north']]);
        if ($user->role !== 'superadmin') {
            $query->where('user_id', $user->getKey());
        }
        $west = (float) $bounds['west'];
        $east = (float) $bounds['east'];
        $query->where(function (Builder $longitude) use ($west, $east): void {
            if ($west <= $east) {
                $longitude->whereBetween('longitude', [$west, $east]);
            } else {
                $longitude->where('longitude', '>=', $west)->orWhere('longitude', '<=', $east);
            }
        });
        $limit = (int) ($bounds['limit'] ?? 100);
        $rows = $query->orderByDesc('created_at')->orderByDesc('id')->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        if ($user->role === 'superadmin') {
            Log::info('fire-photo.audit-list', ['actor_id' => $user->getKey(), 'returned' => min($rows->count(), $limit)]);
        }

        return [
            'version' => self::VERSION,
            'reports' => $rows->take($limit)->map(fn (FirePhotoReport $row): array => $this->dto($row, $user))->values()->all(),
            'hasMore' => $hasMore, 'scope' => $user->role === 'superadmin' ? 'administrative_audit' : 'own',
            'markerTtlHours' => $this->ttl(), 'generatedAt' => now()->toISOString(),
        ];
    }

    private function ttl(): int
    {
        $ttl = filter_var(config('services.firms.marker_ttl_hours'), FILTER_VALIDATE_INT);
        if ($ttl === false || $ttl < 1 || $ttl > 168) {
            throw new IntegrationException('O prazo dos marcadores de fotos precisa estar entre 1 e 168 horas.');
        }

        return $ttl;
    }

    private function dto(FirePhotoReport $report, User $viewer): array
    {
        $report->loadMissing(['file', 'creator']);
        abort_unless($report->file !== null, 410, 'O arquivo desta captura não está mais disponível.');

        return [
            'version' => self::VERSION, 'id' => $report->getKey(), 'user_id' => (string) $report->user_id,
            'userName' => $report->creator?->name ?? 'Conta removida', 'latitude' => $report->latitude, 'longitude' => $report->longitude,
            'location' => ['source' => 'browser_reported', 'verified' => false, 'accuracyMeters' => $report->accuracy_meters],
            'photo_url' => URL::temporarySignedRoute('files.content', now()->addHour(), [
                'id' => $report->stored_file_id, 'viewer' => $viewer->getKey(),
            ], absolute: false),
            'fileId' => $report->stored_file_id, 'detections' => $report->detections, 'analysis' => $report->analysis,
            'created_at' => $report->created_at->toISOString(), 'updated_at' => $report->updated_at->toISOString(),
        ];
    }
}
