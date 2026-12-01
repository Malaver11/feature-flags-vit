<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/sync   (Authorization: Bearer <token de la aplicación>)
 *
 * El cliente (paquete flags-portal/client) informa los flags y roles que ve en
 * el código y el portal todavía no conoce. Funciona aunque la aplicación esté
 * pendiente: así el Admin ve qué usa antes de aprobarla. Si ya está aprobada,
 * los flags nuevos se crean al momento.
 *
 * Cuerpo (todo opcional salvo las keys):
 *   {
 *     "flags": [{"key": "module-stock", "name": "Módulo Stock", "description": null, "default": true}],
 *     "roles": [{"value": "admin", "label": "Administrador"}],
 *     "used": ["module-stock", "new-checkout"]
 *   }
 *
 * "used" son los flags que el código consultó (cada cliente los informa como mucho
 * una vez por hora): se guarda la fecha en last_used_at para saber cuáles no usa nadie.
 */
class ApplicationController extends Controller
{
    public function sync(Request $request): JsonResponse
    {
        /** @var Application $application */
        $application = $request->attributes->get('application');

        $data = $request->validate([
            'flags' => ['nullable', 'array', 'max:200'],
            'flags.*.key' => ['required', 'string', 'max:100', 'distinct', 'regex:/^[a-zA-Z0-9._-]+$/'],
            'flags.*.name' => ['nullable', 'string', 'max:255'],
            'flags.*.description' => ['nullable', 'string', 'max:1000'],
            'flags.*.default' => ['nullable', 'boolean'],
            // Módulo que lo contiene (submódulos): key de otro flag de la aplicación.
            'flags.*.parent' => ['nullable', 'string', 'max:100', 'regex:/^[a-zA-Z0-9._-]+$/'],
            'roles' => ['nullable', 'array', 'max:50'],
            'roles.*.value' => ['required', 'string', 'max:50', 'distinct'],
            'roles.*.label' => ['nullable', 'string', 'max:100'],
            'used' => ['nullable', 'array', 'max:500'],
            'used.*' => ['string', 'max:100'],
        ]);

        $created = $application->mergeManifest($data['flags'] ?? [], $data['roles'] ?? []);

        if (! empty($data['used'])) {
            $application->features()->whereIn('key', $data['used'])->update(['last_used_at' => now()]);
        }

        return response()->json([
            'application' => $application->key,
            'status' => $application->status,
            'created' => $created,
        ]);
    }
}
