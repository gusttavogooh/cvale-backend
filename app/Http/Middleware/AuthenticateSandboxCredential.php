<?php

namespace App\Http\Middleware;

use App\Models\IntegrationApiLog;
use App\Models\IntegrationCredential;
use App\Models\User;
use App\Services\IntegrationPortal\Secrets;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AuthenticateSandboxCredential
{
    public function handle(Request $request, Closure $next): Response
    {
        $started = hrtime(true);
        $secret = $request->bearerToken();
        if (! is_string($secret) || ! str_starts_with($secret, Secrets::CREDENTIAL_PREFIX)
            || strlen($secret) !== strlen(Secrets::CREDENTIAL_PREFIX) + Secrets::CREDENTIAL_RANDOM_BYTES * 2) {
            return response()->json(['message' => 'Credencial sandbox inválida.'], 401);
        }

        $prefix = Secrets::credentialPreview($secret);
        $hash = hash('sha256', $secret);
        $credential = IntegrationCredential::query()
            ->where('key_prefix', $prefix)->where('key_hash', $hash)->whereNull('revoked_at')->first();
        if (! $credential || ! hash_equals($credential->key_hash, $hash)) {
            return response()->json(['message' => 'Credencial sandbox inválida ou revogada.'], 401);
        }

        $user = User::query()->find($credential->user_id);
        if (! $user || ! in_array($user->role, User::INTEGRATION_PORTAL_ROLES, true) || ! $user->isAccountReady()) {
            return response()->json(['message' => 'Conta da credencial indisponível.'], 403);
        }

        $request->setUserResolver(fn (): User => $user);
        $request->attributes->set('integrationCredential', $credential);
        try {
            $response = $next($request);
        } catch (Throwable $error) {
            $this->record($request, $credential, $user, 500, $started);
            throw $error;
        }
        $this->record($request, $credential, $user, $response->getStatusCode(), $started);

        return $response;
    }

    private function record(
        Request $request,
        IntegrationCredential $credential,
        User $user,
        int $status,
        int $started,
    ): void {
        $duration = max(0, (int) round((hrtime(true) - $started) / 1_000_000));
        $credential->forceFill(['last_used_at' => now()])->save();
        IntegrationApiLog::query()->create([
            'user_id' => $user->id,
            'credential_id' => $credential->id,
            'method' => $request->method(),
            'path' => '/'.$request->path(),
            'status' => $status,
            'duration_ms' => $duration,
            'created_at' => now(),
        ]);

    }
}
