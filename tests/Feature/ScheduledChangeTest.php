<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Environment;
use App\Models\EnvironmentFeature;
use App\Models\ScheduledChange;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Cambios programados: se programan con el permiso de editar ese ambiente y
 * los aplica "php artisan flags:run-scheduled" cuando llega su hora.
 */
class ScheduledChangeTest extends TestCase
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

    /** Programa apagar new-checkout en producción (está ON al 25 %) dentro de una hora. */
    private function scheduleOff(string $as = 'release@example.com'): ScheduledChange
    {
        $this->actingAs($this->user($as))
            ->post('/flags/tienda/new-checkout/production/schedule', [
                'enabled' => false,
                'run_at' => now()->addHour()->toIso8601String(),
                'reason' => 'Fin de la campaña',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        return ScheduledChange::latest('id')->firstOrFail();
    }

    public function test_it_is_applied_when_its_time_comes(): void
    {
        $change = $this->scheduleOff();

        // Todavía no es la hora: no pasa nada.
        $this->artisan('flags:run-scheduled')->assertSuccessful();
        $this->assertTrue($this->state('new-checkout', 'production')->enabled);

        $this->travel(61)->minutes();
        $this->artisan('flags:run-scheduled')->assertSuccessful();

        $this->assertFalse($this->state('new-checkout', 'production')->enabled);
        $change->refresh();
        $this->assertSame(ScheduledChange::STATUS_APPLIED, $change->status);

        $log = AuditLog::findOrFail($change->audit_log_id);
        $this->assertSame($this->user('release@example.com')->id, $log->user_id);
        $this->assertSame('Programado: Fin de la campaña', $log->reason);

        // Ya aplicado: no se vuelve a aplicar.
        $this->artisan('flags:run-scheduled');
        $this->assertSame(1, AuditLog::where('reason', 'like', 'Programado:%')->count());
    }

    public function test_turning_on_a_flag_at_zero_percent_leaves_it_at_100(): void
    {
        $state = $this->state('dark-mode', 'staging');
        $state->forceFill(['enabled' => false, 'percentage' => 0])->save();

        $this->actingAs($this->user('developer@example.com'))
            ->post('/flags/tienda/dark-mode/staging/schedule', [
                'enabled' => true,
                'run_at' => now()->addMinutes(5)->toIso8601String(),
                'reason' => 'Lanzamiento',
            ])->assertSessionHasNoErrors();

        $this->travel(6)->minutes();
        $this->artisan('flags:run-scheduled');

        $state->refresh();
        $this->assertTrue($state->enabled);
        $this->assertSame(100, $state->percentage);
    }

    public function test_the_flags_page_shows_pending_changes(): void
    {
        $change = $this->scheduleOff();

        $this->actingAs($this->user('viewer@example.com'))->get('/flags?app=tienda')
            ->assertInertia(fn (Assert $page) => $page->where(
                'flags.'.$this->flagIndex('new-checkout').'.states.production.scheduled.0.id', $change->id,
            ));
    }

    public function test_only_who_can_edit_that_environment_schedules(): void
    {
        $this->actingAs($this->user('developer@example.com'))
            ->post('/flags/tienda/new-checkout/production/schedule', [
                'enabled' => false,
                'run_at' => now()->addHour()->toIso8601String(),
                'reason' => 'Fin de la campaña',
            ])
            ->assertForbidden();

        $this->assertSame(0, ScheduledChange::count());
        $this->assertSame(AuditLog::RESULT_DENIED, AuditLog::latest('id')->first()->result);
    }

    public function test_the_time_must_be_in_the_future(): void
    {
        $this->actingAs($this->user('release@example.com'))
            ->post('/flags/tienda/new-checkout/production/schedule', [
                'enabled' => false,
                'run_at' => now()->subMinute()->toIso8601String(),
                'reason' => 'Fin de la campaña',
            ])
            ->assertSessionHasErrors('run_at');
    }

    public function test_a_cancelled_change_is_not_applied(): void
    {
        $change = $this->scheduleOff();

        $this->actingAs($this->user('developer@example.com'))->delete("/scheduled-changes/{$change->id}")->assertForbidden();
        $this->actingAs($this->user('admin@example.com'))->delete("/scheduled-changes/{$change->id}")->assertRedirect();

        $this->travel(2)->hours();
        $this->artisan('flags:run-scheduled');

        $this->assertTrue($this->state('new-checkout', 'production')->enabled);
        $this->assertSame(ScheduledChange::STATUS_CANCELLED, $change->fresh()->status);
    }

    public function test_it_fails_if_whoever_scheduled_it_lost_the_permission(): void
    {
        $change = $this->scheduleOff();
        $this->user('release@example.com')->forceFill(['role' => Role::Viewer])->save();

        $this->travel(2)->hours();
        $this->artisan('flags:run-scheduled');

        $this->assertTrue($this->state('new-checkout', 'production')->enabled);
        $change->refresh();
        $this->assertSame(ScheduledChange::STATUS_FAILED, $change->status);
        $this->assertSame(AuditLog::RESULT_DENIED, AuditLog::findOrFail($change->audit_log_id)->result);
    }

    public function test_it_waits_while_someone_is_editing_the_flag(): void
    {
        $change = $this->scheduleOff();
        $this->travel(2)->hours();
        $this->actingAs($this->user('admin@example.com'))->postJson('/flags/tienda/new-checkout/production/lock')->assertOk();

        $this->artisan('flags:run-scheduled');
        $this->assertSame(ScheduledChange::STATUS_PENDING, $change->fresh()->status);
        $this->assertTrue($this->state('new-checkout', 'production')->enabled);

        // La reserva dura 5 minutos: al vencer, se aplica.
        $this->travel(6)->minutes();
        $this->artisan('flags:run-scheduled');
        $this->assertSame(ScheduledChange::STATUS_APPLIED, $change->fresh()->status);
    }

    public function test_a_window_creates_both_changes_and_cancelling_one_cancels_both(): void
    {
        $this->actingAs($this->user('release@example.com'))
            ->post('/flags/tienda/module-orders/production/schedule', [
                'enabled' => false,
                'run_at' => now()->addHour()->toIso8601String(),
                'until' => now()->addHours(5)->toIso8601String(),
                'reason' => 'Mantenimiento de pedidos',
            ])
            ->assertSessionHasNoErrors();

        [$off, $on] = ScheduledChange::orderBy('run_at')->get();
        $this->assertFalse($off->enabled);
        $this->assertTrue($on->enabled);
        $this->assertSame($on->id, $off->paired_id);
        $this->assertSame($off->id, $on->paired_id);

        // Se apaga a la hora y vuelve al terminar el horario.
        $this->travel(61)->minutes();
        $this->artisan('flags:run-scheduled');
        $this->assertFalse($this->state('module-orders', 'production')->enabled);
        $this->travel(4)->hours();
        $this->artisan('flags:run-scheduled');
        $this->assertTrue($this->state('module-orders', 'production')->enabled);

        // Otro horario, cancelado desde su segundo cambio.
        $this->actingAs($this->user('release@example.com'))
            ->post('/flags/tienda/module-orders/production/schedule', [
                'enabled' => false,
                'run_at' => now()->addHour()->toIso8601String(),
                'until' => now()->addHours(2)->toIso8601String(),
                'reason' => 'Otro mantenimiento',
            ]);
        $second = ScheduledChange::latest('id')->firstOrFail();
        $this->actingAs($this->user('release@example.com'))->delete("/scheduled-changes/{$second->id}");

        $this->assertSame(0, ScheduledChange::where('status', ScheduledChange::STATUS_PENDING)->count());
    }

    public function test_until_must_be_after_the_start(): void
    {
        $this->actingAs($this->user('release@example.com'))
            ->post('/flags/tienda/module-orders/production/schedule', [
                'enabled' => false,
                'run_at' => now()->addHours(2)->toIso8601String(),
                'until' => now()->addHour()->toIso8601String(),
                'reason' => 'Mantenimiento',
            ])
            ->assertSessionHasErrors('until');
    }

    public function test_the_api_announces_a_window_with_notice(): void
    {
        $token = Application::where('key', 'tienda')->firstOrFail()->issueToken(Environment::where('key', 'production')->firstOrFail());
        $api = fn () => $this->getJson('/api/flags/production?user=1', ['Authorization' => "Bearer {$token}"]);

        // Sin aviso: la API no dice nada.
        $this->actingAs($this->user('release@example.com'))
            ->post('/flags/tienda/new-checkout/production/schedule', [
                'enabled' => false,
                'run_at' => now()->addHours(3)->toIso8601String(),
                'reason' => 'Sin avisar',
            ]);
        $api()->assertJsonPath('notices', []);

        $offAt = now()->addDay()->startOfMinute();
        $this->actingAs($this->user('release@example.com'))
            ->post('/flags/tienda/module-orders/production/schedule', [
                'enabled' => false,
                'run_at' => $offAt->toIso8601String(),
                'until' => $offAt->copy()->addHours(4)->toIso8601String(),
                'notice_hours' => 24,
                'reason' => 'Mantenimiento de pedidos',
            ])
            ->assertSessionHasNoErrors();

        $api()->assertJsonPath('notices.module-orders', [
            'name' => 'Módulo Pedidos',
            'notice_from' => $offAt->copy()->subDay()->toIso8601String(),
            'off_from' => $offAt->toIso8601String(),
            'back_at' => $offAt->copy()->addHours(4)->toIso8601String(),
        ]);

        // Durante el corte: ya no hay "se apaga", solo cuándo vuelve.
        $this->travelTo($offAt->copy()->addMinute());
        $this->artisan('flags:run-scheduled');
        $api()
            ->assertJsonPath('flags.module-orders', false)
            ->assertJsonPath('notices.module-orders.off_from', null)
            ->assertJsonPath('notices.module-orders.back_at', $offAt->copy()->addHours(4)->toIso8601String());

        // Al volver, el aviso desaparece.
        $this->travelTo($offAt->copy()->addHours(4)->addMinute());
        $this->artisan('flags:run-scheduled');
        $api()->assertJsonPath('flags.module-orders', true)->assertJsonPath('notices', []);
    }

    public function test_a_whole_environment_can_be_scheduled_and_cancelled_as_a_group(): void
    {
        $modules = ['module-products', 'module-customers', 'module-orders'];

        $this->actingAs($this->user('release@example.com'))
            ->post('/flags/tienda/bulk/production/schedule', [
                'enabled' => false,
                'features' => $modules,
                'run_at' => now()->addHour()->toIso8601String(),
                'until' => now()->addHours(3)->toIso8601String(),
                'notice_hours' => 24,
                'reason' => 'Mantenimiento general',
            ])
            ->assertSessionHasNoErrors();

        // Dos cambios (apagar y volver) por módulo, todos del mismo grupo.
        $this->assertSame(6, ScheduledChange::pending()->count());
        $this->assertSame(1, ScheduledChange::distinct()->count('batch_id'));

        $this->actingAs($this->user('viewer@example.com'))->get('/flags?app=tienda')
            ->assertInertia(fn (Assert $page) => $page->where(
                'flags.'.$this->flagIndex('module-orders').'.states.production.scheduled.0.group_size', 3,
            ));

        // Cancelar solo uno: se van sus dos cambios, los demás siguen.
        $one = ScheduledChange::whereRelation('state.feature', 'key', 'module-orders')->orderBy('run_at')->firstOrFail();
        $this->actingAs($this->user('release@example.com'))->delete("/scheduled-changes/{$one->id}")->assertRedirect();
        $this->assertSame(4, ScheduledChange::pending()->count());

        // Cancelar el grupo: todos los demás.
        $other = ScheduledChange::pending()->firstOrFail();
        $this->actingAs($this->user('release@example.com'))->delete("/scheduled-changes/{$other->id}", ['group' => true]);
        $this->assertSame(0, ScheduledChange::pending()->count());
    }

    public function test_a_flag_can_be_scheduled_in_several_environments(): void
    {
        $this->actingAs($this->user('developer@example.com'))
            ->post('/flags/tienda/new-checkout/environments/schedule', [
                'enabled' => false,
                'environments' => ['development', 'staging'],
                'run_at' => now()->addHour()->toIso8601String(),
                'reason' => 'Se retira el checkout nuevo',
            ])
            ->assertSessionHasNoErrors();

        $this->travel(2)->hours();
        $this->artisan('flags:run-scheduled');

        $this->assertFalse($this->state('new-checkout', 'development')->enabled);
        $this->assertFalse($this->state('new-checkout', 'staging')->enabled);
        $this->assertTrue($this->state('new-checkout', 'production')->enabled);
    }

    public function test_a_group_is_not_scheduled_if_one_environment_is_not_allowed(): void
    {
        $this->actingAs($this->user('developer@example.com'))
            ->post('/flags/tienda/new-checkout/environments/schedule', [
                'enabled' => false,
                'environments' => ['staging', 'production'],
                'run_at' => now()->addHour()->toIso8601String(),
                'reason' => 'Se retira el checkout nuevo',
            ])
            ->assertForbidden();

        $this->assertSame(0, ScheduledChange::count());
    }

    private function flagIndex(string $key): int
    {
        $flags = $this->actingAs($this->user('viewer@example.com'))->get('/flags?app=tienda')->viewData('page')['props']['flags'];

        return (int) collect($flags)->search(fn (array $flag) => $flag['key'] === $key);
    }
}
