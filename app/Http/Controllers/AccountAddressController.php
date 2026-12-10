<?php

namespace App\Http\Controllers;

use App\Models\AccountAddress;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountAddressController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeAddressBook($request->user());

        return $this->addressList($request->user());
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAddressBook($request->user());
        $data = $this->validatedAddress($request);

        DB::transaction(function () use ($request, $data): void {
            $user = $this->lockOwner($request->user());
            $addresses = AccountAddress::query()->where('user_id', $user->getKey());
            $primary = $data['primary'] || ! $addresses->exists();
            if ($primary) {
                $addresses->update(['is_primary' => false]);
            }

            $address = new AccountAddress($this->attributes($data));
            $address->user_id = $user->getKey();
            $address->is_primary = $primary;
            $address->save();
        });

        return $this->addressList($request->user(), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->authorizeAddressBook($request->user());
        $data = $this->validatedAddress($request);

        DB::transaction(function () use ($request, $data, $id): void {
            $user = $this->lockOwner($request->user());
            $address = AccountAddress::query()->where('user_id', $user->getKey())->findOrFail($id);
            if ($address->is_primary && ! $data['primary']) {
                throw ValidationException::withMessages([
                    'primary' => 'Defina outro endereço como principal antes de desmarcar este.',
                ]);
            }
            if ($data['primary']) {
                AccountAddress::query()->where('user_id', $user->getKey())
                    ->where('id', '<>', $address->getKey())->update(['is_primary' => false]);
            }
            $address->fill($this->attributes($data));
            $address->is_primary = $data['primary'];
            $address->save();
        });

        return $this->addressList($request->user());
    }

    public function makePrimary(Request $request, string $id): JsonResponse
    {
        $this->authorizeAddressBook($request->user());

        DB::transaction(function () use ($request, $id): void {
            $user = $this->lockOwner($request->user());
            $address = AccountAddress::query()->where('user_id', $user->getKey())->findOrFail($id);
            AccountAddress::query()->where('user_id', $user->getKey())
                ->where('id', '<>', $address->getKey())->update(['is_primary' => false]);
            $address->is_primary = true;
            $address->save();
        });

        return $this->addressList($request->user());
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $this->authorizeAddressBook($request->user());

        DB::transaction(function () use ($request, $id): void {
            $user = $this->lockOwner($request->user());
            $address = AccountAddress::query()->where('user_id', $user->getKey())->findOrFail($id);
            $wasPrimary = $address->is_primary;
            $address->delete();

            if ($wasPrimary) {
                $next = AccountAddress::query()->where('user_id', $user->getKey())->orderBy('id')->first();
                if ($next) {
                    $next->update(['is_primary' => true]);
                }
            }
        });

        return $this->addressList($request->user());
    }

    private function authorizeAddressBook(User $user): void
    {
        abort_if($user->role === 'superadmin' || $user->owner_id !== null, 403, 'Agenda de endereços indisponível para esta conta.');
    }

    private function lockOwner(User $user): User
    {
        $owner = User::query()->lockForUpdate()->findOrFail($user->getKey());
        $this->authorizeAddressBook($owner);

        return $owner;
    }

    private function validatedAddress(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phoneNumber' => ['required', 'string', 'max:32', 'regex:/^\+[1-9][0-9]{1,14}$/'],
            'address' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:120'],
            'state' => ['required', 'string', 'max:120'],
            'country' => ['required', 'string', 'max:120'],
            'zipCode' => ['required', 'string', 'max:32'],
            'addressType' => ['required', 'in:Home,Office'],
            'primary' => ['required', 'boolean:strict'],
        ]);
    }

    private function attributes(array $data): array
    {
        return [
            'name' => $data['name'],
            'phone_number' => $data['phoneNumber'],
            'street' => $data['address'],
            'city' => $data['city'],
            'state' => $data['state'],
            'country' => $data['country'],
            'zip_code' => $data['zipCode'],
            'address_type' => $data['addressType'],
        ];
    }

    private function addressList(User $user, int $status = 200): JsonResponse
    {
        $addresses = AccountAddress::query()->where('user_id', $user->getKey())
            ->orderByDesc('is_primary')->orderBy('id')->get()
            ->map(static fn (AccountAddress $address): array => [
                'id' => (string) $address->getKey(),
                'name' => $address->name,
                'phoneNumber' => $address->phone_number,
                'address' => $address->street,
                'city' => $address->city,
                'state' => $address->state,
                'country' => $address->country,
                'zipCode' => $address->zip_code,
                'fullAddress' => implode(', ', [$address->street, $address->city, $address->state, $address->country, $address->zip_code]),
                'addressType' => $address->address_type,
                'primary' => $address->is_primary,
            ])->all();

        return response()->json(['addresses' => $addresses], $status)->header('Cache-Control', 'private, no-store');
    }
}
