<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ChangeRequest;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\EditsFlags;
use Tests\TestCase;

/**
 * Tablero Kanban: cada cambio aparece en su columna, con quién lo hizo.
 * El seeder deja 3 cambios aplicados (hace 1 a 3 días) y un intento rechazado.
 */
class BoardTest extends TestCase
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

    private function propose(string $reason = 'Va bien, subimos al 50'): ChangeRequest
    {
        $this->actingAs($this->user('developer@example.com'))
            ->post('/flags/tienda/new-checkout/production/propose', [
                'enabled' => true, 'percentage' => 50, 'roles' => [], 'reason' => $reason,
            ])
            ->assertSessionHasNoErrors();

        return ChangeRequest::latest('id')->firstOrFail();
    }

    public function test_every_role_sees_the_board(): void
    {
        foreach (['admin', 'developer', 'release', 'viewer'] as $role) {
            $this->actingAs($this->user("{$role}@example.com"))->get('/board')
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component('board/Index'));
        }

        auth()->logout();
        $this->get('/board')->assertRedirect('/login');
    }

    public function test_each_change_lands_in_its_column(): void
    {
        $proposal = $this->propose();
        $rejected = $this->propose('Otra propuesta');
        $this->actingAs($this->user('release@example.com'))
            ->post("/approvals/{$rejected->id}/reject", ['note' => 'Esperemos al lunes']);

        $this->actingAs($this->user('release@example.com'))
            ->post('/flags/tienda/dark-mode/production/schedule', [
                'enabled' => true,
                'run_at' => now()->addHour()->toIso8601String(),
                'reason' => 'Lanzamiento del modo oscuro',
            ])
            ->assertSessionHasNoErrors();

        $this->editFlag($this->user('release@example.com'), 'new-checkout', 'production', [
            'enabled' => false, 'percentage' => 25, 'reason' => 'Falla el cobro',
        ])->assertSessionHasNoErrors();
        $applied = AuditLog::latest('id')->firstOrFail();

        $this->actingAs($this->user('admin@example.com'))
            ->post("/audit/{$applied->id}/revert", ['reason' => 'Ya está arreglado'])
            ->assertSessionHasNoErrors();
        $revert = AuditLog::latest('id')->firstOrFail();

        $this->actingAs($this->user('viewer@example.com'))->get('/board')
            ->assertInertia(fn (Assert $page) => $page
                ->component('board/Index')
                ->has('columns.proposed.cards', 1)
                ->where('columns.proposed.cards.0.id', "cr-{$proposal->id}")
                ->where('columns.proposed.cards.0.user', 'Diego Developer')
                ->where('columns.proposed.cards.0.items.0.new_value.percentage', 50)
                ->has('columns.scheduled.cards', 1)
                ->where('columns.scheduled.cards.0.user', 'Rita Release')
                ->where('columns.scheduled.cards.0.items.0.feature_key', 'dark-mode')
                ->where('columns.scheduled.cards.0.items.0.new_value.enabled', true)
                // El cambio de hoy, el primero; luego los 3 del seeder. Sin el intento rechazado ni la reversión.
                ->has('columns.applied.cards', 4)
                ->where('columns.applied.cards.0.id', "al-{$applied->id}")
                ->where('columns.applied.cards.0.user', 'Rita Release')
                ->has('columns.rejected.cards', 1)
                ->where('columns.rejected.cards.0.note', 'Rechazó Rita Release: Esperemos al lunes')
                ->has('columns.reverted.cards', 1)
                ->where('columns.reverted.cards.0.id', "al-{$revert->id}")
                ->where('columns.reverted.cards.0.note', "Deshace el cambio #{$applied->id}"));
    }

    public function test_finished_columns_show_only_the_latest_ten_but_count_all(): void
    {
        $seeded = AuditLog::where('result', AuditLog::RESULT_APPLIED)->firstOrFail();

        foreach (range(1, 12) as $i) {
            AuditLog::create([
                ...$seeded->only('user_id', 'feature_id', 'environment_id', 'old_value', 'new_value', 'ip_address'),
                'result' => AuditLog::RESULT_APPLIED,
                'reason' => "Cambio {$i}",
            ]);
        }

        $this->actingAs($this->user('viewer@example.com'))->get('/board')
            ->assertInertia(fn (Assert $page) => $page
                ->has('columns.applied.cards', 10)
                ->where('columns.applied.total', 15) // 12 de hoy y los 3 del seeder
                ->where('columns.applied.cards.0.reason', 'Cambio 12')
                ->where('since', now()->subDays(7)->toDateString()));
    }

    public function test_filters_by_person_environment_and_days(): void
    {
        $this->propose();
        $developer = $this->user('developer@example.com');

        // Diego: su propuesta y su cambio de staging (hace 3 días).
        $this->actingAs($developer)->get("/board?user={$developer->id}")
            ->assertInertia(fn (Assert $page) => $page
                ->has('columns.proposed.cards', 1)
                ->has('columns.applied.cards', 1)
                ->where('columns.applied.cards.0.user', 'Diego Developer'));

        // Solo producción: la propuesta y el rollout al 25 %.
        $this->actingAs($developer)->get('/board?environment=production')
            ->assertInertia(fn (Assert $page) => $page
                ->has('columns.proposed.cards', 1)
                ->has('columns.applied.cards', 1)
                ->where('columns.applied.cards.0.environment', 'Producción'));

        // Lo terminado hace más de 7 días sale solo al ampliar el plazo.
        $this->travel(10)->days();
        $this->actingAs($developer)->get('/board')
            ->assertInertia(fn (Assert $page) => $page
                ->has('columns.proposed.cards', 1) // lo pendiente sigue, sea de cuando sea
                ->has('columns.applied.cards', 0));
        $this->actingAs($developer)->get('/board?days=30')
            ->assertInertia(fn (Assert $page) => $page->has('columns.applied.cards', 3));

        $this->actingAs($developer)->get('/board?days=5')->assertSessionHasErrors('days');
    }

    public function test_search_finds_by_flag_reason_person_or_number(): void
    {
        $proposal = $this->propose('Subir el checkout nuevo');
        $developer = $this->user('developer@example.com');

        $this->actingAs($developer)->get('/board?q=CHECKOUT')
            ->assertInertia(fn (Assert $page) => $page
                ->has('columns.proposed.cards', 1)
                ->where('filters.q', 'CHECKOUT'));

        // Nada habla de "zanahoria".
        $this->actingAs($developer)->get('/board?q=zanahoria')
            ->assertInertia(fn (Assert $page) => $page
                ->has('columns.proposed.cards', 0)
                ->has('columns.applied.cards', 0));

        // Por persona y por número de la propuesta.
        $this->actingAs($developer)->get('/board?q=diego')
            ->assertInertia(fn (Assert $page) => $page->has('columns.proposed.cards', 1));
        $this->actingAs($developer)->get('/board?q=%23'.$proposal->id)
            ->assertInertia(fn (Assert $page) => $page->where('columns.proposed.cards.0.ref', $proposal->id));

        // El % no es un comodín: se busca tal cual.
        $this->actingAs($developer)->get('/board?q=%25')
            ->assertInertia(fn (Assert $page) => $page->has('columns.proposed.cards', 0));
    }

    public function test_each_card_says_what_the_viewer_can_do_when_dragging_it(): void
    {
        $this->propose();
        $this->editFlag($this->user('release@example.com'), 'new-checkout', 'production', [
            'enabled' => false, 'percentage' => 25, 'reason' => 'Falla el cobro',
        ])->assertSessionHasNoErrors();

        // Release Manager: aprueba (ya o para una fecha) o rechaza la propuesta de producción,
        // y puede volver atrás (ya o programado).
        $this->actingAs($this->user('release@example.com'))->get('/board')
            ->assertInertia(fn (Assert $page) => $page
                ->where('columns.proposed.cards.0.actions', ['approve', 'reject', 'schedule'])
                ->where('columns.applied.cards.0.actions', ['revert', 'schedule_back'])
                ->where('columns.applied.cards.0.revert.current.enabled', false)
                ->where('columns.applied.cards.0.revert.target.enabled', true));

        // Quien la propuso puede retirarla o editarla; en producción no vuelve atrás, lo propone.
        $this->actingAs($this->user('developer@example.com'))->get('/board')
            ->assertInertia(fn (Assert $page) => $page
                ->where('columns.proposed.cards.0.actions', ['cancel', 'edit'])
                ->where('columns.applied.cards.0.actions', ['propose_back'])
                ->where('columns.applied.cards.0.revert.target.enabled', true));

        // Viewer: nada se arrastra.
        $this->actingAs($this->user('viewer@example.com'))->get('/board')
            ->assertInertia(fn (Assert $page) => $page
                ->where('columns.proposed.cards.0.actions', [])
                ->where('columns.applied.cards.0.actions', []));
    }

    public function test_scheduled_cards_can_be_cancelled_by_who_can_change_that_environment(): void
    {
        $this->actingAs($this->user('developer@example.com'))
            ->post('/flags/tienda/dark-mode/development/schedule', [
                'enabled' => true,
                'run_at' => now()->addHour()->toIso8601String(),
                'reason' => 'Probar el modo oscuro',
            ])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->user('developer@example.com'))->get('/board')
            ->assertInertia(fn (Assert $page) => $page
                ->where('columns.scheduled.cards.0.actions', ['cancel', 'edit', 'run']));
        $this->actingAs($this->user('viewer@example.com'))->get('/board')
            ->assertInertia(fn (Assert $page) => $page->where('columns.scheduled.cards.0.actions', []));
    }
}
