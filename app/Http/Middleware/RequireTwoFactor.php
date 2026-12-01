<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Los roles de config('flags.require_two_factor') (por defecto, Admin) deben tener
 * activada la verificación en dos pasos. Sin ella solo pueden usar lo necesario
 * para activarla: Ajustes → Seguridad, confirmar la contraseña y cerrar sesión.
 */
class RequireTwoFactor
{
    /** Rutas permitidas mientras no la tenga activada. */
    private const ALLOWED = [
        'security.*', 'two-factor.*', 'password.confirm*', 'user-password.*',
        'passkey.*', 'logout', 'verification.*', 'appearance.*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null
            || $user->two_factor_confirmed_at !== null
            || ! in_array($user->role?->value, (array) config('flags.require_two_factor'), true)
            || $request->routeIs(...self::ALLOWED)) {
            return $next($request);
        }

        Inertia::flash('toast', [
            'type' => 'warning',
            'message' => "Como {$user->role->label()}, activa la verificación en dos pasos para seguir usando el portal.",
        ]);

        return redirect()->route('security.edit');
    }
}
