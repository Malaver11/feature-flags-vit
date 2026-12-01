<?php

namespace App\Enums;

/**
 * Roles del portal (Fase 2). Es un "enum respaldado por string" de PHP:
 * en la base de datos se guarda el texto ('developer') y en el código
 * trabajamos con Role::Developer, que es más seguro que comparar strings sueltos.
 *
 * Aquí vive la REGLA DE NEGOCIO de qué rol puede cambiar qué ambiente.
 * La Policy (app/Policies/EnvironmentFeaturePolicy.php) solo la consulta.
 */
enum Role: string
{
    case Admin = 'admin';
    case Developer = 'developer';
    case ReleaseManager = 'release_manager';
    case Viewer = 'viewer';

    /**
     * ¿Este rol puede modificar flags en el ambiente indicado?
     */
    public function canEditEnvironment(string $environmentKey): bool
    {
        // "match" es como un switch, pero devuelve un valor y es estricto (===).
        return match ($this) {
            self::Admin => true,                                                  // todo
            self::Developer => in_array($environmentKey, ['development', 'staging'], true),
            self::ReleaseManager => $environmentKey === 'production',
            self::Viewer => false,                                                // solo lectura
        };
    }

    /**
     * ¿Puede PROPONER cambios en un ambiente que no puede cambiar directamente?
     * El Developer en producción: lo aprueba quien sí puede (Release Manager o Admin).
     */
    public function canProposeEnvironment(string $environmentKey): bool
    {
        return $this === self::Developer && $environmentKey === 'production';
    }

    /**
     * Nombre legible para mostrar en la interfaz.
     */
    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Administrador',
            self::Developer => 'Developer',
            self::ReleaseManager => 'Release Manager',
            self::Viewer => 'Solo lectura',
        };
    }
}
