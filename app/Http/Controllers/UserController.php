<?php

namespace App\Http\Controllers;

use App\Concerns\ProfileValidationRules;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\UserInvited;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Página "Usuarios" (solo Admin). El registro público está cerrado: los usuarios
 * los crea un Admin con su rol, y cada uno elige su contraseña con el enlace
 * que le llega por correo (el mismo del restablecimiento de contraseña).
 */
class UserController extends Controller
{
    use ProfileValidationRules;

    /**
     * GET /users
     */
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', User::class);

        $users = User::orderByRaw('deactivated_at is not null') // los desactivados al final
            ->orderBy('name')
            ->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->value,
                // Sin email verificado = todavía no ha elegido su contraseña.
                'pending' => $user->email_verified_at === null,
                'deactivated' => $user->deactivated_at !== null,
                'two_factor' => $user->two_factor_confirmed_at !== null,
                'created_at' => $user->created_at?->format('Y-m-d'),
                'can_update' => $request->user()->can('update', $user),
            ]);

        return Inertia::render('users/Index', [
            'users' => $users,
            'roles' => collect(Role::cases())->map(fn (Role $role) => [
                'value' => $role->value,
                'label' => $role->label(),
            ]),
        ]);
    }

    /**
     * POST /users
     * Crea el usuario sin contraseña conocida y le envía la invitación.
     */
    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', User::class);

        $data = $request->validate([
            ...$this->profileRules(),
            'role' => ['required', Rule::enum(Role::class)],
        ], [
            'email.unique' => 'Ya existe un usuario con ese email.',
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            // Nadie la conoce: el usuario pone la suya con el enlace.
            'password' => Str::random(64),
        ]);
        // "role" no es fillable (ver User): se asigna a propósito, aquí.
        $user->forceFill(['role' => $data['role']])->save();

        return $this->invite($request, $user, "\"{$user->name}\" creado. Se le envió el enlace para elegir su contraseña.");
    }

    /**
     * POST /users/{user}/invite
     * Reenvía el enlace (caduca a los 60 minutos).
     */
    public function resendInvite(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('update', $user);

        return $this->invite($request, $user, "Enlace reenviado a {$user->email}.");
    }

    /**
     * PATCH /users/{user}
     */
    public function update(Request $request, User $user): RedirectResponse
    {
        Gate::authorize('update', $user);

        $data = $request->validate([
            'role' => ['required', Rule::enum(Role::class)],
        ]);

        $user->forceFill(['role' => $data['role']])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => "\"{$user->name}\" ahora es {$user->role->label()}."]);

        return back();
    }

    /**
     * POST /users/{user}/deactivate
     * No puede entrar más y se cierran sus sesiones abiertas. Su historial se conserva.
     */
    public function deactivate(User $user): RedirectResponse
    {
        Gate::authorize('update', $user);

        $user->forceFill(['deactivated_at' => now()])->save();
        DB::table('sessions')->where('user_id', $user->id)->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => "\"{$user->name}\" desactivado."]);

        return back();
    }

    /**
     * POST /users/{user}/activate
     */
    public function activate(User $user): RedirectResponse
    {
        Gate::authorize('update', $user);

        $user->forceFill(['deactivated_at' => null])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => "\"{$user->name}\" activado de nuevo."]);

        return back();
    }

    /**
     * DELETE /users/{user}
     * Solo si no tiene historial: el historial no se puede tocar y apunta al usuario.
     */
    public function destroy(User $user): RedirectResponse
    {
        Gate::authorize('delete', $user);

        if (AuditLog::where('user_id', $user->id)->exists()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => "\"{$user->name}\" tiene cambios en el historial: desactívalo en vez de eliminarlo."]);

            return back();
        }

        $user->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => "\"{$user->name}\" eliminado."]);

        return back();
    }

    /**
     * Envía el correo y además muestra el enlace al Admin una sola vez, por si el
     * correo no llega (en local MAIL_MAILER=log solo lo escribe en el log).
     */
    private function invite(Request $request, User $user, string $message): RedirectResponse
    {
        $url = route('password.reset', [
            'token' => Password::broker()->createToken($user),
            'email' => $user->email,
        ]);

        $user->notify(new UserInvited($url, $request->user()->name));

        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);
        Inertia::flash('inviteLink', ['name' => $user->name, 'url' => $url]);

        return back();
    }
}
