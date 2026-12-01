<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\User;

/**
 * Usuarios del portal: solo el Admin los ve, los crea y les cambia el rol.
 *
 * Nadie puede cambiarse el rol, desactivarse ni eliminarse a sí mismo desde aquí.
 * Así siempre queda al menos un Admin activo: el que está haciendo el cambio.
 */
class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->role === Role::Admin;
    }

    public function create(User $user): bool
    {
        return $user->role === Role::Admin;
    }

    public function update(User $user, User $target): bool
    {
        return $user->role === Role::Admin && ! $user->is($target);
    }

    public function delete(User $user, User $target): bool
    {
        return $this->update($user, $target);
    }
}
