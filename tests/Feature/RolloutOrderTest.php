<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ChangeRequest;
use App\Models\EnvironmentFeature;
use App\Models\ScheduledChange;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Encendido por pasos (App\Services\RolloutOrder): un flag solo se enciende en Pruebas
 * si está encendido en Desarrollo, y en Producción si lo está en los dos. Apagar es libre.
 *
 * En el seeder, ai-search está encendido solo en Desarrollo, y dark-mode en Desarrollo
 * y Pruebas (al 50 %).
 *
 * Ejecutar con: php artisan test --filter=RolloutOrderTest
 */
class RolloutOrderTest extends TestCase
{
    use RefreshDatabase;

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

    /** El aviso (toast) que dejó la última acción: llega como dato flash de Inertia. */
    private function toast(): array
    {
        return $this->get('/flags?app=tienda')->viewData('page')['flash']['toast'] ?? $this->fail('No llegó el aviso');
    }

    /** Editar una celda como lo hace el diálogo: reservar y guardar. */
    private function edit(string $email, string $feature, string $env, bool $enabled, int $percentage = 100)
    {
        $user = $this->user($email);
        $version = $this->actingAs($user)->postJson("/flags/tienda/{$feature}/{$env}/lock")->assertOk()->json('state.version');

        return $this->actingAs($user)->patch("/flags/tienda/{$feature}/{$env}", [
            'enabled' => $enabled, 'percentage' => $percentage, 'roles' => [],
            'reason' => 'Prueba del orden', 'version' => $version,
        ]);
    }

    public function test_production_cannot_be_turned_on_before_staging(): void
    {
        // Ni siquiera el Admin.
        $this->edit('admin@example.com', 'ai-search', 'production', true)
            ->assertSessionHasErrors(['enabled' => 'Para encenderlo en Producción primero tiene que estar encendido en Pruebas.']);
        $this->assertFalse($this->state('ai-search', 'production')->enabled);
        $this->assertSame(0, AuditLog::where('result', AuditLog::RESULT_APPLIED)->where('created_at', '>', now()->subMinute())->count());

        // Con Pruebas encendido, ya se puede.
        $this->edit('admin@example.com', 'ai-search', 'staging', true)->assertSessionHasNoErrors();
        $this->edit('admin@example.com', 'ai-search', 'production', true, 10)->assertSessionHasNoErrors();
        $this->assertTrue($this->state('ai-search', 'production')->enabled);
    }

    public function test_staging_needs_development_and_the_message_lists_every_missing_environment(): void
    {
        $this->edit('admin@example.com', 'ai-search', 'development', false)->assertSessionHasNoErrors();

        $this->edit('developer@example.com', 'ai-search', 'staging', true)
            ->assertSessionHasErrors(['enabled' => 'Para encenderlo en Pruebas primero tiene que estar encendido en Desarrollo.']);
        $this->edit('admin@example.com', 'ai-search', 'production', true)
            ->assertSessionHasErrors(['enabled' => 'Para encenderlo en Producción primero tiene que estar encendido en Desarrollo y Pruebas.']);
    }

    public function test_turning_off_is_always_allowed_and_already_on_flags_can_still_be_adjusted(): void
    {
        // new-checkout está encendido en los tres: apagar Desarrollo no se bloquea...
        $this->edit('admin@example.com', 'new-checkout', 'development', false)->assertSessionHasNoErrors();
        $this->assertFalse($this->state('new-checkout', 'development')->enabled);

        // ...y Producción, que ya estaba encendido, puede cambiar su porcentaje.
        $this->edit('admin@example.com', 'new-checkout', 'production', true, 50)->assertSessionHasNoErrors();
        $this->assertSame(50, $this->state('new-checkout', 'production')->percentage);
    }

    public function test_bulk_switch_skips_the_flags_missing_an_earlier_environment(): void
    {
        $this->actingAs($this->user('admin@example.com'))->post('/flags/tienda/bulk/production', [
            'enabled' => true, 'features' => ['dark-mode', 'ai-search'], 'reason' => 'Encender todo',
        ]);
        $toast = $this->toast();
        $this->assertSame('warning', $toast['type']);
        $this->assertStringContainsString('Búsqueda con IA (falta encenderlo en Pruebas)', $toast['message']);

        $this->assertTrue($this->state('dark-mode', 'production')->enabled);
        $this->assertFalse($this->state('ai-search', 'production')->enabled);
    }

    public function test_every_environment_at_once_turns_them_on_in_order(): void
    {
        // Todo apagado primero.
        foreach (['development', 'staging', 'production'] as $env) {
            $this->state('ai-search', $env)->forceFill(['enabled' => false, 'percentage' => 0])->save();
        }

        // Marcar solo Producción: se salta.
        $this->actingAs($this->user('admin@example.com'))->post('/flags/tienda/ai-search/environments', [
            'enabled' => true, 'environments' => ['production'], 'reason' => 'Solo producción',
        ]);
        $this->assertFalse($this->state('ai-search', 'production')->enabled);

        // Los tres juntos (en cualquier orden en el formulario): se encienden.
        $this->actingAs($this->user('admin@example.com'))->post('/flags/tienda/ai-search/environments', [
            'enabled' => true, 'environments' => ['production', 'development', 'staging'], 'reason' => 'Lanzamiento',
        ]);
        $this->assertSame('success', $this->toast()['type']);

        foreach (['development', 'staging', 'production'] as $env) {
            $this->assertTrue($this->state('ai-search', $env)->enabled, $env);
        }
    }

    public function test_a_developer_cannot_propose_what_could_not_be_approved(): void
    {
        $this->actingAs($this->user('developer@example.com'))
            ->post('/flags/tienda/ai-search/production/propose', [
                'enabled' => true, 'percentage' => 100, 'roles' => [], 'reason' => 'Lanzamiento',
            ])
            ->assertSessionHasErrors('enabled');

        $this->assertSame(0, ChangeRequest::count());
    }

    public function test_an_approval_fails_if_the_earlier_environment_was_turned_off_meanwhile(): void
    {
        // Propuesta válida al enviarla (dark-mode encendido en Desarrollo y Pruebas)...
        $this->actingAs($this->user('developer@example.com'))
            ->post('/flags/tienda/dark-mode/production/propose', [
                'enabled' => true, 'percentage' => 100, 'roles' => [], 'reason' => 'Lanzamiento',
            ])->assertSessionHasNoErrors();

        // ...pero antes de aprobarla alguien apaga Pruebas.
        $this->edit('developer@example.com', 'dark-mode', 'staging', false)->assertSessionHasNoErrors();

        $proposal = ChangeRequest::firstOrFail();
        $this->actingAs($this->user('release@example.com'))->post("/approvals/{$proposal->id}/approve")
            ->assertSessionHasErrors('approve');

        $this->assertFalse($this->state('dark-mode', 'production')->enabled);
        $this->assertTrue($proposal->refresh()->isPending());
    }

    public function test_promotion_from_development_to_production_skipping_staging_is_blocked(): void
    {
        $this->actingAs($this->user('admin@example.com'))
            ->post('/promote/tienda/development/production', ['features' => ['ai-search'], 'reason' => 'Directo a producción'])
            ->assertSessionHasErrors('features');
        $this->assertFalse($this->state('ai-search', 'production')->enabled);

        // El Developer (que propone en producción) tampoco puede proponerlo.
        $this->actingAs($this->user('developer@example.com'))
            ->post('/promote/tienda/development/production', ['features' => ['ai-search'], 'reason' => 'Directo a producción'])
            ->assertSessionHasErrors('features');
        $this->assertSame(0, ChangeRequest::count());
    }

    public function test_a_blocked_scheduled_change_fails_instead_of_waiting(): void
    {
        $this->actingAs($this->user('admin@example.com'))
            ->post('/flags/tienda/ai-search/production/schedule', [
                'enabled' => true, 'run_at' => now()->addMinutes(5)->toIso8601String(), 'reason' => 'Lanzamiento programado',
            ])->assertSessionHasNoErrors();

        $this->travel(6)->minutes();
        $this->artisan('flags:run-scheduled')->assertSuccessful();

        $change = ScheduledChange::firstOrFail();
        $this->assertSame(ScheduledChange::STATUS_FAILED, $change->status);
        $this->assertStringContainsString('primero tiene que estar encendido en Pruebas', $change->result);
        $this->assertFalse($this->state('ai-search', 'production')->enabled);
    }

    public function test_scheduling_every_environment_at_the_same_time_applies_them_in_order(): void
    {
        $this->state('ai-search', 'development')->forceFill(['enabled' => false, 'percentage' => 0])->save();

        $this->actingAs($this->user('admin@example.com'))
            ->post('/flags/tienda/ai-search/environments/schedule', [
                'enabled' => true, 'environments' => ['production', 'staging', 'development'],
                'run_at' => now()->addMinutes(5)->toIso8601String(), 'reason' => 'Lanzamiento programado',
            ])->assertSessionHasNoErrors();

        $this->travel(6)->minutes();
        $this->artisan('flags:run-scheduled')->assertSuccessful();

        foreach (['development', 'staging', 'production'] as $env) {
            $this->assertTrue($this->state('ai-search', $env)->enabled, $env);
        }
    }

    public function test_reverting_a_turn_off_respects_the_order(): void
    {
        // dark-mode: se apaga Pruebas...
        $this->edit('admin@example.com', 'dark-mode', 'staging', false)->assertSessionHasNoErrors();
        // ...y Desarrollo. Volver atrás el apagado de Pruebas ya no se puede.
        $this->edit('admin@example.com', 'dark-mode', 'development', false)->assertSessionHasNoErrors();

        $log = AuditLog::whereRelation('environment', 'key', 'staging')
            ->whereRelation('feature', 'key', 'dark-mode')
            ->latest('id')->firstOrFail();

        $this->actingAs($this->user('admin@example.com'))
            ->post("/audit/{$log->id}/revert", ['reason' => 'Volver a encender'])
            ->assertSessionHasErrors(['reason' => 'Para encenderlo en Pruebas primero tiene que estar encendido en Desarrollo.']);
    }
}
