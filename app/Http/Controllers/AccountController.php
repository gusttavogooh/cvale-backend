<?php

namespace App\Http\Controllers;

use App\Models\StoredFile;
use App\Models\User;
use App\Services\NotificationPreferences;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AccountController extends Controller
{
    private const PROFILE_FIELDS = [
        'displayName' => 'name',
        'phoneNumber' => 'phone',
        'company' => 'company',
        'country' => 'country',
        'state' => 'state',
        'city' => 'city',
        'address' => 'address',
        'zipCode' => 'zip_code',
        'bio' => 'bio',
    ];

    public function show(Request $request): JsonResponse
    {
        return response()->json(['profile' => $this->profile($request->user())]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'displayName' => ['required', 'string', 'max:255'],
            'phoneNumber' => ['nullable', 'string', 'max:32'],
            'company' => ['nullable', 'string', 'max:120'],
            'country' => ['nullable', 'string', 'max:120'],
            'state' => ['nullable', 'string', 'max:120'],
            'city' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:255'],
            'zipCode' => ['nullable', 'string', 'max:32'],
            'bio' => ['nullable', 'string', 'max:500'],
            'photo' => ['sometimes', 'required', 'image', 'mimes:jpeg,png,gif', 'max:3072'],
            'email' => ['prohibited'],
            'role' => ['prohibited'],
            'owner_id' => ['prohibited'],
            'member_status' => ['prohibited'],
            'approval_status' => ['prohibited'],
        ], [
            'photo.uploaded' => 'Não foi possível enviar a foto. Verifique os limites de upload do servidor.',
            'photo.image' => 'Envie uma imagem JPEG, PNG ou GIF válida.',
            'photo.mimes' => 'Envie uma imagem JPEG, PNG ou GIF válida.',
            'photo.max' => 'A foto deve ter no máximo 3 MiB.',
        ]);

        $newPath = null;
        if ($request->hasFile('photo')) {
            $newPath = $request->file('photo')->store('avatars', 'local');
            if ($newPath === false) {
                throw new RuntimeException('Não foi possível salvar a foto do perfil.');
            }
        }

        try {
            [$user, $oldPath] = DB::transaction(function () use ($request, $data, $newPath): array {
                $user = User::query()->lockForUpdate()->findOrFail($request->user()->getKey());
                $oldPath = $user->avatar_path;
                $attributes = [];
                foreach (self::PROFILE_FIELDS as $input => $column) {
                    if (array_key_exists($input, $data)) {
                        $attributes[$column] = $data[$input];
                    }
                }
                if ($newPath !== null) {
                    $attributes['avatar_path'] = $newPath;
                    $attributes['avatar_url'] = null;
                }
                $user->forceFill($attributes)->save();

                return [$user, $oldPath];
            });
        } catch (Throwable $exception) {
            if ($newPath !== null && ! Storage::disk('local')->delete($newPath)) {
                Log::error('Não foi possível remover foto após falha ao atualizar perfil.', ['path' => $newPath]);
            }
            throw $exception;
        }

        $request->user()->setRawAttributes($user->getAttributes(), true);
        $warning = null;
        if ($newPath !== null && $oldPath && Storage::disk('local')->exists($oldPath)
            && ! Storage::disk('local')->delete($oldPath)) {
            Log::warning('Não foi possível remover a foto anterior.', ['path' => $oldPath]);
            $warning = 'Perfil atualizado, mas não foi possível remover a foto anterior do armazenamento.';
        }

        return response()->json(['profile' => $this->profile($user), 'warning' => $warning]);
    }

    public function avatar(Request $request, User $user): StreamedResponse
    {
        $viewer = $request->user();
        $sameWorkspace = ($viewer->owner_id ?? $viewer->getKey()) === ($user->owner_id ?? $user->getKey());
        $canSeeCreator = $viewer->role === 'superadmin' || $viewer->is($user) || $sameWorkspace
            || StoredFile::query()->accessibleTo($viewer)->where('user_id', $user->getKey())->exists();

        abort_unless($canSeeCreator && $user->avatar_path && Storage::disk('local')->exists($user->avatar_path), 404);

        return Storage::disk('local')->response($user->avatar_path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function password(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'confirmed', 'min:8', 'max:255', 'regex:/[A-Z]/', 'regex:/[0-9]/', 'different:current_password'],
            'password_confirmation' => ['required', 'same:password'],
        ], [
            'password.regex' => 'A senha deve conter pelo menos uma letra maiúscula e um número.',
            'password.different' => 'A nova senha deve ser diferente da senha atual.',
            'password.confirmed' => 'As senhas não conferem.',
        ]);
        $currentSession = $request->hasSession() ? $request->session()->getId() : null;

        DB::transaction(function () use ($request, $data, $currentSession): void {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->getKey());
            if (! Hash::check($data['current_password'], $user->password)) {
                throw ValidationException::withMessages(['current_password' => 'Senha atual incorreta.']);
            }
            $user->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60)])->save();
            if (config('session.driver') === 'database') {
                $sessions = DB::connection(config('session.connection'))->table(config('session.table'))
                    ->where('user_id', $user->getKey());
                if ($currentSession !== null) {
                    $sessions->where('id', '<>', $currentSession);
                }
                $sessions->delete();
            }
            DB::table('personal_access_tokens')->where('tokenable_type', User::class)
                ->where('tokenable_id', $user->getKey())->delete();
            $request->user()->setRawAttributes($user->getAttributes(), true);
        });

        return response()->json(['ok' => true]);
    }

    public function notificationPreferences(Request $request): JsonResponse
    {
        return response()->json([
            'preferences' => NotificationPreferences::for($request->user()),
        ]);
    }

    public function updateNotificationPreferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'preferences' => ['required', 'array:activity,mentions,follow_up,news'],
            'preferences.activity' => ['required', 'boolean:strict'],
            'preferences.mentions' => ['required', 'boolean:strict'],
            'preferences.follow_up' => ['required', 'boolean:strict'],
            'preferences.news' => ['required', 'boolean:strict'],
        ]);

        $request->user()->forceFill(['notification_preferences' => $data['preferences']])->save();

        return response()->json(['preferences' => NotificationPreferences::for($request->user())]);
    }

    private function profile(User $user): array
    {
        return [
            'full_name' => $user->name,
            'avatar_url' => $user->avatarUrl(),
            'phone' => $user->phone,
            'company' => $user->company,
            'country' => $user->country,
            'state' => $user->state,
            'city' => $user->city,
            'address' => $user->address,
            'zip_code' => $user->zip_code,
            'bio' => $user->bio,
        ];
    }
}
