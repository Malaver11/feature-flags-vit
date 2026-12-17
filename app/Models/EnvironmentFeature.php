<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Modelo para la tabla pivote "environment_feature".
 *
 * Cada fila = "el flag X en el ambiente Y está encendido/apagado al Z%".
 * Lo convertimos en un modelo propio (en vez de usar solo ->pivot) porque
 * tiene lógica propia: permisos (Fase 2), auditoría (Fase 3) y bloqueos (Fase 4).
 *
 * @property int $id
 * @property int $environment_id
 * @property int $feature_id
 * @property bool $enabled
 * @property int $percentage
 * @property list<string>|null $roles
 * @property list<string>|null $users
 * @property list<string>|null $users_off
 * @property int|null $locked_by
 * @property Carbon|null $locked_until
 * @property int $version
 */
class EnvironmentFeature extends Pivot
{
    /** Duración de una reserva de edición (Fase 4). */
    public const LOCK_MINUTES = 5;

    /** Usuarios concretos por flag y ambiente, como mucho. */
    public const MAX_USERS = 100;

    protected $table = 'environment_feature';

    // Las pivotes por defecto no tienen "id" autoincremental; la nuestra sí.
    public $incrementing = true;

    // locked_by, locked_until y version NO son fillable: solo se cambian con
    // los UPDATE atómicos de abajo, nunca desde datos de un formulario.
    protected $fillable = ['environment_id', 'feature_id', 'enabled', 'percentage', 'roles', 'users', 'users_off'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'percentage' => 'integer',
            'roles' => 'array', // ["admin", "seller"]; null o [] = todos los roles
            'users' => 'array', // ["2", "beto@example.com"]; null o [] = nadie en especial
            'users_off' => 'array', // ["3"]: a estos se les apaga; null o [] = a nadie
            'locked_by' => 'integer',
            'locked_until' => 'datetime',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<Feature, $this> */
    public function feature(): BelongsTo
    {
        return $this->belongsTo(Feature::class);
    }

    /**
     * Como feature(), pero también si el flag está eliminado: para mostrar propuestas
     * antiguas. (feature() no lo incluye a propósito: así la API deja de enviarlo.)
     *
     * @return BelongsTo<Feature, $this>
     */
    public function featureWithTrashed(): BelongsTo
    {
        return $this->belongsTo(Feature::class, 'feature_id')->withTrashed();
    }

    /** @return BelongsTo<Environment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /**
     * Cambios programados de esta fila.
     *
     * @return HasMany<ScheduledChange, $this>
     */
    public function scheduledChanges(): HasMany
    {
        // La llave va explícita: un Pivot no la deduce de su nombre.
        return $this->hasMany(ScheduledChange::class, 'environment_feature_id');
    }

    /**
     * "Foto" del estado actual, la que se guarda en el historial.
     *
     * @return array{enabled: bool, percentage: int, roles: list<string>, users: list<string>, users_off: list<string>}
     */
    public function snapshot(Application $application): array
    {
        return self::normalizeValue([
            'enabled' => $this->enabled,
            'percentage' => $this->percentage,
            'roles' => $this->roles ?? [],
            'users' => $this->users ?? [],
            'users_off' => $this->users_off ?? [],
        ], $application);
    }

    /**
     * Un valor (del historial, de una propuesta o de un formulario) con la misma forma
     * y orden que snapshot(), para poder compararlos con ===. Los guardados antes de
     * existir los roles o los usuarios no los traen: cuentan como vacíos.
     *
     * @param  array<string, mixed>  $value
     * @return array{enabled: bool, percentage: int, roles: list<string>, users: list<string>, users_off: list<string>}
     */
    public static function normalizeValue(array $value, Application $application): array
    {
        return [
            'enabled' => (bool) ($value['enabled'] ?? false),
            'percentage' => (int) ($value['percentage'] ?? 0),
            'roles' => $application->normalizeRoles((array) ($value['roles'] ?? [])),
            'users' => self::normalizeUsers((array) ($value['users'] ?? [])),
            'users_off' => self::normalizeUsers((array) ($value['users_off'] ?? [])),
        ];
    }

    /**
     * Lista de usuarios sin espacios, sin repetir y ordenada (["5", "2"] y ["2", "5"]
     * son lo mismo). Los emails, en minúsculas.
     *
     * @param  array<mixed>  $users
     * @return list<string>
     */
    public static function normalizeUsers(array $users): array
    {
        $clean = [];
        foreach ($users as $user) {
            if (! is_string($user) && ! is_int($user)) {
                continue;
            }
            $user = trim((string) $user);
            if ($user === '') {
                continue;
            }
            $clean[] = str_contains($user, '@') ? mb_strtolower($user) : $user;
        }

        $clean = array_values(array_unique($clean));
        sort($clean, SORT_NATURAL);

        return $clean;
    }

    /**
     * Lo que se escribe en el formulario ("2, 7\nbeto@example.com") como lista.
     * Se separa por comas, punto y coma, espacios o saltos de línea.
     *
     * @return list<string>
     *
     * @throws ValidationException
     */
    public static function usersFromForm(?string $text, string $field = 'users'): array
    {
        $users = self::normalizeUsers(preg_split('/[\s,;]+/', (string) $text) ?: []);

        if (count($users) > self::MAX_USERS) {
            throw ValidationException::withMessages([
                $field => 'Como mucho '.self::MAX_USERS.' usuarios por ambiente (hay '.count($users).').',
            ]);
        }

        $tooLong = array_filter($users, fn (string $user) => mb_strlen($user) > 100);
        if ($tooLong !== []) {
            throw ValidationException::withMessages([$field => 'Cada usuario puede tener como mucho 100 caracteres.']);
        }

        return $users;
    }

    /**
     * El interruptor por usuario del formulario: "users" (encendido para ellos) y
     * "users_off" (apagado para ellos), cada uno como texto. Alguien no puede estar
     * en las dos a la vez.
     *
     * @param  array<string, mixed>  $data
     * @return array{users: list<string>, users_off: list<string>}
     *
     * @throws ValidationException
     */
    public static function userListsFromForm(array $data): array
    {
        $on = self::usersFromForm(isset($data['users']) ? (string) $data['users'] : null);
        $off = self::usersFromForm(isset($data['users_off']) ? (string) $data['users_off'] : null, 'users');

        if ($both = array_values(array_intersect($on, $off))) {
            throw ValidationException::withMessages([
                'users' => 'Un usuario no puede estar encendido y apagado a la vez: '.implode(', ', $both).'.',
            ]);
        }

        return ['users' => $on, 'users_off' => $off];
    }

    /**
     * El usuario que tiene la reserva.
     *
     * @return BelongsTo<User, $this>
     */
    public function lockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }

    /** ¿Hay una reserva vigente (no vencida)? */
    public function isLocked(): bool
    {
        return $this->locked_by !== null && $this->locked_until?->isFuture();
    }

    /** ¿La reserva vigente es de este usuario? */
    public function isLockedBy(User $user): bool
    {
        return $this->isLocked() && $this->locked_by === $user->id;
    }

    /**
     * Intenta reservar la fila para $user con UN SOLO UPDATE atómico.
     *
     * El truco está en el WHERE: la fila solo se actualiza si está libre,
     * vencida o ya es mía. La base de datos ejecuta cada UPDATE completo antes
     * de pasar al siguiente, así que si dos personas pulsan "Editar" al mismo
     * tiempo, solo UNA consigue que el UPDATE afecte la fila (como dos personas
     * reservando el mismo asiento: solo una lo obtiene).
     *
     * Hacerlo en dos pasos (primero SELECT "¿está libre?" y luego UPDATE) sería
     * un error: entre ambos pasos otro usuario podría colarse.
     *
     * @return bool true si la reserva es nuestra
     */
    public function acquireLock(User $user): bool
    {
        $affected = static::query()
            ->whereKey($this->id)
            ->where(function ($q) use ($user) {
                $q->whereNull('locked_by')                 // libre
                    ->orWhere('locked_until', '<', now())   // reserva vencida
                    ->orWhere('locked_by', $user->id);      // ya era mía (renovar)
            })
            ->update([
                'locked_by' => $user->id,
                'locked_until' => now()->addMinutes(self::LOCK_MINUTES),
            ]);

        $this->refresh(); // recargamos para ver quién quedó con la reserva

        return $affected === 1;
    }

    /**
     * Libera la reserva, pero solo si es de $user (nadie libera la reserva ajena).
     */
    public function releaseLock(User $user): void
    {
        static::query()
            ->whereKey($this->id)
            ->where('locked_by', $user->id)
            ->update(['locked_by' => null, 'locked_until' => null]);
    }
}
