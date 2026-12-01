<?php

namespace Tests\Concerns;

use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * Helper para las pruebas: hace lo mismo que el navegador al editar un flag
 * (Fase 4): primero reserva (POST .../lock) y luego guarda con la versión
 * que devolvió la reserva.
 *
 * $data['app'] elige la aplicación del flag (por defecto, la tienda).
 */
trait EditsFlags
{
    protected function editFlag(User $user, string $feature, string $env, array $data): TestResponse
    {
        $app = $data['app'] ?? 'tienda';
        unset($data['app']);

        $lock = $this->actingAs($user)->postJson("/flags/{$app}/{$feature}/{$env}/lock");
        $version = $lock->json('state.version') ?? 1;

        return $this->actingAs($user)->patch(
            "/flags/{$app}/{$feature}/{$env}",
            $data + ['version' => $version],
        );
    }
}
