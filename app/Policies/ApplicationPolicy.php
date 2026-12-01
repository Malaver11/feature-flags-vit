<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\Application;
use App\Models\Environment;
use App\Models\User;

/**
 * Aplicaciones conectadas: todos las ven; Admin y Developer las crean
 * (y obtienen su token); solo el Admin las aprueba, desconecta o elimina.
 *
 * Tokens (uno por ambiente): el Developer genera los de desarrollo y pruebas que
 * aún no existen. El de producción, o cambiar uno que ya funciona, solo el Admin:
 * así nadie de desarrollo tiene en su máquina algo que lea producción.
 */
class ApplicationPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Developer], true);
    }

    public function issueToken(User $user, Application $application, Environment $environment): bool
    {
        if ($user->role === Role::Admin) {
            return true;
        }

        return $user->role === Role::Developer
            && $user->role->canEditEnvironment($environment->key)
            && ! ($application->exists && $application->tokens()->where('environment_id', $environment->id)->exists());
    }

    public function approve(User $user, Application $application): bool
    {
        return $user->role === Role::Admin;
    }

    public function delete(User $user, Application $application): bool
    {
        return $user->role === Role::Admin;
    }

    public function revoke(User $user, Application $application): bool
    {
        return $user->role === Role::Admin;
    }
}
