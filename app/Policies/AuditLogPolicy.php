<?php

namespace App\Policies;

use App\Models\AuditLog;
use App\Models\User;

/**
 * Permisos sobre el historial de auditoría.
 * Todos pueden verlo; NADIE (ni admin) puede editarlo ni borrarlo.
 */
class AuditLogPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function update(User $user, AuditLog $log): bool
    {
        return false;
    }

    public function delete(User $user, AuditLog $log): bool
    {
        return false;
    }
}
