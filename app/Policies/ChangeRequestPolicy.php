<?php

namespace App\Policies;

use App\Models\ChangeRequest;
use App\Models\User;

/**
 * Cambios propuestos: todos los ven; los aprueba o rechaza quien puede editar
 * ese ambiente (en producción, Release Manager o Admin); quien lo propuso lo
 * puede retirar mientras esté pendiente.
 */
class ChangeRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function decide(User $user, ChangeRequest $request): bool
    {
        return $request->isPending() && $user->role->canEditEnvironment($request->environment->key);
    }

    public function cancel(User $user, ChangeRequest $request): bool
    {
        return $request->isPending() && $request->requested_by === $user->id;
    }
}
