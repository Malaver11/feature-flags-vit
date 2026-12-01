<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\EnvironmentFeature;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\EditsFlags;
use Tests\TestCase;

/**
 * "Volver atrás" desde el Historial: deja el flag como estaba ANTES de un cambio,
 * con las mismas reglas que editarlo, y deja una entrada nueva que apunta a ese cambio.
 */
class RevertTest extends TestCase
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

    /** La release manager apaga new-checkout en producción (estaba ON al 25 %). */
    private function turnOffCheckout(): AuditLog
    {
        $this->editFlag($this->user('release@example.com'), 'new-checkout', 'production', [
            'enabled' => false, 'percentage' => 25, 'reason' => 'Falla el cobro',
        ])->assertSessionHasNoErrors();

        return AuditLog::latest('id')->firstOrFail();
    }

    public function test_reverting_restores_the_previous_value_and_links_the_entry(): void
    {
        $log = $this->turnOffCheckout();
        $this->assertFalse($this->state('new-checkout', 'production')->enabled);

        $this->actingAs($this->user('release@example.com'))
            ->post("/audit/{$log->id}/revert", ['reason' => 'Ya está arreglado'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $state = $this->state('new-checkout', 'production');
        $this->assertTrue($state->enabled);
        $this->assertSame(25, $state->percentage);

        $revert = AuditLog::latest('id')->firstOrFail();
        $this->assertSame($log->id, $revert->reverts_id);
        $this->assertSame(AuditLog::RESULT_APPLIED, $revert->result);
        $this->assertSame("Volver atrás (#{$log->id}): Ya está arreglado", $revert->reason);
    }

    public function test_the_history_page_offers_it_only_to_who_can_edit_that_environment(): void
    {
        $log = $this->turnOffCheckout();

        $this->actingAs($this->user('release@example.com'))->get('/audit')
            ->assertInertia(fn (Assert $page) => $page
                ->where('logs.data.0.id', $log->id)
                ->where('logs.data.0.can_revert', true)
                ->where('logs.data.0.changed_since', false));

        $this->actingAs($this->user('developer@example.com'))->get('/audit')
            ->assertInertia(fn (Assert $page) => $page->where('logs.data.0.can_revert', false));
    }

    public function test_without_permission_it_is_rejected_and_recorded(): void
    {
        $log = $this->turnOffCheckout();

        $this->actingAs($this->user('developer@example.com'))
            ->post("/audit/{$log->id}/revert", ['reason' => 'Lo quiero de vuelta'])
            ->assertForbidden();

        $this->assertFalse($this->state('new-checkout', 'production')->enabled);
        $this->assertSame(AuditLog::RESULT_DENIED, AuditLog::latest('id')->first()->result);
    }

    public function test_reason_is_required(): void
    {
        $log = $this->turnOffCheckout();

        $this->actingAs($this->user('release@example.com'))
            ->post("/audit/{$log->id}/revert", ['reason' => ''])
            ->assertSessionHasErrors('reason');
    }

    public function test_nothing_to_revert_when_it_is_already_that_way(): void
    {
        $log = $this->turnOffCheckout();
        $this->actingAs($this->user('release@example.com'))->post("/audit/{$log->id}/revert", ['reason' => 'Primera vez']);

        $this->actingAs($this->user('release@example.com'))
            ->post("/audit/{$log->id}/revert", ['reason' => 'Otra vez'])
            ->assertSessionHasErrors('reason');
    }

    public function test_a_denied_entry_cannot_be_reverted(): void
    {
        $this->editFlag($this->user('viewer@example.com'), 'new-checkout', 'production', [
            'enabled' => false, 'percentage' => 25, 'reason' => 'Intento',
        ])->assertForbidden();
        $denied = AuditLog::latest('id')->firstOrFail();

        $this->actingAs($this->user('admin@example.com'))
            ->post("/audit/{$denied->id}/revert", ['reason' => 'No aplica'])
            ->assertNotFound();
    }

    public function test_it_waits_if_someone_is_editing_the_flag(): void
    {
        $log = $this->turnOffCheckout();
        $this->actingAs($this->user('admin@example.com'))->postJson('/flags/tienda/new-checkout/production/lock')->assertOk();

        $this->actingAs($this->user('release@example.com'))
            ->post("/audit/{$log->id}/revert", ['reason' => 'Ya está arreglado'])
            ->assertSessionHasErrors('reason');

        $this->assertFalse($this->state('new-checkout', 'production')->enabled);
    }
}
