<?php

namespace App\Http\Controllers;

use App\Models\StoredFile;
use App\Models\User;
use App\Services\StoredFileStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class FileManagerController extends Controller
{
    private const MAX_UPLOAD_KB = 50 * 1024;

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);

        return match ($request->query('action', 'list')) {
            'list' => $this->list($request, $user),
            'usage' => $this->usage($user),
            'folders' => $this->folders($user),
            'unseen-count' => $this->unseenCount($user),
            'workspace-users' => $this->workspaceUsers($request, $user),
            'folder-info' => $this->folderInfo($request, $user),
            'file-info' => $this->fileInfo($request, $user),
            'download' => $this->download($request, $user),
            default => response()->json(['message' => 'Ação de arquivos inválida.'], 400),
        };
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->user($request);

        return match ($request->input('action')) {
            'create-folder' => $this->createFolder($request, $user),
            'upload' => $this->upload($request, $user),
            'mark-viewed' => $this->markViewed($request, $user),
            'share' => $this->share($request, $user),
            default => response()->json(['message' => 'Ação de arquivos inválida.'], 400),
        };
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'uuid'],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'folder' => ['sometimes', 'nullable', 'uuid'],
            'tags' => ['sometimes', 'array', 'max:20'],
            'tags.*' => ['required', 'string', 'max:50'],
            'is_favorited' => ['sometimes', 'boolean'],
            'property_id' => ['prohibited'],
        ]);
        $user = $this->user($request);
        $file = StoredFile::query()->accessibleTo($user, true)->findOrFail($data['id']);
        if ($file->source === StoredFile::PRIVATE_FIRE_PHOTO_SOURCE && ! empty($data['folder'])) {
            throw ValidationException::withMessages(['folder' => 'Fotos de campo permanecem na raiz privada, fora de pastas compartilháveis.']);
        }
        $attributes = collect($data)->only(['name', 'folder', 'tags', 'is_favorited'])->all();
        if (array_key_exists('name', $attributes)) {
            $attributes['name'] = $this->validName($attributes['name']);
        }

        DB::transaction(function () use ($user, $file, $attributes): void {
            if (array_key_exists('folder', $attributes)) {
                if ($file->owner_id !== null) {
                    User::query()->whereKey($file->owner_id)->lockForUpdate()->first();
                }
                $destination = $this->destination($user, $attributes['folder']);
                if ($destination && $destination->owner_id !== $file->owner_id) {
                    throw ValidationException::withMessages(['folder' => 'A pasta pertence a outro espaço de trabalho.']);
                }
                if ($file->type === 'folder') {
                    $this->ensureNoFolderCycle($file, $destination);
                }
            }
            $file->fill($attributes)->save();
        });

        return response()->json(['status' => 'ok']);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'uuid'], 'hard' => ['sometimes', 'boolean']]);
        $user = $this->user($request);
        $hard = (bool) ($data['hard'] ?? false);
        $query = StoredFile::query();
        if ($hard) {
            $query->withTrashed();
        }
        $file = $query->accessibleTo($user)->findOrFail($data['id']);
        abort_unless($this->canManage($user, $file), 403, 'Você não pode excluir este arquivo.');

        if ($file->type === 'folder') {
            $children = StoredFile::query()->where('folder', $file->getKey());
            if ($hard) {
                $children->withTrashed();
            }
            if ($children->exists()) {
                return response()->json(['message' => 'Esvazie a pasta antes de excluí-la.'], 409);
            }
        }

        if ($hard) {
            if ($file->storage_path && Storage::disk('local')->exists($file->storage_path)
                && ! Storage::disk('local')->delete($file->storage_path)) {
                throw new RuntimeException('Não foi possível remover o arquivo do armazenamento.');
            }
            $file->forceDelete();
        } else {
            $file->delete();
        }

        return response()->json(['status' => 'ok']);
    }

    private function list(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'folderId' => ['sometimes', 'nullable', 'string', 'max:36'],
            'folder' => ['sometimes', 'nullable', 'uuid'],
            'type' => ['sometimes', 'string', 'max:32'],
            'q' => ['sometimes', 'string', 'max:255'],
            'favorite' => ['sometimes', Rule::in(['1', 'true', '0', 'false'])],
            'ownerId' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'offset' => ['sometimes', 'integer', 'min:0'],
        ]);
        $query = StoredFile::query()->accessibleTo($user)->with(['creator', 'recipients']);
        if (array_key_exists('folderId', $data)) {
            $folderId = $data['folderId'];
            if ($folderId === null || in_array($folderId, ['', 'root', 'null'], true)) {
                $query->where(function (Builder $root) use ($user): void {
                    $root->whereNull('folder');
                    if ($user->role !== 'superadmin') {
                        $visibleFolders = StoredFile::query()->accessibleTo($user)
                            ->where('type', 'folder')->select('id');
                        $root->orWhere(function (Builder $shared) use ($user, $visibleFolders): void {
                            $shared->whereNotNull('folder')->whereNotIn('folder', $visibleFolders)
                                ->whereHas('recipients', fn (Builder $recipients) => $recipients->where('users.id', $user->getKey()));
                        });
                    }
                });
            } else {
                $query->where('folder', $this->accessibleFolder($user, $folderId)->getKey());
            }
        } elseif (! empty($data['folder'])) {
            $query->where('folder', $this->accessibleFolder($user, $data['folder'])->getKey());
        }
        if (! empty($data['type'])) {
            $query->where('type', $data['type']);
        }
        if (! empty($data['q'])) {
            $query->where('name', 'like', '%'.$data['q'].'%');
        }
        if (in_array($data['favorite'] ?? '', ['1', 'true'], true)) {
            $query->where('is_favorited', true);
        }
        if ($user->role === 'superadmin' && ! empty($data['ownerId'])) {
            $query->where('owner_id', $data['ownerId']);
        }
        $files = $query->orderByDesc('updated_at')->orderByDesc('id')
            ->limit((int) ($data['limit'] ?? 100))->offset((int) ($data['offset'] ?? 0))->get();
        $folderTotals = $this->folderTotals($files->where('type', 'folder')->modelKeys());

        return response()->json([
            'status' => 'ok',
            'files' => $files->map(fn (StoredFile $file): array => $this->fileData(
                $file, $user, $folderTotals[$file->getKey()] ?? null,
            )),
            'scope' => $user->role === 'superadmin' ? 'all' : ($user->owner_id === null ? 'owner' : 'self'),
        ]);
    }

    private function folderTotals(array $folderIds): array
    {
        $totals = [];
        foreach (array_chunk($folderIds, 500) as $ids) {
            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            $rows = DB::select(
                "WITH RECURSIVE descendants (root_id, id, type, size) AS (
                    SELECT folder, id, type, size FROM stored_files
                    WHERE folder IN ($placeholders) AND deleted_at IS NULL
                    UNION ALL
                    SELECT descendants.root_id, child.id, child.type, child.size
                    FROM stored_files AS child
                    INNER JOIN descendants ON child.folder = descendants.id
                    WHERE descendants.type = 'folder' AND child.deleted_at IS NULL
                )
                SELECT root_id, COUNT(CASE WHEN type <> 'folder' THEN 1 END) AS total_files,
                    COALESCE(SUM(CASE WHEN type <> 'folder' THEN size ELSE 0 END), 0) AS total_bytes
                FROM descendants GROUP BY root_id",
                $ids,
            );
            foreach ($rows as $row) {
                $totals[$row->root_id] = [
                    'total_files' => (int) $row->total_files,
                    'total_bytes' => (int) $row->total_bytes,
                ];
            }
        }

        return $totals;
    }

    private function usage(User $user): JsonResponse
    {
        $rows = StoredFile::query()->accessibleTo($user)
            ->selectRaw("user_id, owner_id, SUM(CASE WHEN type != 'folder' THEN 1 ELSE 0 END) AS total_files,
                COALESCE(SUM(size), 0) AS total_bytes,
                SUM(CASE WHEN type = 'folder' THEN 1 ELSE 0 END) AS total_folders,
                SUM(CASE WHEN is_favorited = 1 THEN 1 ELSE 0 END) AS total_favorited,
                MAX(updated_at) AS last_activity")
            ->groupBy('user_id', 'owner_id')->get()
            ->map(fn (StoredFile $row): array => [
                'user_id' => $row->user_id === null ? null : (string) $row->user_id,
                'owner_id' => $row->owner_id === null ? null : (string) $row->owner_id,
                'total_files' => (int) $row->total_files,
                'total_bytes' => (int) $row->total_bytes,
                'total_folders' => (int) $row->total_folders,
                'total_favorited' => (int) $row->total_favorited,
                'last_activity' => $row->last_activity,
            ]);

        return response()->json(['status' => 'ok', 'usage' => $rows]);
    }

    private function folders(User $user): JsonResponse
    {
        $folders = StoredFile::query()->accessibleTo($user)->whereNotNull('folder')
            ->distinct()->orderBy('folder')->pluck('folder');

        return response()->json(['status' => 'ok', 'folders' => $folders]);
    }

    private function unseenCount(User $user): JsonResponse
    {
        $count = StoredFile::query()->accessibleTo($user)->where('type', '!=', 'folder')
            ->whereDoesntHave('viewers', fn (Builder $viewers) => $viewers->where('users.id', $user->getKey()))
            ->count();

        return response()->json(['status' => 'ok', 'count' => $count])
            ->header('Cache-Control', 'private, no-store');
    }

    private function workspaceUsers(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['q' => ['sometimes', 'nullable', 'string', 'max:255']]);
        $query = User::query()->whereKeyNot($user->getKey());
        if ($user->role !== 'superadmin') {
            $ownerId = $user->owner_id ?? $user->getKey();
            $query->where(fn (Builder $workspace) => $workspace->whereKey($ownerId)->orWhere('owner_id', $ownerId));
        }
        if (! empty($data['q'])) {
            $search = '%'.trim($data['q']).'%';
            $query->where(fn (Builder $users) => $users->where('name', 'like', $search)->orWhere('email', 'like', $search));
        }
        $users = $query->orderBy('name')->orderBy('id')->limit(50)->get()
            ->map(fn (User $recipient): array => $this->recipientData($recipient));

        return response()->json(['status' => 'ok', 'users' => $users]);
    }

    private function folderInfo(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'uuid']]);
        $folder = $this->accessibleFolder($user, $data['id']);

        return response()->json(['status' => 'ok', 'folder' => [
            'id' => $folder->getKey(), 'name' => $folder->name, 'folder' => $folder->folder,
        ]]);
    }

    private function accessibleFolder(User $user, string $id): StoredFile
    {
        return StoredFile::query()->accessibleTo($user)->where('type', 'folder')->findOrFail($id);
    }

    private function fileInfo(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'uuid']]);
        $file = StoredFile::query()->accessibleTo($user)->with(['creator', 'recipients'])
            ->where('type', '!=', 'folder')->findOrFail($data['id']);

        return response()->json(['status' => 'ok', 'file' => $this->fileData($file, $user)])
            ->header('Cache-Control', 'private, no-store');
    }

    private function download(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'uuid']]);
        $file = StoredFile::query()->accessibleTo($user)->where('type', '!=', 'folder')->findOrFail($data['id']);
        abort_unless($file->storage_path && Storage::disk('local')->exists($file->storage_path), 404, 'Arquivo indisponível.');

        return response()->json(['status' => 'ok', 'url' => $this->contentUrl($file, $user)])
            ->header('Cache-Control', 'private, no-store');
    }

    private function createFolder(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'folderName' => ['required_without:name', 'nullable', 'string', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
            'folder' => ['nullable', 'uuid'],
        ]);
        $parent = $this->destination($user, $data['folder'] ?? null);
        $file = new StoredFile([
            'name' => $this->validName($data['folderName'] ?? $data['name']),
            'type' => 'folder', 'size' => 0, 'tags' => [], 'folder' => $parent?->getKey(), 'source' => 'manual',
        ]);
        $file->forceFill([
            'user_id' => $user->getKey(),
            'owner_id' => $parent ? $parent->owner_id : ($user->owner_id ?? $user->getKey()),
        ])->save();

        return response()->json(['status' => 'ok', 'file' => $this->fileData($file->load(['creator', 'recipients']), $user)]);
    }

    private function upload(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.self::MAX_UPLOAD_KB],
            'name' => ['nullable', 'string', 'max:255'],
            'folder' => ['nullable', 'uuid'],
            'tags' => ['nullable', 'array', 'max:20'],
            'tags.*' => ['required', 'string', 'max:50'],
            'source' => ['nullable', Rule::in(['manual', 'report', 'satellite-export', 'upload', 'system'])],
            'type' => ['nullable', Rule::in(['file'])],
            'property_id' => ['prohibited'],
        ], [
            'file.uploaded' => 'Não foi possível enviar o arquivo. Verifique o limite de 50 MiB e os limites de upload do servidor.',
            'file.max' => 'O arquivo deve ter no máximo 50 MiB.',
        ]);
        $uploaded = $request->file('file');
        if (! $uploaded instanceof UploadedFile) {
            throw ValidationException::withMessages(['file' => 'Envie um arquivo válido.']);
        }
        $parent = $this->destination($user, $data['folder'] ?? null);
        $name = $this->validName($data['name'] ?? $uploaded->getClientOriginalName());
        $mime = $uploaded->getMimeType() ?: 'application/octet-stream';
        $file = new StoredFile([
            'name' => $name, 'type' => 'file', 'size' => $uploaded->getSize(), 'mime' => $mime,
            'tags' => $data['tags'] ?? $this->autoTags($name, $mime),
            'folder' => $parent?->getKey(), 'source' => $data['source'] ?? 'upload',
        ]);
        $file->forceFill([
            'id' => (string) Str::uuid(),
            'user_id' => $user->getKey(),
            'owner_id' => $parent ? $parent->owner_id : ($user->owner_id ?? $user->getKey()),
        ]);
        app(StoredFileStorage::class)->persist($file, $uploaded);

        return response()->json(['status' => 'ok', 'file' => $this->fileData($file->load(['creator', 'recipients']), $user)]);
    }

    private function markViewed(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'uuid']]);
        $file = StoredFile::query()->accessibleTo($user)->where('type', '!=', 'folder')->findOrFail($data['id']);
        DB::table('stored_file_views')->updateOrInsert(
            ['file_id' => $file->getKey(), 'user_id' => $user->getKey()],
            ['viewed_at' => now()],
        );

        return response()->json(['status' => 'ok', 'userId' => (string) $user->getKey()])
            ->header('Cache-Control', 'private, no-store');
    }

    private function share(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'uuid'],
            'shared_with' => ['present', 'array', 'max:100'],
            'shared_with.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'shared_with.*.permission' => ['nullable', Rule::in(['view', 'edit'])],
        ]);
        $file = StoredFile::query()->accessibleTo($user)->findOrFail($data['id']);
        abort_unless($this->canManage($user, $file), 403, 'Você não pode compartilhar este arquivo.');
        abort_if($file->source === StoredFile::PRIVATE_FIRE_PHOTO_SOURCE && $data['shared_with'] !== [],
            403, 'Fotos de campo são privadas e não podem ser compartilhadas.');

        $ids = array_map(fn (array $item): int => (int) $item['id'], $data['shared_with']);
        $recipients = User::query()->whereIn('id', $ids)->get()->keyBy('id');
        if ($recipients->count() !== count($ids)) {
            throw ValidationException::withMessages(['shared_with' => 'Um dos usuários selecionados não existe.']);
        }
        $sync = [];
        foreach ($data['shared_with'] as $item) {
            $recipient = $recipients[(int) $item['id']];
            if ($recipient->getKey() === $user->getKey()
                || ($user->role !== 'superadmin' && $recipient->getKey() !== $file->owner_id
                    && $recipient->owner_id !== $file->owner_id)) {
                throw ValidationException::withMessages(['shared_with' => 'Usuário fora do espaço de trabalho do arquivo.']);
            }
            $sync[$recipient->getKey()] = ['permission' => $item['permission'] ?? 'view'];
        }

        DB::transaction(function () use ($file, $user, $sync): void {
            $previous = $file->recipients()->pluck('users.id')->all();
            $file->recipients()->sync($sync);
            foreach (array_diff(array_keys($sync), $previous) as $recipientId) {
                DB::table('stored_file_share_notifications')->insert([
                    'file_id' => $file->getKey(), 'recipient_id' => $recipientId,
                    'sender_id' => $user->getKey(), 'sender_name' => $user->name,
                    'file_name' => $file->name, 'permission' => $sync[$recipientId]['permission'],
                    'created_at' => now(),
                ]);
            }
            $file->touch();
        });
        $file->load('recipients');

        return response()->json(['status' => 'ok', 'shared_with' => $this->sharedData($file)]);
    }

    private function destination(User $user, ?string $id): ?StoredFile
    {
        if ($id === null) {
            return null;
        }

        return StoredFile::query()->accessibleTo($user, true)->where('type', 'folder')->findOrFail($id);
    }

    private function ensureNoFolderCycle(StoredFile $file, ?StoredFile $destination): void
    {
        $visited = [];
        while ($destination) {
            if ($destination->getKey() === $file->getKey() || isset($visited[$destination->getKey()])) {
                throw ValidationException::withMessages(['folder' => 'Não é possível mover uma pasta para dentro dela mesma.']);
            }
            $visited[$destination->getKey()] = true;
            $destination = $destination->folder ? StoredFile::findOrFail($destination->folder) : null;
        }
    }

    private function canManage(User $user, StoredFile $file): bool
    {
        return $user->role === 'superadmin'
            || $file->user_id === $user->getKey()
            || ($user->owner_id === null && $file->owner_id === $user->getKey());
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    private function validName(string $value): string
    {
        $name = trim($value);
        if ($name === '' || preg_match('/[\/\\\\\x00-\x1F\x7F]/u', $name)) {
            throw ValidationException::withMessages(['name' => 'Informe um nome válido, sem barras ou caracteres de controle.']);
        }

        return $name;
    }

    private function autoTags(string $name, string $mime): array
    {
        $extension = mb_strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $groups = [
            'vetor' => ['geojson', 'kml', 'kmz', 'shp'],
            'raster' => ['tif', 'tiff', 'gpkg'],
            'relatorio' => ['pdf', 'html', 'htm'],
            'imagem' => ['jpg', 'jpeg', 'png', 'webp', 'heic'],
            'video' => ['mp4', 'mov', 'webm'],
            'planilha' => ['xlsx', 'xls', 'csv'],
            'documento' => ['doc', 'docx', 'txt', 'md'],
        ];
        $tags = [];
        foreach ($groups as $tag => $extensions) {
            if (in_array($extension, $extensions, true) || ($tag === 'imagem' && str_starts_with($mime, 'image/'))) {
                $tags[] = $tag;
            }
        }

        return $tags;
    }

    private function contentUrl(StoredFile $file, User $user): string
    {
        return URL::temporarySignedRoute('files.content', now()->addHour(), [
            'id' => $file->getKey(), 'viewer' => $user->getKey(),
        ], absolute: false);
    }

    private function recipientData(User $user): array
    {
        return [
            'id' => (string) $user->getKey(), 'name' => $user->name, 'email' => $user->email,
            'avatarUrl' => $user->avatarUrl() ?? '', 'role' => $user->role,
        ];
    }

    private function sharedData(StoredFile $file): array
    {
        return $file->recipients->map(fn (User $recipient): array => [
            ...$this->recipientData($recipient), 'permission' => $recipient->pivot->permission,
        ])->all();
    }

    private function fileData(StoredFile $file, User $user, ?array $folderTotals = null): array
    {
        $previewTypes = ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif'];
        $creator = $file->creator;

        return [
            'id' => $file->getKey(),
            'user_id' => $file->user_id === null ? null : (string) $file->user_id,
            'owner_id' => $file->owner_id === null ? null : (string) $file->owner_id,
            'name' => $file->name,
            'url' => $file->storage_path && in_array($file->mime, $previewTypes, true) ? $this->contentUrl($file, $user) : '',
            'type' => $file->type,
            'size' => $file->type === 'folder' ? ($folderTotals['total_bytes'] ?? 0) : $file->size,
            'folder' => $file->folder,
            'tags' => $file->tags,
            'is_favorited' => $file->is_favorited,
            'total_files' => $file->type === 'folder' ? ($folderTotals['total_files'] ?? 0) : null,
            'shared_with' => $this->sharedData($file),
            'storage_path' => $file->storage_path,
            'parent_id' => null,
            'mime' => $file->mime,
            'property_id' => $file->property_id,
            'source' => $file->source,
            'deleted_at' => $file->deleted_at?->toJSON(),
            'created_at' => $file->created_at->toJSON(),
            'modified_at' => $file->updated_at->toJSON(),
            'created_by' => $creator ? [
                'id' => (string) $creator->getKey(), 'name' => $creator->name,
                'email' => $creator->email, 'avatarUrl' => $creator->avatarUrl() ?? '',
            ] : null,
        ];
    }
}
