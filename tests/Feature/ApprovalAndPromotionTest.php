<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ChangeRequest;
use App\Models\EnvironmentFeature;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Punto 6: en producción un Developer propone y un Release Manager o Admin aprueba.
 * Punto 5: pasar flags de un ambiente a otro (directo, o como propuesta si hace falta).
 */
class ApprovalAndPromotionTest extends TestCase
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

    /** Diego (Developer) propone subir new-checkout en producción del 25 % al 50 %. */
    private function propose(): ChangeRequest
    {
        $this->actingAs($this->user('developer@example.com'))
            ->post('/flags/tienda/new-checkout/production/propose', [
                'enabled' => true, 'percentage' => 50, 'roles' => [], 'reason' => 'Va bien, subimos al 50',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        return ChangeRequest::latest('id')->firstOrFail();
    }

    public function test_a_developer_proposes_and_a_release_manager_approves(): void
    {
        $proposal = $this->propose();
        $this->assertSame(25, $this->state('new-checkout', 'production')->percentage); // aún no se aplica

        // Release Manager ve el número en el menú y la propuesta en Aprobaciones.
        $this->actingAs($this->user('release@example.com'))->get('/approvals')
            ->assertInertia(fn (Assert $page) => $page
                ->component('approvals/Index')
                ->where('pendingApprovals', 1)
                ->where('pending.0.id', $proposal->id)
                ->where('pending.0.can_decide', true));

        $this->actingAs($this->user('release@example.com'))
            ->post("/approvals/{$proposal->id}/approve")
            ->assertSessionHasNoErrors();

        $this->assertSame(50, $this->state('new-checkout', 'production')->percentage);
        $this->assertSame(ChangeRequest::STATUS_APPROVED, $proposal->fresh()->status);

        $log = AuditLog::latest('id')->firstOrFail();
        $this->assertSame($this->user('release@example.com')->id, $log->user_id);
        $this->assertSame("Aprobado (#{$proposal->id}, propuesto por Diego Developer): Va bien, subimos al 50", $log->reason);
    }

    public function test_only_who_can_edit_production_decides(): void
    {
        $proposal = $this->propose();

        $this->actingAs($this->user('developer@example.com'))->post("/approvals/{$proposal->id}/approve")->assertForbidden();
        $this->actingAs($this->user('viewer@example.com'))->post("/approvals/{$proposal->id}/approve")->assertForbidden();

        $this->assertSame(25, $this->state('new-checkout', 'production')->percentage);
    }

    public function test_only_a_developer_proposes_and_only_in_production(): void
    {
        $this->actingAs($this->user('developer@example.com'))
            ->post('/flags/tienda/new-checkout/staging/propose', ['enabled' => false, 'percentage' => 0, 'reason' => 'Lo puede editar'])
            ->assertForbidden();
        $this->actingAs($this->user('viewer@example.com'))
            ->post('/flags/tienda/new-checkout/production/propose', ['enabled' => false, 'percentage' => 0, 'reason' => 'No es developer'])
            ->assertForbidden();

        $this->assertSame(0, ChangeRequest::count());
    }

    public function test_reject_needs_a_reason_and_changes_nothing(): void
    {
        $proposal = $this->propose();

        $this->actingAs($this->user('admin@example.com'))
            ->post("/approvals/{$proposal->id}/reject", ['note' => ''])
            ->assertSessionHasErrors('note');

        $this->actingAs($this->user('admin@example.com'))
            ->post("/approvals/{$proposal->id}/reject", ['note' => 'Esperemos al lunes'])
            ->assertSessionHasNoErrors();

        $this->assertSame(ChangeRequest::STATUS_REJECTED, $proposal->fresh()->status);
        $this->assertSame(25, $this->state('new-checkout', 'production')->percentage);

        // Queda en "Recientes" con quién la rechazó y por qué.
        $this->actingAs($this->user('developer@example.com'))->get('/approvals')
            ->assertInertia(fn (Assert $page) => $page
                ->has('pending', 0)
                ->where('recent.0.status', 'rejected')
                ->where('recent.0.decider', 'Ana Admin')
                ->where('recent.0.decision_note', 'Esperemos al lunes'));

        // Ya decidida: no se puede aprobar.
        $this->actingAs($this->user('admin@example.com'))->post("/approvals/{$proposal->id}/approve")->assertForbidden();
    }

    public function test_the_proposer_can_withdraw_it(): void
    {
        $proposal = $this->propose();

        $this->actingAs($this->user('release@example.com'))->delete("/approvals/{$proposal->id}")->assertForbidden();
        $this->actingAs($this->user('developer@example.com'))->delete("/approvals/{$proposal->id}")->assertRedirect();

        $this->assertSame(ChangeRequest::STATUS_CANCELLED, $proposal->fresh()->status);
    }

    public function test_approval_waits_if_someone_is_editing_the_flag(): void
    {
        $proposal = $this->propose();
        $this->actingAs($this->user('admin@example.com'))->postJson('/flags/tienda/new-checkout/production/lock')->assertOk();

        $this->actingAs($this->user('release@example.com'))
            ->post("/approvals/{$proposal->id}/approve")
            ->assertSessionHasErrors('approve');

        $this->assertTrue($proposal->fresh()->isPending());
        $this->assertSame(25, $this->state('new-checkout', 'production')->percentage);
    }

    public function test_the_promote_page_shows_the_differences(): void
    {
        // Seeder: dark-mode encendido en staging y apagado en producción.
        $this->actingAs($this->user('release@example.com'))
            ->get('/promote?app=tienda&from=staging&to=production')
            ->assertInertia(fn (Assert $page) => $page
                ->component('flags/Promote')
                ->where('from', 'staging')
                ->where('to', 'production')
                ->where('mode', 'apply')
                ->where('rows', fn ($rows) => collect($rows)->contains(fn ($row) => $row['key'] === 'dark-mode'
                    && $row['source']['enabled'] === true && $row['target']['enabled'] === false)));

        $this->actingAs($this->user('developer@example.com'))->get('/promote?app=tienda&from=staging&to=production')
            ->assertInertia(fn (Assert $page) => $page->where('mode', 'propose'));
        $this->actingAs($this->user('viewer@example.com'))->get('/promote?app=tienda&from=staging&to=production')
            ->assertInertia(fn (Assert $page) => $page->where('mode', 'none'));
    }

    public function test_a_release_manager_copies_staging_to_production_directly(): void
    {
        $staging = $this->state('dark-mode', 'staging')->snapshot($this->state('dark-mode', 'staging')->feature->application);

        $this->actingAs($this->user('release@example.com'))
            ->post('/promote/tienda/staging/production', ['features' => ['dark-mode'], 'reason' => 'Listo para todos'])
            ->assertSessionHasNoErrors();

        $production = $this->state('dark-mode', 'production');
        $this->assertSame($staging, $production->snapshot($production->feature->application));
        $this->assertSame('Copiado de Pruebas: Listo para todos', AuditLog::latest('id')->first()->reason);
    }

    public function test_a_developer_promoting_to_production_creates_a_proposal(): void
    {
        $this->actingAs($this->user('developer@example.com'))
            ->post('/promote/tienda/staging/production', ['features' => ['dark-mode', 'new-checkout'], 'reason' => 'Listo para todos'])
            ->assertSessionHasNoErrors();

        $this->assertFalse($this->state('dark-mode', 'production')->enabled); // todavía no

        $proposal = ChangeRequest::with('items', 'sourceEnvironment')->latest('id')->firstOrFail();
        $this->assertSame('Pruebas', $proposal->sourceEnvironment->name);
        $this->assertCount(2, $proposal->items);

        $this->actingAs($this->user('admin@example.com'))->post("/approvals/{$proposal->id}/approve")->assertSessionHasNoErrors();
        $this->assertTrue($this->state('dark-mode', 'production')->enabled);
        $this->assertSame(100, $this->state('new-checkout', 'production')->percentage);
    }

    public function test_a_viewer_cannot_promote_and_it_is_recorded(): void
    {
        $this->actingAs($this->user('viewer@example.com'))
            ->post('/promote/tienda/staging/production', ['features' => ['dark-mode'], 'reason' => 'Lo intento'])
            ->assertForbidden();

        $this->assertFalse($this->state('dark-mode', 'production')->enabled);
        $this->assertSame(AuditLog::RESULT_DENIED, AuditLog::latest('id')->first()->result);
    }

    public function test_nothing_to_copy_when_they_are_already_equal(): void
    {
        $this->actingAs($this->user('admin@example.com'))
            ->post('/promote/tienda/development/staging', ['features' => ['module-orders'], 'reason' => 'Nada que copiar'])
            ->assertSessionHasErrors('features');
    }
}
