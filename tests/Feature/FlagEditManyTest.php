<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\EnvironmentFeature;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\EditsFlags;
use Tests\TestCase;

/**
 * "Editar" de una fila (un flag en varios ambientes) o de una columna (varios flags en
 * un ambiente): el mismo encendido, porcentaje y roles en todas las celdas elegidas,
 * con las reglas de Editar (permisos, encendido por pasos, historial por celda).
 *
 * Ejecutar con: php artisan test --filter=FlagEditManyTest
 */
class FlagEditManyTest extends TestCase
{
    use EditsFlags, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function state(string $feature, string $env): EnvironmentFeature
    {
        return EnvironmentFeature::whereRelation('feature', 'key', $feature)
            ->whereRelation('environment', 'key', $env)
            ->firstOrFail();
    }

    /** @param  array<string, mixed>  $data */
    private function editMany(string $email, array $data)
    {
        return $this->actingAs($this->user($email))->post('/flags/tienda/edit-many', $data + [
            'enabled' => true, 'percentage' => 100, 'roles_mode' => 'all', 'roles' => [],
            'reason' => 'Ajuste en grupo',
        ]);
    }

    public function test_a_row_sets_the_same_value_in_several_environments_and_keeps_each_user_list(): void
    {
        $this->editFlag($this->user('admin@example.com'), 'module-products', 'development', [
            'enabled' => true, 'percentage' => 100, 'roles' => [], 'users' => '7', 'reason' => 'Lista del usuario 7',
        ])->assertSessionHasNoErrors();

        $this->editMany('admin@example.com', [
            'features' => ['module-products'],
            'environments' => ['development', 'staging'],
            'percentage' => 40,
            'roles_mode' => 'except', 'roles' => ['viewer'], // apagado para Consulta
        ])->assertSessionHasNoErrors();

        foreach (['development', 'staging'] as $env) {
            $state = $this->state('module-products', $env);
            $this->assertTrue($state->enabled);
            $this->assertSame(40, $state->percentage);
            $this->assertSame(['admin', 'seller'], $state->roles);
        }
        $this->assertSame(['7'], $this->state('module-products', 'development')->users); // no se toca
        $this->assertSame(100, $this->state('module-products', 'production')->percentage); // no marcado

        $this->assertSame(2, AuditLog::where('reason', 'Edición en grupo: Ajuste en grupo')->count());
    }

    public function test_a_column_edits_several_flags_of_one_environment(): void
    {
        $this->editMany('developer@example.com', [
            'features' => ['dark-mode', 'ai-search', 'new-checkout'],
            'environments' => ['development'],
            'percentage' => 30,
            'roles_mode' => 'only', 'roles' => ['admin'],
        ])->assertSessionHasNoErrors();

        foreach (['dark-mode', 'ai-search', 'new-checkout'] as $feature) {
            $state = $this->state($feature, 'development');
            $this->assertTrue($state->enabled);
            $this->assertSame(30, $state->percentage);
            $this->assertSame(['admin'], $state->roles);
        }
    }

    public function test_turning_on_in_every_environment_follows_the_rollout_order(): void
    {
        $all = ['development', 'staging', 'production'];

        $this->editMany('admin@example.com', ['features' => ['ai-search'], 'environments' => $all, 'enabled' => false])
            ->assertSessionHasNoErrors();
        $this->editMany('admin@example.com', ['features' => ['ai-search'], 'environments' => $all, 'percentage' => 20])
            ->assertSessionHasNoErrors();

        foreach ($all as $env) {
            $this->assertTrue($this->state('ai-search', $env)->enabled, $env);
        }
    }

    public function test_cells_that_cannot_be_turned_on_yet_are_skipped(): void
    {
        $this->editMany('admin@example.com', [
            'features' => ['ai-search'], 'environments' => ['development', 'staging', 'production'], 'enabled' => false,
        ])->assertSessionHasNoErrors();

        // Encender solo en Producción: falta Desarrollo y Pruebas.
        $this->editMany('admin@example.com', ['features' => ['ai-search'], 'environments' => ['production']])
            ->assertSessionHasNoErrors();

        $this->assertFalse($this->state('ai-search', 'production')->enabled);
    }

    public function test_a_role_that_cannot_change_an_environment_changes_nothing(): void
    {
        $denied = AuditLog::where('result', AuditLog::RESULT_DENIED)->count();

        $this->editMany('developer@example.com', [
            'features' => ['module-products'], 'environments' => ['development', 'production'], 'percentage' => 10,
        ])->assertForbidden();

        $this->assertSame(100, $this->state('module-products', 'development')->percentage);
        $this->assertSame($denied + 1, AuditLog::where('result', AuditLog::RESULT_DENIED)->count());
    }

    public function test_it_needs_a_reason_and_rejects_marking_every_role_off(): void
    {
        $this->editMany('admin@example.com', [
            'features' => ['module-products'], 'environments' => ['development'], 'reason' => '',
        ])->assertSessionHasErrors('reason');

        $this->editMany('admin@example.com', [
            'features' => ['module-products'], 'environments' => ['development'],
            'roles_mode' => 'except', 'roles' => ['admin', 'seller', 'viewer'],
        ])->assertSessionHasErrors('roles');
    }
}
