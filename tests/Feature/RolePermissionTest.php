<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Fase 2: verifica la matriz de permisos rol x ambiente.
 * Ejecutar con: php artisan test --filter=RolePermissionTest
 */
class RolePermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
    }

    /**
     * Cada fila: [email del usuario, ambiente, ¿puede editar?]
     * Un "DataProvider" ejecuta la misma prueba con cada combinación.
     */
    public static function permissionMatrix(): array
    {
        return [
            'admin → development' => ['admin@example.com', 'development', true],
            'admin → staging' => ['admin@example.com', 'staging', true],
            'admin → production' => ['admin@example.com', 'production', true],
            'developer → development' => ['developer@example.com', 'development', true],
            'developer → staging' => ['developer@example.com', 'staging', true],
            'developer → production' => ['developer@example.com', 'production', false],
            'release → development' => ['release@example.com', 'development', false],
            'release → staging' => ['release@example.com', 'staging', false],
            'release → production' => ['release@example.com', 'production', true],
            'viewer → development' => ['viewer@example.com', 'development', false],
            'viewer → staging' => ['viewer@example.com', 'staging', false],
            'viewer → production' => ['viewer@example.com', 'production', false],
        ];
    }

    #[DataProvider('permissionMatrix')]
    public function test_role_can_or_cannot_update_environment(string $email, string $env, bool $allowed): void
    {
        $user = User::where('email', $email)->first();

        // Reservar también exige permiso de edición.
        $lock = $this->actingAs($user)->postJson("/flags/tienda/dark-mode/{$env}/lock");
        $allowed ? $lock->assertOk() : $lock->assertForbidden();

        $response = $this->actingAs($user)->patch("/flags/tienda/dark-mode/{$env}", [
            'enabled' => true, 'percentage' => 10, 'reason' => 'Prueba de permisos',
            'version' => $lock->json('state.version') ?? 1,
        ]);

        // Permitido -> guarda y redirige sin errores. Prohibido -> 403 Forbidden.
        $allowed
            ? $response->assertRedirect()->assertSessionHasNoErrors()
            : $response->assertForbidden();
    }

    public function test_viewer_can_see_the_page_but_no_cell_is_editable(): void
    {
        $viewer = User::where('email', 'viewer@example.com')->first();

        $this->actingAs($viewer)
            ->get('/flags?app=tienda')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('role.value', 'viewer')
                ->where('flags.0.states.production.can_edit', false)
                ->where('flags.0.states.development.can_edit', false)
            );
    }

    public function test_new_registered_users_default_to_viewer(): void
    {
        $user = User::factory()->create(); // sin rol explícito

        $this->assertSame('viewer', $user->fresh()->role->value);
    }
}
