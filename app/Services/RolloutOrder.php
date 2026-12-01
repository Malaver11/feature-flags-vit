<?php

namespace App\Services;

use App\Exceptions\RolloutOrderException;
use App\Models\EnvironmentFeature;

/**
 * Encendido por pasos: un flag solo se puede ENCENDER en un ambiente si ya está
 * encendido en todos los anteriores (sort_order): Pruebas necesita Desarrollo, y
 * Producción, Desarrollo y Pruebas.
 *
 * - Solo cuenta pasar de apagado a encendido. Apagar nunca se bloquea (emergencias),
 *   y cambiar el porcentaje o los roles de algo ya encendido tampoco.
 * - "Encendido" = activo y con más de 0 % o con usuarios en la lista (al 0 % y sin
 *   lista no le llega a nadie; al 0 % con lista, a los beta testers).
 * - Nadie se lo salta, ni el Admin.
 *
 * Lo consultan todos los caminos que cambian un flag: Editar, los cambios masivos,
 * FlagChanger (aprobar, pasar entre ambientes, volver atrás, programados) y Proponer.
 */
class RolloutOrder
{
    /**
     * @param  array{enabled: bool, percentage: int, users?: list<string>}  $value
     */
    public static function isOn(array $value): bool
    {
        return $value['enabled'] && ($value['percentage'] > 0 || ($value['users'] ?? []) !== []);
    }

    /**
     * Nombres de los ambientes anteriores donde el flag sigue apagado
     * (vacío = el orden se cumple). Lee la base en ese momento: dentro de una
     * transacción ve lo que ya se cambió en ella (encender varios ambientes a la vez).
     *
     * @return array<int, string>
     */
    public static function missing(EnvironmentFeature $state): array
    {
        $state->loadMissing('environment');

        return EnvironmentFeature::with('environment')
            ->where('feature_id', $state->feature_id)
            ->whereRelation('environment', 'sort_order', '<', $state->environment->sort_order)
            ->get()
            ->reject(fn (EnvironmentFeature $earlier) => self::isOn([
                'enabled' => $earlier->enabled,
                'percentage' => $earlier->percentage,
                'users' => $earlier->users ?? [],
            ]))
            ->sortBy(fn (EnvironmentFeature $earlier) => $earlier->environment->sort_order)
            ->map(fn (EnvironmentFeature $earlier) => $earlier->environment->name)
            ->values()
            ->all();
    }

    /**
     * Mensaje del bloqueo, o null si el cambio se puede hacer.
     *
     * @param  array{enabled: bool, percentage: int, users?: list<string>}  $oldValue
     * @param  array{enabled: bool, percentage: int, users?: list<string>}  $newValue
     */
    public static function violation(EnvironmentFeature $state, array $oldValue, array $newValue): ?string
    {
        if (self::isOn($oldValue) || ! self::isOn($newValue)) {
            return null;
        }

        $missing = self::missing($state);
        if ($missing === []) {
            return null;
        }

        return "Para encenderlo en {$state->environment->name} primero tiene que estar encendido en "
            .self::list($missing).'.';
    }

    /**
     * @param  array{enabled: bool, percentage: int, users?: list<string>}  $oldValue
     * @param  array{enabled: bool, percentage: int, users?: list<string>}  $newValue
     *
     * @throws RolloutOrderException
     */
    public static function ensure(EnvironmentFeature $state, array $oldValue, array $newValue): void
    {
        $message = self::violation($state, $oldValue, $newValue);
        if ($message !== null) {
            throw new RolloutOrderException($message);
        }
    }

    /**
     * ['Desarrollo', 'Pruebas'] -> "Desarrollo y Pruebas".
     *
     * @param  array<int, string>  $names
     */
    private static function list(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? $last : implode(', ', $names)." y {$last}";
    }
}
