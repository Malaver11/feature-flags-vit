<?php

namespace App\Policies;

use App\Models\EnvironmentFeature;
use App\Models\User;

/**
 * Policy = la clase que responde "¿este usuario puede hacer X con este modelo?".
 *
 * Laravel la encuentra SOLA por convención de nombres:
 *   modelo  App\Models\EnvironmentFeature
 *   policy  App\Policies\EnvironmentFeaturePolicy
 *
 * Se usa así:
 *   Gate::authorize('update', $state)   -> lanza 403 si devuelve false
 *   $user->can('update', $state)        -> devuelve true/false
 */
class EnvironmentFeaturePolicy
{
    /**
     * Ver la lista de flags: cualquier usuario autenticado, incluido viewer.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Cambiar un flag en un ambiente concreto.
     * La regla depende del ambiente de ESTA fila (development/staging/production).
     */
    public function update(User $user, EnvironmentFeature $state): bool
    {
        return $user->role->canEditEnvironment($state->environment->key);
    }

    /**
     * Proponer un cambio que otro aprobará (ver ChangeRequestPolicy).
     */
    public function propose(User $user, EnvironmentFeature $state): bool
    {
        return $user->role->canProposeEnvironment($state->environment->key);
    }
}
