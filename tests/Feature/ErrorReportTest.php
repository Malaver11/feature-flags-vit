<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Environment;
use App\Models\ErrorReport;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

/**
 * Reporte de errores: fallos del portal y llamadas rechazadas de los sistemas.
 */
class ErrorReportTest extends TestCase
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

    private function tienda(): Application
    {
        return Application::where('key', 'tienda')->firstOrFail();
    }

    public function test_a_rejected_token_is_recorded_and_repeats_are_grouped(): void
    {
        $this->getJson('/api/flags/development?user=1', ['Authorization' => 'Bearer malo'])->assertUnauthorized();
        $this->getJson('/api/flags/development?user=2', ['Authorization' => 'Bearer malo'])->assertUnauthorized();

        $report = ErrorReport::sole();
        $this->assertSame(ErrorReport::SOURCE_API, $report->source);
        $this->assertSame(401, $report->status_code);
        $this->assertStringContainsString('Token inválido', $report->message);
        $this->assertSame(2, $report->occurrences);
        // Sin la query: lleva datos del usuario final.
        $this->assertStringNotContainsString('user=', (string) $report->url);
    }

    public function test_wrong_environment_and_pending_application_are_recorded_with_the_application(): void
    {
        $token = $this->tienda()->issueToken(Environment::where('key', 'development')->firstOrFail());

        $this->getJson('/api/flags/production?user=1', ['Authorization' => "Bearer {$token}"])->assertForbidden();

        $report = ErrorReport::sole();
        $this->assertSame($this->tienda()->id, $report->application_id);
        $this->assertSame('development', $report->environment_key);
        $this->assertStringContainsString('no puede leer', $report->message);

        $this->tienda()->revoke(); // vuelve a pendiente
        $this->getJson('/api/flags/development?user=1', ['Authorization' => "Bearer {$token}"])->assertForbidden();
        $this->assertTrue(ErrorReport::where('message', 'like', '%pendiente de aprobación%')->where('application_id', $this->tienda()->id)->exists());
    }

    public function test_successful_calls_are_not_recorded(): void
    {
        $token = $this->tienda()->issueToken(Environment::where('key', 'development')->firstOrFail());

        $this->getJson('/api/flags/development?user=1', ['Authorization' => "Bearer {$token}"])->assertOk();

        $this->assertSame(0, ErrorReport::count());
    }

    public function test_an_internal_failure_of_the_portal_is_recorded(): void
    {
        Route::get('/prueba-fallo', fn () => throw new RuntimeException('Fallo de prueba'))->middleware('web');

        $this->actingAs($this->user('developer@example.com'))->get('/prueba-fallo')->assertStatus(500);

        $report = ErrorReport::sole();
        $this->assertSame(ErrorReport::SOURCE_PORTAL, $report->source);
        $this->assertSame('Fallo de prueba', $report->message);
        $this->assertSame(RuntimeException::class, $report->exception);
        $this->assertSame('tests/Feature/ErrorReportTest.php', $report->file);
        $this->assertSame($this->user('developer@example.com')->id, $report->user_id);
    }

    public function test_admin_and_developer_see_everything_and_others_only_their_own_reports(): void
    {
        $this->getJson('/api/flags/development?user=1', ['Authorization' => 'Bearer malo']); // automático
        $viewer = $this->user('viewer@example.com');
        ErrorReport::report($viewer, ['title' => 'No carga el Historial', 'description' => 'Sale en blanco.'], null);
        ErrorReport::report($this->user('release@example.com'), ['title' => 'Otro problema', 'description' => '...'], null);

        $this->actingAs($this->user('developer@example.com'))->get('/errors')
            ->assertInertia(fn (Assert $page) => $page->component('errors/Index')
                ->where('seesAll', true)
                ->has('reports.data', 3)
                ->where('openErrors', 3));
        $this->actingAs($this->user('admin@example.com'))->get('/errors')->assertOk();

        // Viewer y Release Manager: solo lo que reportaron, sin el número del menú.
        $this->actingAs($viewer)->get('/errors')
            ->assertInertia(fn (Assert $page) => $page
                ->where('seesAll', false)
                ->has('reports.data', 1)
                ->where('reports.data.0.message', 'No carga el Historial')
                ->where('reports.data.0.can_resolve', false)
                ->where('openErrors', 0));
        $this->assertStringNotContainsString('Token inválido', $this->actingAs($viewer)->get('/errors/export')->assertOk()->streamedContent());
        $this->actingAs($viewer)->post('/errors/resolve-all')->assertForbidden();
    }

    public function test_any_user_can_report_a_problem(): void
    {
        $viewer = $this->user('viewer@example.com');

        $this->actingAs($viewer)->post('/errors', [
            'title' => 'No puedo ver Producción',
            'description' => 'Al abrir Feature Flags › Tienda la columna sale vacía.',
            'application' => 'tienda',
            'environment' => 'production',
            'url' => 'Feature Flags › Tienda',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $report = ErrorReport::sole();
        $this->assertSame(ErrorReport::SOURCE_MANUAL, $report->source);
        $this->assertSame('No puedo ver Producción', $report->message);
        $this->assertSame($viewer->id, $report->user_id);
        $this->assertSame($this->tienda()->id, $report->application_id);
        $this->assertSame('production', $report->environment_key);
        $this->assertSame('Reportado por un usuario', $report->sourceLabel());

        // Dos reportes iguales no se juntan: son de personas.
        $this->actingAs($viewer)->post('/errors', ['title' => 'No puedo ver Producción', 'description' => 'Otra vez.']);
        $this->assertSame(2, ErrorReport::count());

        $this->actingAs($viewer)->post('/errors', ['title' => '', 'description' => '', 'application' => 'no-existe'])
            ->assertSessionHasErrors(['title', 'description', 'application']);

        // Lo ve y lo resuelve un Developer.
        $this->actingAs($this->user('developer@example.com'))->get('/errors?source=manual')
            ->assertInertia(fn (Assert $page) => $page->has('reports.data', 2)
                ->where('reports.data.1.description', 'Al abrir Feature Flags › Tienda la columna sale vacía.')
                ->where('reports.data.1.user', $viewer->name));
        $this->actingAs($this->user('developer@example.com'))->post("/errors/{$report->id}/resolve");
        $this->assertNotNull($report->fresh()->resolved_at);
        $this->actingAs($viewer)->post("/errors/{$report->id}/reopen")->assertForbidden();
    }

    public function test_resolving_hides_it_and_a_new_occurrence_opens_another(): void
    {
        $this->getJson('/api/flags/development?user=1', ['Authorization' => 'Bearer malo']);
        $report = ErrorReport::sole();
        $developer = $this->user('developer@example.com');

        $this->actingAs($developer)->post("/errors/{$report->id}/resolve")->assertRedirect();
        $this->assertNotNull($report->fresh()->resolved_at);
        $this->assertSame($developer->id, $report->fresh()->resolved_by);

        $this->actingAs($developer)->get('/errors')->assertInertia(fn (Assert $page) => $page->has('reports.data', 0));
        $this->actingAs($developer)->get('/errors?state=resolved')->assertInertia(fn (Assert $page) => $page->has('reports.data', 1));

        // Vuelve a pasar: otra fila abierta, la resuelta se conserva.
        $this->getJson('/api/flags/development?user=1', ['Authorization' => 'Bearer malo']);
        $this->assertSame(2, ErrorReport::count());
        $this->assertSame(1, ErrorReport::open()->count());

        $this->actingAs($this->user('viewer@example.com'))->post("/errors/{$report->id}/reopen")->assertForbidden();
        $this->actingAs($developer)->post("/errors/{$report->id}/reopen");
        $this->assertNull($report->fresh()->resolved_at);
    }

    public function test_resolve_all_only_touches_the_filtered_ones(): void
    {
        $this->getJson('/api/flags/development?user=1', ['Authorization' => 'Bearer malo']);
        Route::get('/prueba-fallo', fn () => throw new RuntimeException('Fallo de prueba'))->middleware('web');
        $this->get('/prueba-fallo');

        $this->actingAs($this->user('admin@example.com'))->post('/errors/resolve-all?source=api');

        $this->assertSame(1, ErrorReport::open()->count());
        $this->assertSame(ErrorReport::SOURCE_PORTAL, ErrorReport::open()->sole()->source);
    }

    public function test_report_can_be_exported_and_printed(): void
    {
        $this->getJson('/api/flags/development?user=1', ['Authorization' => 'Bearer malo']);
        $admin = $this->user('admin@example.com');

        $csv = $this->actingAs($admin)->get('/errors/export')->assertOk()->assertDownload()->streamedContent();
        $this->assertStringContainsString('Token inválido', $csv);
        $this->assertStringContainsString('Sistema conectado', $csv);

        $this->actingAs($admin)->get('/errors/print?source=api')->assertOk()
            ->assertSee('Reporte de errores')
            ->assertSee('Token inválido')
            ->assertSee('Tipo: sistemas conectados');

    }

    public function test_dashboard_warns_about_recent_errors(): void
    {
        $this->actingAs($this->user('developer@example.com'))->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('alerts.errors', null));

        $this->getJson('/api/flags/development?user=1', ['Authorization' => 'Bearer malo']);

        $this->actingAs($this->user('developer@example.com'))->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('alerts.errors.count', 1)
                ->where('alerts.errors.api', 1)
                ->where('alerts.errors.manual', 0));
        $this->actingAs($this->user('viewer@example.com'))->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('alerts.errors', null));
    }

    public function test_old_errors_are_pruned(): void
    {
        $this->getJson('/api/flags/development?user=1', ['Authorization' => 'Bearer malo']);
        ErrorReport::query()->update(['last_seen_at' => now()->subDays(ErrorReport::KEEP_DAYS + 1)]);

        $this->artisan('model:prune', ['--model' => [ErrorReport::class]])->assertSuccessful();

        $this->assertSame(0, ErrorReport::count());
    }
}
