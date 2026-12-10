<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class SessionController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $request->merge([
            'email' => is_string($request->input('email')) ? mb_strtolower(trim($request->input('email'))) : $request->input('email'),
        ]);
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt([...$credentials, 'member_status' => 'active'])) {
            throw ValidationException::withMessages(['email' => 'Credenciais inválidas ou conta indisponível.']);
        }

        $request->user()->forceFill(['last_sign_in_at' => now()])->save();
        $request->session()->regenerate();

        return $this->show($request);
    }

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $user->only([
            'id', 'name', 'email', 'role', 'approval_status', 'member_status', 'owner_id', 'email_verified_at',
        ]);
        $data['avatar_url'] = $user->avatarUrl();
        $data['phone'] = $user->phone;

        return response()->json(['user' => $data]);
    }

    public function destroy(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }
}
