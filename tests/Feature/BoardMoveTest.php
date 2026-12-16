<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ChangeRequest;
use App\Models\EnvironmentFeature;
use App\Models\Feature;
use App\Models\ScheduledChange;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\EditsFlags;
use Tests\TestCase;

/**
 * Tablero: crear, editar y mover tarjetas en todas direcciones (BoardMoveController).
 * Lo terminado no cambia: moverlo crea un cambio nuevo. Cada acción, con los permisos
 * y las reglas de siempre. El seeder deja new-checkout encendido al 25 % en producción.
 */
class BoardMoveTest extends TestCase
{
    use EditsFlags, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
        Notification::fake();
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function as(string $role): static
    {
        return $this->actingAs($this->user("{$role}@example.com"));
    }

    /** @param  array<string, mixed>  $value */
    private function propose(array $value = ['enabled' => true, 'percentage' => 50, 'roles' => []], string $reason = 'Subimos al 50'): ChangeRequest
    {
        $this->as('developer')->post('/flags/tienda/new-checkout/production/propose', [...$value, 'reason' => $reason])
            ->assertSessionHasNoErrors();

        return ChangeRequest::latest('id')->firstOrFail();
    }

    private function state(string $feature, string $env): EnvironmentFeature
    {
        return EnvironmentFeature::whereRelation('feature', 'key', $feature)->whereRelation('environment', 'key', $env)->firstOrFail();
    }

    private function scheduleDarkMode(string $role = 'release', string $env = 'production'): ScheduledChange
    {
        $this->editFlag($this->user('admin@example.com'), 'dark-mode', 'development', ['enabled' => true, 'percentage' => 100, 'reason' => 'Encender en desarrollo']);
        $this->editFlag($this->user('admin@example.com'), 'dark-mode', 'staging', ['enabled' => true, 'percentage' => 100, 'reason' => 'Encender en pruebas']);
        $this->as($role)->post("/flags/tienda/dark-mode/{$env}/schedule", [
            'enabled' => true, 'run_at' => now()->addDay()->toIso8601String(), 'reason' => 'Lanzamiento del modo oscuro',
        ])->assertSessionHasNoErrors();

        return ScheduledChange::latest('id')->firstOrFail();
    }

    // ---------------------------------------------------------------- Propuesto

    public function test_who_proposed_or_an_admin_edits_a_pending_proposal(): void
    {
        $proposal = $this->propose();

        $this->as('developer')->patch("/board/proposals/{$proposal->id}", [
            'enabled' => true, 'percentage' => 75, 'roles' => [], 'reason' => 'Mejor al 75',
        ])->assertSessionHasNoErrors();
        $this->assertSame(75, $proposal->items()->first()->new_value['percentage']);
        $this->assertSame('Mejor al 75', $proposal->fresh()->reason);

        $this->as('admin')->patch("/board/proposals/{$proposal->id}", [
            'enabled' => true, 'percentage' => 60, 'roles' => [], 'reason' => 'Lo deja el Admin en 60',
        ])->assertSessionHasNoErrors();

        // Quien aprueba no la edita: la aprueba o la rechaza.
        $this->as('release')->patch("/board/proposals/{$proposal->id}", [
            'enabled' => true, 'percentage' => 90, 'roles' => [], 'reason' => 'Que sea al 90',
        ])->assertForbidden();

        // Sin cambios respecto a cómo está, no.
        $this->as('developer')->patch("/board/proposals/{$proposal->id}", [
            'enabled' => true, 'percentage' => 25, 'roles' => [], 'reason' => 'Igual que ahora',
        ])->assertSessionHasErrors('enabled');

        // Ya decidida, nadie la edita.
        $this->as('release')->post("/approvals/{$proposal->id}/reject", ['note' => 'No es el momento']);
        $this->as('developer')->patch("/board/proposals/{$proposal->id}", [
            'enabled' => true, 'percentage' => 80, 'roles' => [], 'reason' => 'Otra vez',
        ])->assertForbidden();
    }

    public function test_approving_for_a_date_moves_it_to_scheduled_and_applies_it_then(): void
    {
        $proposal = $this->propose();
        $runAt = now()->addHours(3);

        $this->as('developer')->post("/board/proposals/{$proposal->id}/schedule", ['run_at' => $runAt->toIso8601String()])
            ->assertForbidden();

        $this->as('release')->post("/board/proposals/{$proposal->id}/schedule", [
            'run_at' => $runAt->toIso8601String(), 'note' => 'Fuera del horario de ventas',
        ])->assertSessionHasNoErrors();

        $proposal->refresh();
        $this->assertSame(ChangeRequest::STATUS_APPROVED, $proposal->status);
        $this->assertStringStartsWith('Programado para el', (string) $proposal->decision_note);
        $change = ScheduledChange::latest('id')->firstOrFail();
        $this->assertSame('Rita Release', $change->user->name);
        $this->assertSame(50, $change->percentage);

        // Sale de Propuesto y entra en Programado.
        $this->as('viewer')->get('/board')->assertInertia(fn (Assert $page) => $page
            ->has('columns.proposed.cards', 0)
            ->has('columns.scheduled.cards', 1));

        // Llega la hora: se aplica como cualquier programado.
        $this->travelTo($runAt->addMinute());
        $this->artisan('flags:run-scheduled')->assertSuccessful();
        $this->assertSame(50, $this->state('new-checkout', 'production')->fresh()->percentage);
    }

    public function test_a_proposal_that_changes_roles_cannot_be_scheduled(): void
    {
        $proposal = $this->propose(['enabled' => true, 'percentage' => 25, 'roles' => ['seller']], 'Solo vendedores');

        $this->as('release')->get('/board')->assertInertia(fn (Assert $page) => $page
            ->where('columns.proposed.cards.0.actions', ['approve', 'reject']));

        $this->as('release')->post("/board/proposals/{$proposal->id}/schedule", ['run_at' => now()->addHour()->toIso8601String()])
            ->assertSessionHasErrors('run_at');
        $this->assertTrue($proposal->fresh()->isPending());
    }

    // ---------------------------------------------------------------- Rechazado

    public function test_a_rejected_proposal_can_be_proposed_again(): void
    {
        $proposal = $this->propose();
        $this->as('release')->post("/approvals/{$proposal->id}/reject", ['note' => 'Esperemos al lunes']);

        $this->as('developer')->get('/board')->assertInertia(fn (Assert $page) => $page
            ->where('columns.rejected.cards.0.actions', ['resubmit']));

        $this->as('release')->post("/board/proposals/{$proposal->id}/resubmit", ['reason' => 'Ya es lunes'])->assertForbidden();
        $this->as('developer')->post("/board/proposals/{$proposal->id}/resubmit", ['reason' => 'Ya es lunes'])
            ->assertSessionHasNoErrors();

        $new = ChangeRequest::latest('id')->firstOrFail();
        $this->assertNotSame($proposal->id, $new->id);
        $this->assertTrue($new->isPending());
        $this->assertSame(50, $new->items()->first()->new_value['percentage']);
        // La rechazada no cambia.
        $this->assertSame(ChangeRequest::STATUS_REJECTED, $proposal->fresh()->status);
    }

    // ---------------------------------------------------------------- Programado

    public function test_a_scheduled_change_is_edited_by_who_can_change_that_environment(): void
    {
        $change = $this->scheduleDarkMode();
        $later = now()->addDays(2);

        $this->as('developer')->patch("/board/scheduled/{$change->id}", [
            'run_at' => $later->toIso8601String(), 'enabled' => true, 'reason' => 'Lo movemos',
        ])->assertForbidden();

        $this->as('release')->patch("/board/scheduled/{$change->id}", [
            'run_at' => now()->subMinute()->toIso8601String(), 'enabled' => true, 'reason' => 'Al pasado',
        ])->assertSessionHasErrors('run_at');

        $this->as('release')->patch("/board/scheduled/{$change->id}", [
            'run_at' => $later->toIso8601String(), 'enabled' => true, 'percentage' => 30, 'reason' => 'Al 30 y un día después',
        ])->assertSessionHasNoErrors();

        $change->refresh();
        $this->assertSame($later->format('Y-m-d H:i'), $change->run_at->format('Y-m-d H:i'));
        $this->assertSame(30, $change->percentage);
        $this->assertSame('Al 30 y un día después', $change->reason);
    }

    public function test_apply_now_uses_the_permission_of_who_presses_it(): void
    {
        $change = $this->scheduleDarkMode();

        $this->as('developer')->post("/board/scheduled/{$change->id}/run")->assertForbidden();
        $this->as('release')->post("/board/scheduled/{$change->id}/run")->assertSessionHasNoErrors();

        $change->refresh();
        $this->assertSame(ScheduledChange::STATUS_APPLIED, $change->status);
        $this->assertTrue($this->state('dark-mode', 'production')->fresh()->enabled);
        $log = AuditLog::findOrFail($change->audit_log_id);
        $this->assertStringStartsWith('Aplicado antes de hora (programado por Rita Release)', $log->reason);

        // Ya no está pendiente.
        $this->as('release')->post("/board/scheduled/{$change->id}/run")->assertStatus(409);
    }

    public function test_apply_now_respects_the_rollout_order(): void
    {
        $this->as('release')->post('/flags/tienda/ai-search/production/schedule', [
            'enabled' => true, 'run_at' => now()->addDay()->toIso8601String(), 'reason' => 'Búsqueda con IA',
        ])->assertSessionHasNoErrors();
        $change = ScheduledChange::latest('id')->firstOrFail();

        $this->as('release')->post("/board/scheduled/{$change->id}/run")->assertSessionHasErrors('run');
        $this->assertSame(ScheduledChange::STATUS_PENDING, $change->fresh()->status);
    }

    // ---------------------------------------------------------------- Aplicado / Revertido

    public function test_a_reverted_change_can_be_redone_and_goes_back_to_applied(): void
    {
        $this->editFlag($this->user('release@example.com'), 'new-checkout', 'production', [
            'enabled' => true, 'percentage' => 40, 'reason' => 'Subimos al 40',
        ])->assertSessionHasNoErrors();
        $applied = AuditLog::latest('id')->firstOrFail();
        $this->as('release')->post("/audit/{$applied->id}/revert", ['reason' => 'Falla el cobro']);
        $revert = AuditLog::latest('id')->firstOrFail();

        $this->as('release')->get('/board')->assertInertia(fn (Assert $page) => $page
            ->where('columns.reverted.cards.0.actions', ['redo', 'schedule_back']));

        $this->as('developer')->post("/board/history/{$revert->id}/redo", ['reason' => 'Ya está arreglado'])->assertForbidden();
        $this->as('release')->post("/board/history/{$revert->id}/redo", ['reason' => 'Ya está arreglado'])
            ->assertSessionHasNoErrors();

        $this->assertSame(40, $this->state('new-checkout', 'production')->fresh()->percentage);
        $redo = AuditLog::latest('id')->firstOrFail();
        $this->assertNull($redo->reverts_id); // va a Aplicado, no a Revertido
        $this->assertStringStartsWith("Rehacer (#{$revert->id})", $redo->reason);

        // Un cambio que no es una reversión no se "rehace".
        $this->as('release')->post("/board/history/{$applied->id}/redo", ['reason' => 'No aplica'])->assertNotFound();
    }

    public function test_a_developer_proposes_going_back_in_production(): void
    {
        $applied = AuditLog::where('result', AuditLog::RESULT_APPLIED)
            ->whereRelation('environment', 'key', 'production')->latest('id')->firstOrFail();

        $this->as('developer')->get('/board')->assertInertia(function (Assert $page) use ($applied) {
            $card = collect($page->toArray()['props']['columns']['applied']['cards'])->firstWhere('ref', $applied->id);
            $this->assertSame(['propose_back'], $card['actions']);
        });

        // Quien puede cambiar producción no propone: lo hace.
        $this->as('release')->post("/board/history/{$applied->id}/propose", ['reason' => 'Volver a apagarlo'])->assertForbidden();

        $this->as('developer')->post("/board/history/{$applied->id}/propose", ['reason' => 'Volver a apagarlo'])
            ->assertSessionHasNoErrors();
        $proposal = ChangeRequest::latest('id')->firstOrFail();
        $this->assertTrue($proposal->isPending());
        $this->assertFalse($proposal->items()->first()->new_value['enabled']);
    }

    public function test_going_back_can_be_scheduled(): void
    {
        $applied = AuditLog::where('result', AuditLog::RESULT_APPLIED)
            ->whereRelation('environment', 'key', 'production')->latest('id')->firstOrFail();

        $this->as('developer')->post("/board/history/{$applied->id}/schedule", [
            'run_at' => now()->addHour()->toIso8601String(), 'reason' => 'Apagar de noche',
        ])->assertForbidden();
        $this->assertSame(1, AuditLog::where('result', AuditLog::RESULT_DENIED)->where('reason', 'like', 'Volver atrás%')->count());

        $this->as('release')->post("/board/history/{$applied->id}/schedule", [
            'run_at' => now()->addHour()->toIso8601String(), 'reason' => 'Apagar de noche',
        ])->assertSessionHasNoErrors();

        $change = ScheduledChange::latest('id')->firstOrFail();
        $this->assertFalse($change->enabled);
        $this->assertSame("Volver atrás (#{$applied->id}): Apagar de noche", $change->reason);
    }

    // ---------------------------------------------------------------- Crear

    public function test_the_catalog_says_where_each_role_can_create(): void
    {
        $this->as('developer')->getJson('/board/catalog?application=tienda')
            ->assertOk()
            ->assertJsonPath('environments.2.key', 'production')
            ->assertJsonPath('environments.2.propose', true)
            ->assertJsonPath('environments.2.schedule', false)
            ->assertJsonPath('environments.0.schedule', true)
            ->assertJsonPath('roles.seller', 'Vendedor')
            ->assertJsonFragment(['key' => 'new-checkout']);

        // Lleva el módulo de cada flag, para elegir por módulo y submódulo.
        $feature = Feature::where('key', 'new-checkout')->firstOrFail();
        $feature->forceFill(['parent_key' => 'modulo-ventas'])->save();
        $flags = collect($this->as('developer')->getJson('/board/catalog?application=tienda')->json('features'))->keyBy('key');
        $this->assertSame('modulo-ventas', $flags['new-checkout']['parent']);

        $this->as('release')->getJson('/board/catalog?application=tienda')
            ->assertJsonPath('environments.2.propose', false)
            ->assertJsonPath('environments.2.schedule', true);

        $this->as('developer')->getJson('/board/catalog?application=no-existe')->assertNotFound();

        // "+ Nuevo": proponer solo el Developer; programar quien cambia algún ambiente; el Viewer nada.
        $this->as('developer')->get('/board')->assertInertia(fn (Assert $page) => $page
            ->where('create.propose', true)->where('create.schedule', true)->has('create.applications', 1));
        $this->as('release')->get('/board')->assertInertia(fn (Assert $page) => $page
            ->where('create.propose', false)->where('create.schedule', true));
        $this->as('viewer')->get('/board')->assertInertia(fn (Assert $page) => $page
            ->where('create.propose', false)->where('create.schedule', false)->has('create.applications', 0));
    }
}
