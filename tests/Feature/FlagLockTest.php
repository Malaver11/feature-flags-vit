<?php

namespace Tests\Feature;

use App\Models\EnvironmentFeature;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Fase 4: reserva de edición (bloqueo) y control de versión.
 * Ejecutar con: php artisan test --filter=FlagLockTest
 */
class FlagLockTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $developer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);

        // Ambos pueden editar "staging", así que compiten por el mismo flag.
        $this->admin = User::where('email', 'admin@example.com')->first();
        $this->developer = User::where('email', 'developer@example.com')->first();
    }

    private function state(): EnvironmentFeature
    {
        return EnvironmentFeature::whereRelation('feature', 'key', 'dark-mode')
            ->whereRelation('environment', 'key', 'staging')
            ->first();
    }

    private function save(User $user, int $version, int $percentage = 10)
    {
        return $this->actingAs($user)->patch('/flags/tienda/dark-mode/staging', [
            'enabled' => true, 'percentage' => $percentage, 'reason' => 'Prueba de bloqueo', 'version' => $version,
        ]);
    }

    public function test_first_user_gets_the_lock_and_second_sees_who_has_it(): void
    {
        $this->actingAs($this->admin)->postJson('/flags/tienda/dark-mode/staging/lock')
            ->assertOk()
            ->assertJsonPath('lock.mine', true)
            ->assertJsonPath('state.version', 1);

        $this->actingAs($this->developer)->postJson('/flags/tienda/dark-mode/staging/lock')
            ->assertStatus(409)
            ->assertJsonPath('lock.by', 'Ana Admin')
            ->assertJsonPath('lock.mine', false);
    }

    public function test_lock_expires_after_five_minutes(): void
    {
        $this->actingAs($this->admin)->postJson('/flags/tienda/dark-mode/staging/lock')->assertOk();

        // travel() adelanta el reloj de Laravel dentro de la prueba.
        $this->travel(6)->minutes();

        $this->actingAs($this->developer)->postJson('/flags/tienda/dark-mode/staging/lock')
            ->assertOk()
            ->assertJsonPath('lock.mine', true);
    }

    public function test_cancel_releases_the_lock(): void
    {
        $this->actingAs($this->admin)->postJson('/flags/tienda/dark-mode/staging/lock')->assertOk();
        $this->actingAs($this->admin)->deleteJson('/flags/tienda/dark-mode/staging/lock')->assertNoContent();

        $this->assertNull($this->state()->locked_by);
        $this->actingAs($this->developer)->postJson('/flags/tienda/dark-mode/staging/lock')->assertOk();
    }

    public function test_a_user_cannot_release_someone_elses_lock(): void
    {
        $this->actingAs($this->admin)->postJson('/flags/tienda/dark-mode/staging/lock')->assertOk();
        $this->actingAs($this->developer)->deleteJson('/flags/tienda/dark-mode/staging/lock');

        $this->assertSame($this->admin->id, $this->state()->locked_by);
    }

    public function test_saving_without_the_lock_is_rejected(): void
    {
        $this->save($this->admin, version: 1)->assertSessionHasErrors('version');
        $this->assertSame(50, $this->state()->percentage); // sin cambios (seeder)
    }

    public function test_saving_increments_version_and_releases_the_lock(): void
    {
        $this->actingAs($this->admin)->postJson('/flags/tienda/dark-mode/staging/lock')->assertOk();
        $this->save($this->admin, version: 1)->assertSessionHasNoErrors();

        $state = $this->state();
        $this->assertSame(2, $state->version);
        $this->assertSame(10, $state->percentage);
        $this->assertNull($state->locked_by);
    }

    public function test_stale_version_is_rejected(): void
    {
        // El developer abre el flag (v1), la reserva vence, el admin lo toma y guarda (-> v2).
        $this->actingAs($this->developer)->postJson('/flags/tienda/dark-mode/staging/lock')->assertOk();
        $this->travel(6)->minutes();
        $this->actingAs($this->admin)->postJson('/flags/tienda/dark-mode/staging/lock')->assertOk();
        $this->save($this->admin, version: 1, percentage: 20)->assertSessionHasNoErrors();

        // El developer vuelve a reservar, pero intenta guardar con la versión vieja (v1).
        $this->actingAs($this->developer)->postJson('/flags/tienda/dark-mode/staging/lock')->assertOk();
        $this->save($this->developer, version: 1, percentage: 99)->assertSessionHasErrors('version');

        $this->assertSame(20, $this->state()->percentage); // ganó el guardado del admin
    }

    public function test_expired_lock_cannot_be_used_to_save(): void
    {
        $this->actingAs($this->admin)->postJson('/flags/tienda/dark-mode/staging/lock')->assertOk();
        $this->travel(6)->minutes();

        $this->save($this->admin, version: 1)->assertSessionHasErrors('version');
    }
}
