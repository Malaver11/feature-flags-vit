<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\Feature;
use App\Services\FlagMap;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/**
 * Editor del mapa en Feature Flags: acomodar a mano lo que detectó el sistema
 * (nombre y módulo de cada flag) y crear grupos. Lo acomodado se mantiene aunque el
 * sistema vuelva a informar sus módulos.
 */
class FlagMapController extends Controller
{
    /**
     * PATCH /flags/{application}/{feature}/map
     *   name: nombre nuevo (vacío = el del sistema)
     *   parent: key del módulo que lo contiene (null = arriba del todo)
     *   parent_from_system: true = donde lo pone el sistema
     */
    public function update(Request $request, Application $application, Feature $feature, FlagMap $map): RedirectResponse
    {
        Gate::authorize('organize', $feature);

        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'parent' => ['nullable', 'string', 'max:100'],
            'parent_from_system' => ['boolean'],
        ]);

        DB::transaction(function () use ($map, $feature, $data, $request) {
            $map->rename($feature, $data['name'] ?? null, $request->user());
            $map->move($feature, $data['parent'] ?? null, (bool) ($data['parent_from_system'] ?? false), $request->user());
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => "\"{$feature->name}\" acomodado."]);

        return back();
    }

    /**
     * POST /flags/{application}/groups
     * Grupo nuevo para juntar módulos ("Ventas"), opcionalmente dentro de otro.
     */
    public function storeGroup(Request $request, Application $application, FlagMap $map): RedirectResponse
    {
        Gate::authorize('organize', Feature::class);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'parent' => ['nullable', 'string', 'max:100'],
        ], [
            'name.required' => 'Escribe el nombre del grupo.',
        ]);

        $group = DB::transaction(function () use ($map, $application, $data, $request) {
            $group = $map->createGroup($application, $data['name'], $request->user());
            if (! empty($data['parent'])) {
                $map->move($group, $data['parent'], false, $request->user());
            }

            return $group;
        });

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Grupo \"{$group->name}\" creado. Usa \"Acomodar\" en cada módulo para meterlo dentro.",
        ]);

        return back();
    }
}
