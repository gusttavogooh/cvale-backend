<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use RuntimeException;

class SuperadminUserController extends Controller
{
    private const PROFILE_FIELDS = [
        'name' => 'name',
        'phoneNumber' => 'phone',
        'company' => 'company',
        'country' => 'country',
        'state' => 'state',
        'city' => 'city',
        'address' => 'address',
        'zipCode' => 'zip_code',
        'bio' => 'bio',
    ];

    public function index(): JsonResponse
    {
        $users = User::orderByDesc('created_at')->orderByDesc('id')->get()
            ->map(fn (User $user): array => $this->userData($user));

        return response()->json(['users' => $users]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $this->normalizedInput($request);
        $rules = $this->profileRules('required');
        $rules['bio'] = ['nullable', 'string', 'max:5000'];
        $rules['email'] = ['required', 'string', 'email', 'max:255'];
        $rules['password'] = ['required', 'string', 'min:6', 'max:255'];
        $rules['confirmPassword'] = ['required', 'same:password'];
        $rules['role'] = ['required', Rule::in(User::VALID_ROLES)];
        $rules['memberStatus'] = ['required', Rule::in(['active', 'blocked', 'excluded'])];
        $rules['approvalStatus'] = ['required', Rule::in(['pending', 'approved', 'rejected'])];

        $validator = Validator::make($input, $rules);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 400);
        }
        $data = $validator->validated();
        if (User::where('email', $data['email'])->exists()) {
            return response()->json(['message' => 'Já existe usuário com este e-mail.'], 409);
        }

        $user = new User;
        $attributes = $this->profileAttributes($data);
        $attributes += [
            'email' => $data['email'],
            'password' => $data['password'],
            'email_verified_at' => now(),
            'role' => $data['role'],
            'member_status' => $data['memberStatus'],
            'approval_status' => $data['approvalStatus'],
            'approved_at' => $data['approvalStatus'] === 'approved' ? now() : null,
            'approved_by' => $data['approvalStatus'] === 'approved' ? $request->user()->getKey() : null,
        ];
        $result = DB::transaction(function () use ($user, $attributes, $data): array {
            $user->forceFill($attributes)->save();
            $stored = $this->userData($user->refresh());
            $received = [];
            $persisted = [];
            foreach ([...array_keys(self::PROFILE_FIELDS), 'role', 'memberStatus', 'approvalStatus'] as $key) {
                $received[$key] = $data[$key] ?? '';
                $persisted[$key] = $stored[$key];
            }
            $mismatched = array_keys(array_diff_assoc($received, $persisted));
            if ($mismatched !== []) {
                throw new RuntimeException('Falha ao persistir todos os campos do perfil: '.implode(', ', $mismatched));
            }

            return ['user' => $stored, 'audit' => [
                'received' => $received,
                'persisted' => $persisted,
                'mismatchedFields' => $mismatched,
            ]];
        });

        return response()->json($result);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $input = $this->normalizedInput($request);
        $rules = $this->profileRules('sometimes');
        foreach (array_keys(self::PROFILE_FIELDS) as $key) {
            $rules[$key] = ['sometimes', 'nullable', 'string', 'max:255'];
        }
        $rules['name'] = ['sometimes', 'required', 'string', 'max:255'];
        $rules['bio'] = ['sometimes', 'nullable', 'string', 'max:5000'];
        $rules['role'] = ['sometimes', Rule::in(User::VALID_ROLES)];
        $rules['status'] = ['sometimes', Rule::in(['active', 'blocked', 'excluded'])];
        $rules['password'] = ['sometimes', 'required', 'string', 'min:6', 'max:255'];
        $rules['confirmPassword'] = ['required_with:password', 'same:password'];

        $validator = Validator::make($input, $rules);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 400);
        }
        $user = User::findOrFail($id);
        $data = $validator->validated();
        $attributes = $this->profileAttributes($data);
        if (isset($data['role'])) {
            $attributes['role'] = $data['role'];
        }
        if (isset($data['status'])) {
            $attributes['member_status'] = $data['status'];
        }
        if (isset($data['password'])) {
            $attributes['password'] = $data['password'];
            $attributes['remember_token'] = Str::random(60);
        }

        DB::transaction(function () use ($user, $attributes, $data): void {
            $user->forceFill($attributes)->save();
            if (isset($data['password'])) {
                $this->revokeSessions($user);
            }
        });

        $result = $this->userData($user->refresh());

        return response()->json(['profile' => [
            'id' => $result['id'],
            'name' => $result['name'],
            'phoneNumber' => $result['phoneNumber'],
            'company' => $result['company'],
            'country' => $result['country'],
            'state' => $result['state'],
            'city' => $result['city'],
            'address' => $result['address'],
            'zipCode' => $result['zipCode'],
            'bio' => $result['bio'],
            'role' => $result['role'],
            'status' => $result['memberStatus'],
        ]]);
    }

    public function updateRole(Request $request, string $id): JsonResponse
    {
        $input = $this->normalizedInput($request);
        $validator = Validator::make($input, ['role' => ['required', Rule::in(User::VALID_ROLES)]]);
        if ($validator->fails()) {
            return response()->json(['message' => 'Perfil inválido.'], 400);
        }

        $user = User::findOrFail($id);
        $user->forceFill(['role' => $validator->validated()['role']])->save();

        return response()->json(['profile' => ['id' => (string) $user->getKey(), 'role' => $user->role]]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        if ((string) $request->user()->getKey() === $id) {
            return response()->json(['message' => 'Não é permitido excluir o próprio usuário.'], 400);
        }

        $user = User::find($id);
        if ($user) {
            DB::transaction(function () use ($user): void {
                $this->revokeSessions($user);
                $user->delete();
                if ($user->avatar_path && Storage::disk('local')->exists($user->avatar_path)
                    && ! Storage::disk('local')->delete($user->avatar_path)) {
                    throw new RuntimeException('Não foi possível remover a foto do usuário.');
                }
            });
        }

        return response()->json(['success' => true, 'id' => $id]);
    }

    private function revokeSessions(User $user): void
    {
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table'))
                ->where('user_id', $user->getKey())->delete();
        }
        DB::table('personal_access_tokens')->where('tokenable_type', User::class)
            ->where('tokenable_id', $user->getKey())->delete();
    }

    private function normalizedInput(Request $request): array
    {
        $input = $request->all();
        foreach ([...array_keys(self::PROFILE_FIELDS), 'email', 'password', 'confirmPassword'] as $key) {
            if (isset($input[$key]) && is_string($input[$key])) {
                $input[$key] = trim($input[$key]);
            }
        }
        if (isset($input['email']) && is_string($input['email'])) {
            $input['email'] = mb_strtolower($input['email']);
        }
        if (isset($input['role']) && in_array($input['role'], ['proagro_mais', 'proagro_tradicional'], true)) {
            $input['role'] = 'cvale_proagro';
        }
        foreach (['memberStatus', 'status'] as $key) {
            if (isset($input[$key]) && is_string($input[$key])) {
                $input[$key] = match ($input[$key]) {
                    'banned' => 'blocked',
                    'rejected' => 'excluded',
                    default => $input[$key],
                };
            }
        }

        return $input;
    }

    private function profileRules(string $presence): array
    {
        $rules = [];
        foreach (self::PROFILE_FIELDS as $key => $column) {
            $rules[$key] = [$presence, 'string', 'max:255'];
        }

        return $rules;
    }

    private function profileAttributes(array $data): array
    {
        $attributes = [];
        foreach (self::PROFILE_FIELDS as $key => $column) {
            if (array_key_exists($key, $data)) {
                $attributes[$column] = $data[$key];
            }
        }

        return $attributes;
    }

    private function userData(User $user): array
    {
        return [
            'id' => (string) $user->getKey(),
            'name' => $user->name,
            'email' => $user->email,
            'avatarUrl' => $user->avatarUrl(),
            'phoneNumber' => $user->phone ?? '',
            'company' => $user->company ?? '',
            'country' => $user->country ?? '',
            'state' => $user->state ?? '',
            'city' => $user->city ?? '',
            'address' => $user->address ?? '',
            'zipCode' => $user->zip_code ?? '',
            'bio' => $user->bio ?? '',
            'role' => $user->role,
            'ownerId' => $user->owner_id === null ? null : (string) $user->owner_id,
            'memberStatus' => $user->member_status,
            'approvalStatus' => $user->approval_status,
            'approvedAt' => $user->approved_at?->toISOString(),
            'lastSignInAt' => $user->last_sign_in_at?->toISOString(),
            'createdAt' => $user->created_at->toISOString(),
        ];
    }
}
