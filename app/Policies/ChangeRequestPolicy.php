<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\ChangeRequest;
use App\Models\User;

/**
 * Cambios propuestos: todos los ven; los aprueba o rechaza quien puede editar
 * ese ambiente (en producción, Release Manager o Admin); quien lo propuso lo
 * puede retirar mientras esté pendiente, y editarla (o un Admin). Una rechazada la
 * puede volver a proponer quien puede proponer en ese ambiente.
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

    /** Editarla mientras está pendiente: quien la propuso o un Admin (desde el Tablero). */
    public function update(User $user, ChangeRequest $request): bool
    {
        return $request->isPending() && ($request->requested_by === $user->id || $user->role === Role::Admin);
    }

    /** Volver a proponer una rechazada: quien puede proponer en ese ambiente (desde el Tablero). */
    public function resubmit(User $user, ChangeRequest $request): bool
    {
        return $request->status === ChangeRequest::STATUS_REJECTED
            && $user->role->canProposeEnvironment($request->environment->key);
    }
}
