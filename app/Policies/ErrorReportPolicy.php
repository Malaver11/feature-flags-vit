<?php

namespace App\Policies;

use App\Enums\Role;
use App\Models\ErrorReport;
use App\Models\User;

/**
 * Reporte de errores:
 *  - Todos entran en "Errores" y pueden reportar un problema a mano.
 *  - Admin y Developer (quienes lo arreglan) ven todos los errores, con su detalle
 *    técnico, y los marcan como resueltos. Los demás solo ven lo que reportaron ellos:
 *    los fallos internos pueden traer datos que no deben ver todos.
 */
class ErrorReportPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    /** Ver todos los errores (no solo los propios). */
    public function viewAll(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Developer], true);
    }

    public function create(User $user): bool
    {
        return true;
    }

    /** Marcar resuelto o volver a abrir. */
    public function resolve(User $user, ErrorReport $report): bool
    {
        return $this->viewAll($user);
    }
}
