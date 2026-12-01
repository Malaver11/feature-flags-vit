<?php

namespace App\Http\Middleware;

use App\Models\ApplicationToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Identifica qué aplicación llama a la API por su token:
 *   Authorization: Bearer <token que recibió al registrarse>
 *
 * Un "middleware" es un filtro que se ejecuta ANTES del controlador.
 * Sin token válido corta con 401. Con "approved" (EnsureFlagsApiToken::class.':approved'
 * en routes/api.php) además exige que un Admin haya aprobado la aplicación; si no, 403.
 *
 * Cada token es de un ambiente: el controlador lo recibe con
 * $request->attributes->get('token') y la aplicación con ->get('application').
 */
class EnsureFlagsApiToken
{
    public function handle(Request $request, Closure $next, ?string $requirement = null): Response
    {
        // El token se busca por su hash SHA-256 (en la base no se guarda el token).
        $token = ApplicationToken::findByToken((string) $request->bearerToken());
        $application = $token?->application;

        if (! $token || ! $application) {
            return response()->json(['message' => 'Token inválido o ausente.'], 401);
        }

        // "Visto por última vez", como mucho una escritura por minuto.
        if (! $application->last_seen_at || $application->last_seen_at->lt(now()->subMinute())) {
            $application->forceFill(['last_seen_at' => now()])->saveQuietly();
        }
        if (! $token->last_used_at || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        if ($requirement === 'approved' && ! $application->isApproved()) {
            return response()->json([
                'message' => 'La aplicación está pendiente de aprobación en el portal.',
                'status' => $application->status,
            ], 403);
        }

        $request->attributes->set('application', $application);
        $request->attributes->set('token', $token);

        return $next($request);
    }
}
