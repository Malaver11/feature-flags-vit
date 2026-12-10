<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Feature;
use App\Models\User;

/**
 * Datos del flag que no dependen del ambiente: descripción, caducidad, archivar y eliminar.
 * (Encender o apagar un flag lo decide EnvironmentFeaturePolicy.)
 */
class FeaturePolicy
{
    /**
     * Escribir qué hace el flag o módulo: Admin y Developer, los que conectan sistemas.
     */
    public function updateDescription(User $user, Feature $feature): bool
    {
        return in_array($user->role, [Role::Admin, Role::Developer], true);
    }

    /**
     * Fecha de caducidad, archivar y restaurar: Admin y Developer. Archivar no cambia lo
     * que reciben los sistemas y se puede deshacer.
     */
    public function manage(User $user, Feature $feature): bool
    {
        return in_array($user->role, [Role::Admin, Role::Developer], true);
    }

    /**
     * Editor del mapa (renombrar, mover, crear grupos): Admin y Developer. Solo ordena
     * lo que se ve en el portal; lo que reciben los sistemas no cambia (FlagMap lo comprueba).
     */
    public function organize(User $user, ?Feature $feature = null): bool
    {
        return in_array($user->role, [Role::Admin, Role::Developer], true);
    }

    /**
     * Eliminar: solo el Admin y solo si ya está archivado. Los sistemas dejan de
     * recibirlo y usan su valor por defecto.
     */
    public function delete(User $user, Feature $feature): bool
    {
        return $user->role === Role::Admin && $feature->isArchived();
    }
}
