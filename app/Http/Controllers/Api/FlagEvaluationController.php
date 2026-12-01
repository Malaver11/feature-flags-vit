<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\ApplicationToken;
use App\Models\ApplicationUser;
use App\Models\Environment;
use App\Services\FlagEvaluator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Fase 5: endpoint ligero para que OTRAS aplicaciones consulten los flags.
 *
 * GET /api/flags/{ambiente}?user=ID&role=ROL&email=EMAIL&name=NOMBRE
 * Cabecera: Authorization: Bearer <token de la aplicación>
 *
 * Cada aplicación solo recibe SUS flags (el token dice cuál es), y solo los del
 * ambiente de su token: con el token de desarrollo no se leen los de producción.
 *
 * No usa sesión ni cookies (las rutas de routes/api.php no las cargan).
 */
class FlagEvaluationController extends Controller
{
    /**
     * Laravel "inyecta" FlagEvaluator automáticamente (service container):
     * no hace falta escribir new FlagEvaluator().
     */
    public function __invoke(Request $request, Environment $environment, FlagEvaluator $evaluator): JsonResponse
    {
        /** @var ApplicationToken $token */
        $token = $request->attributes->get('token');

        // Aislamiento entre ambientes: si un sistema pide otro ambiente que el de su
        // token (p. ej. el .env de desarrollo copiado al servidor de producción),
        // no recibe nada y usa sus valores por defecto.
        if ($token->environment_id !== $environment->id) {
            return response()->json([
                'message' => "Este token es de «{$token->environment->name}» ({$token->environment->key}) y no puede leer «{$environment->name}» ({$environment->key}). Usa el token de ese ambiente o revisa APP_ENV / FLAGS_ENVIRONMENT.",
                'status' => 'wrong_environment',
                'token_environment' => $token->environment->key,
            ], 403);
        }

        $data = $request->validate([
            // El id del usuario final de la otra aplicación (puede ser número o texto).
            'user' => ['required', 'string', 'max:100'],
            // Su rol en esa aplicación (opcional). Sin rol, los flags limitados por rol salen apagados.
            'role' => ['nullable', 'string', 'max:50'],
            // Su email y su nombre (opcionales): para las listas de usuarios concretos de
            // cada flag. El portal anota a cada usuario (ApplicationUser) para poder
            // elegirlo con un buscador.
            'email' => ['nullable', 'string', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);

        /** @var Application $application */
        $application = $request->attributes->get('application');

        // Tráfico para el Dashboard: cuántas veces pide sus flags, por ambiente y día.
        $application->recordRequest($environment);
        ApplicationUser::record($application, $environment, $data['user'], $data['name'] ?? null, $data['email'] ?? null, $data['role'] ?? null);

        return response()->json([
            'application' => $application->key,
            'environment' => $environment->key,
            'user' => $data['user'],
            'role' => $data['role'] ?? null,
            'flags' => $evaluator->evaluate($application, $environment, $data['user'], $data['role'] ?? null, $data['email'] ?? null),
            // Cortes programados con aviso: el cliente los anuncia antes y dice cuándo vuelve.
            // (object): llega como {} y no [] cuando no hay ninguno.
            'notices' => (object) $evaluator->notices($application, $environment),
        ]);
    }
}
