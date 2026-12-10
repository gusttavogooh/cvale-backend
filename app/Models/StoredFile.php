<?php

namespace App\Models;

use Database\Factories\StoredFileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['name', 'type', 'size', 'mime', 'storage_path', 'tags', 'folder', 'property_id', 'source', 'is_favorited'])]
class StoredFile extends Model
{
    public const PRIVATE_FIRE_PHOTO_SOURCE = 'fire-photo';

    /** @use HasFactory<StoredFileFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'size' => 'integer',
            'is_favorited' => 'boolean',
            'user_id' => 'integer',
            'owner_id' => 'integer',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function recipients(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'stored_file_shares', 'file_id', 'user_id')
            ->withPivot('permission')->withTimestamps();
    }

    public function viewers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'stored_file_views', 'file_id', 'user_id')
            ->withPivot('viewed_at');
    }

    public function scopeAccessibleTo(Builder $query, User $user, bool $editing = false): Builder
    {
        if ($user->role === 'superadmin') {
            return $query;
        }

        $query->where(function (Builder $privacy) use ($user): void {
            $privacy->where('source', '!=', self::PRIVATE_FIRE_PHOTO_SOURCE)
                ->orWhereNull('source')->orWhere('user_id', $user->getKey());
        });
        $folderIds = self::accessibleFolderIds($user, $editing);

        return $query->where(function (Builder $allowed) use ($user, $editing, $folderIds): void {
            $allowed->where('user_id', $user->getKey());
            if ($user->owner_id === null) {
                $allowed->orWhere('owner_id', $user->getKey());
            }
            $allowed->orWhereHas('recipients', function (Builder $recipients) use ($user, $editing): void {
                $recipients->where('users.id', $user->getKey());
                if ($editing) {
                    $recipients->where('stored_file_shares.permission', 'edit');
                }
            });
            if ($folderIds !== []) {
                $allowed->orWhereIn('folder', $folderIds);
            }
        });
    }

    private static function accessibleFolderIds(User $user, bool $editing): array
    {
        $frontier = self::query()->where('type', 'folder')
            ->where(function (Builder $allowed) use ($user, $editing): void {
                $allowed->where('user_id', $user->getKey());
                if ($user->owner_id === null) {
                    $allowed->orWhere('owner_id', $user->getKey());
                }
                $allowed->orWhereHas('recipients', function (Builder $recipients) use ($user, $editing): void {
                    $recipients->where('users.id', $user->getKey());
                    if ($editing) {
                        $recipients->where('stored_file_shares.permission', 'edit');
                    }
                });
            })->pluck('id')->all();

        $seen = array_fill_keys($frontier, true);
        while ($frontier !== []) {
            $next = [];
            foreach (array_chunk($frontier, 200) as $parents) {
                $children = self::query()->where('type', 'folder')->whereIn('folder', $parents)->pluck('id');
                foreach ($children as $id) {
                    if (! isset($seen[$id])) {
                        $seen[$id] = true;
                        $next[] = $id;
                    }
                }
            }
            $frontier = $next;
        }

        return array_keys($seen);
    }
}
