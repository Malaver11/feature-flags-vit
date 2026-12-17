<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\ApplicationUser;
use App\Models\AuditLog;
use App\Models\ChangeRequest;
use App\Models\Environment;
use App\Models\EnvironmentFeature;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\EditsFlags;
use Tests\TestCase;

/**
 * Usuarios concretos: por flag y ambiente, una lista de IDs o emails que reciben el flag
 * siempre que esté activo, sin importar el porcentaje ni el rol ("users"), y otra de los
 * que no lo reciben nunca ("users_off", el interruptor por usuario en Apagado).
 *
 * En el seeder, dark-mode está en Pruebas al 50 % y ai-search solo en Desarrollo.
 *
 * Ejecutar con: php artisan test --filter=FlagUsersTest
 */
class FlagUsersTest extends TestCase
{
    use EditsFlags, RefreshDatabase;

    /** @var array<string, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);

        $tienda = Application::where('key', 'tienda')->firstOrFail();
        foreach (Environment::all() as $environment) {
            $this->tokens[$environment->key] = $tienda->issueToken($environment);
        }
    }

    private function admin(): User
    {
        return User::where('email', 'admin@example.com')->firstOrFail();
    }

    private function state(string $feature, string $env): EnvironmentFeature
    {
        return EnvironmentFeature::whereRelation('feature', 'key', $feature)
            ->whereRelation('environment', 'key', $env)
            ->firstOrFail();
    }

    /** ¿Le llega el flag a este usuario? (como lo pregunta el paquete cliente) */
    private function receives(string $feature, string $env, string $user, ?string $email = null, ?string $role = null): bool
    {
        $query = http_build_query(array_filter(['user' => $user, 'email' => $email, 'role' => $role]));

        return $this->getJson("/api/flags/{$env}?{$query}", ['Authorization' => "Bearer {$this->tokens[$env]}"])
            ->assertOk()
            ->json("flags.{$feature}");
    }

    public function test_listed_users_get_the_flag_even_at_zero_percent(): void
    {
        $this->editFlag($this->admin(), 'dark-mode', 'staging', [
            'enabled' => true, 'percentage' => 0, 'roles' => [],
            'users' => '7, Beto@Example.com', 'reason' => 'Solo para los beta testers',
        ])->assertSessionHasNoErrors();

        $this->assertTrue($this->receives('dark-mode', 'staging', '7'));
        $this->assertTrue($this->receives('dark-mode', 'staging', '2', 'beto@example.com'));
        $this->assertTrue($this->receives('dark-mode', 'staging', '2', 'BETO@example.com')); // sin mayúsculas
        $this->assertFalse($this->receives('dark-mode', 'staging', '8'));
        $this->assertFalse($this->receives('dark-mode', 'staging', '8', 'otro@example.com'));
    }

    public function test_listed_users_skip_the_role_limit_but_not_the_switch(): void
    {
        $this->editFlag($this->admin(), 'dark-mode', 'staging', [
            'enabled' => true, 'percentage' => 100, 'roles_mode' => 'only', 'roles' => ['admin'],
            'users' => '7', 'reason' => 'Solo admins y el usuario 7',
        ])->assertSessionHasNoErrors();

        $this->assertTrue($this->receives('dark-mode', 'staging', '7', role: 'viewer'));
        $this->assertFalse($this->receives('dark-mode', 'staging', '8', role: 'viewer'));

        // Apagado no le llega a nadie, tampoco a los de la lista.
        $this->editFlag($this->admin(), 'dark-mode', 'staging', [
            'enabled' => false, 'percentage' => 100, 'roles_mode' => 'only', 'roles' => ['admin'],
            'users' => '7', 'reason' => 'Apagado de momento',
        ])->assertSessionHasNoErrors();
        $this->assertFalse($this->receives('dark-mode', 'staging', '7', role: 'viewer'));
    }

    public function test_the_list_is_cleaned_and_saved_in_the_history(): void
    {
        $this->editFlag($this->admin(), 'dark-mode', 'staging', [
            'enabled' => true, 'percentage' => 50, 'roles' => [],
            'users' => "  12,2\n2 ; X@Y.com\n\n", 'reason' => 'Lista de prueba',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['2', '12', 'x@y.com'], $this->state('dark-mode', 'staging')->users);

        $log = AuditLog::latest('id')->first();
        $this->assertSame([], $log->old_value['users']);
        $this->assertSame(['2', '12', 'x@y.com'], $log->new_value['users']);

        // La misma lista en otro orden no es un cambio.
        $this->editFlag($this->admin(), 'dark-mode', 'staging', [
            'enabled' => true, 'percentage' => 50, 'roles' => [],
            'users' => 'x@y.com 12 2', 'reason' => 'Lista de prueba',
        ])->assertSessionHasErrors(['enabled' => 'No hay cambios que guardar.']);
    }

    public function test_too_many_users_are_rejected(): void
    {
        $this->editFlag($this->admin(), 'dark-mode', 'staging', [
            'enabled' => true, 'percentage' => 50, 'roles' => [],
            'users' => implode(',', range(1, EnvironmentFeature::MAX_USERS + 1)), 'reason' => 'Demasiados',
        ])->assertSessionHasErrors('users');

        $this->assertSame([], $this->state('dark-mode', 'staging')->users ?? []);
    }

    public function test_a_flag_only_for_listed_users_counts_as_on_for_the_rollout_order(): void
    {
        // ai-search: Desarrollo encendido, Pruebas y Producción apagados.
        $this->editFlag($this->admin(), 'ai-search', 'staging', [
            'enabled' => true, 'percentage' => 0, 'roles' => [], 'users' => '1', 'reason' => 'Beta en pruebas',
        ])->assertSessionHasNoErrors();

        // Pruebas al 0 % pero con lista: cuenta como encendido, así que Producción ya se puede.
        $this->editFlag($this->admin(), 'ai-search', 'production', [
            'enabled' => true, 'percentage' => 0, 'roles' => [], 'users' => '1', 'reason' => 'Beta en producción',
        ])->assertSessionHasNoErrors();

        $this->assertTrue($this->receives('ai-search', 'production', '1'));
        $this->assertFalse($this->receives('ai-search', 'production', '2'));
    }

    public function test_turning_on_in_bulk_keeps_zero_percent_when_there_is_a_list(): void
    {
        $this->editFlag($this->admin(), 'dark-mode', 'staging', [
            'enabled' => false, 'percentage' => 0, 'roles' => [], 'users' => '7', 'reason' => 'Preparando la beta',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->admin())->post('/flags/tienda/bulk/staging', [
            'enabled' => true, 'features' => ['dark-mode'], 'reason' => 'Empieza la beta',
        ])->assertSessionHasNoErrors();

        $state = $this->state('dark-mode', 'staging');
        $this->assertTrue($state->enabled);
        $this->assertSame(0, $state->percentage);
        $this->assertSame(['7'], $state->users);
    }

    public function test_promoting_copies_the_value_but_keeps_each_environment_list(): void
    {
        $this->editFlag($this->admin(), 'dark-mode', 'staging', [
            'enabled' => true, 'percentage' => 50, 'roles' => [], 'users' => '7', 'reason' => 'Beta en pruebas',
        ])->assertSessionHasNoErrors();

        // Desarrollo está al 100 % sin lista: se copia el 100 %, pero la lista de Pruebas se queda.
        $this->actingAs($this->admin())->post('/promote/tienda/development/staging', [
            'features' => ['dark-mode'], 'reason' => 'Listo para pruebas',
        ])->assertSessionHasNoErrors();

        $state = $this->state('dark-mode', 'staging');
        $this->assertSame(100, $state->percentage);
        $this->assertSame(['7'], $state->users);
    }

    public function test_a_developer_can_propose_a_list_in_production(): void
    {
        $developer = User::where('email', 'developer@example.com')->firstOrFail();

        $this->actingAs($developer)->post('/flags/tienda/new-checkout/production/propose', [
            'enabled' => true, 'percentage' => 25, 'roles' => [], 'users' => 'ana@example.com',
            'reason' => 'Que Ana lo pruebe en producción',
        ])->assertSessionHasNoErrors();

        $release = User::where('email', 'release@example.com')->firstOrFail();
        $proposal = ChangeRequest::latest('id')->firstOrFail();
        $this->actingAs($release)->post("/approvals/{$proposal->id}/approve")->assertSessionHasNoErrors();

        $this->assertSame(['ana@example.com'], $this->state('new-checkout', 'production')->users);
    }

    public function test_users_turned_off_do_not_get_it_whatever_their_role_or_percentage(): void
    {
        $this->editFlag($this->admin(), 'dark-mode', 'staging', [
            'enabled' => true, 'percentage' => 100, 'roles' => [],
            'users_off' => '7, Dani@Example.com', 'reason' => 'Apagado para Dani y el 7',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['7', 'dani@example.com'], $this->state('dark-mode', 'staging')->users_off);

        $this->assertFalse($this->receives('dark-mode', 'staging', '7', role: 'admin'));
        $this->assertFalse($this->receives('dark-mode', 'staging', '4', 'DANI@example.com', 'admin')); // por email
        $this->assertTrue($this->receives('dark-mode', 'staging', '8', role: 'admin')); // los demás siguen
    }

    public function test_a_user_cannot_be_on_and_off_at_the_same_time(): void
    {
        $this->editFlag($this->admin(), 'dark-mode', 'staging', [
            'enabled' => true, 'percentage' => 50, 'roles' => [],
            'users' => '7, 8', 'users_off' => '8', 'reason' => 'Lista contradictoria',
        ])->assertSessionHasErrors(['users' => 'Un usuario no puede estar encendido y apagado a la vez: 8.']);

        $this->assertSame([], $this->state('dark-mode', 'staging')->users_off ?? []);
    }

    public function test_turning_off_for_a_user_is_saved_in_the_history_and_can_be_proposed(): void
    {
        $this->editFlag($this->admin(), 'dark-mode', 'staging', [
            'enabled' => true, 'percentage' => 50, 'roles' => [], 'users_off' => '3', 'reason' => 'Apagado para el 3',
        ])->assertSessionHasNoErrors();

        $log = AuditLog::latest('id')->first();
        $this->assertSame([], $log->old_value['users_off']);
        $this->assertSame(['3'], $log->new_value['users_off']);

        $developer = User::where('email', 'developer@example.com')->firstOrFail();
        $this->actingAs($developer)->post('/flags/tienda/new-checkout/production/propose', [
            'enabled' => true, 'percentage' => 100, 'roles' => [], 'users_off' => 'dani@example.com',
            'reason' => 'Todos menos Dani',
        ])->assertSessionHasNoErrors();

        $release = User::where('email', 'release@example.com')->firstOrFail();
        $proposal = ChangeRequest::latest('id')->firstOrFail();
        $this->actingAs($release)->post("/approvals/{$proposal->id}/approve")->assertSessionHasNoErrors();

        $this->assertSame(['dani@example.com'], $this->state('new-checkout', 'production')->users_off);
        $this->assertFalse($this->receives('new-checkout', 'production', '4', 'dani@example.com'));
    }

    public function test_promoting_keeps_each_environment_list_of_users_turned_off(): void
    {
        $this->editFlag($this->admin(), 'dark-mode', 'staging', [
            'enabled' => true, 'percentage' => 50, 'roles' => [], 'users_off' => '7', 'reason' => 'Sin el 7 en pruebas',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->admin())->post('/promote/tienda/development/staging', [
            'features' => ['dark-mode'], 'reason' => 'Listo para pruebas',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['7'], $this->state('dark-mode', 'staging')->users_off);
    }

    /** Consulta como lo hace el paquete, con nombre y email. */
    private function visit(string $env, string $user, ?string $name, ?string $email, ?string $role): void
    {
        $query = http_build_query(array_filter(['user' => $user, 'name' => $name, 'email' => $email, 'role' => $role]));
        $this->getJson("/api/flags/{$env}?{$query}", ['Authorization' => "Bearer {$this->tokens[$env]}"])->assertOk();
    }

    public function test_the_portal_records_who_asks_for_flags_per_environment(): void
    {
        $this->visit('staging', '2', 'Beto', 'Beto@Example.com', 'seller');
        $this->visit('staging', 'guest', null, null, null); // sin sesión: no cuenta
        $this->visit('development', '2', 'Beto', 'beto@example.com', 'seller');

        $this->assertSame(2, ApplicationUser::count());
        $beto = ApplicationUser::whereRelation('environment', 'key', 'staging')->firstOrFail();
        $this->assertSame(['2', 'Beto', 'beto@example.com', 'seller'], [$beto->external_id, $beto->name, $beto->email, $beto->role]);

        // Si cambian sus datos, se actualizan (sin duplicar).
        $this->visit('staging', '2', 'Beto Pérez', 'beto@example.com', 'admin');
        $this->assertSame(2, ApplicationUser::count());
        $this->assertSame(['Beto Pérez', 'admin'], [$beto->fresh()->name, $beto->fresh()->role]);
    }

    public function test_users_can_be_searched_by_name_email_or_id_with_their_role(): void
    {
        $this->visit('staging', '2', 'Beto', 'beto@example.com', 'seller');
        $this->visit('staging', '3', 'Carla', 'carla@example.com', 'seller');
        $this->visit('production', '4', 'Dani', 'dani@example.com', 'viewer'); // otro ambiente

        $url = '/flags/tienda/dark-mode/staging/users';

        $this->actingAs($this->admin())->getJson("{$url}?q=bet")
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.value', '2')
            ->assertJsonPath('results.0.name', 'Beto')
            ->assertJsonPath('results.0.role', 'Vendedor'); // con el nombre legible del rol

        $this->actingAs($this->admin())->getJson("{$url}?q=carla@")->assertJsonPath('results.0.value', '3');
        $this->actingAs($this->admin())->getJson("{$url}?q=3")->assertJsonPath('results.0.name', 'Carla');
        $this->actingAs($this->admin())->getJson($url)->assertJsonCount(2, 'results'); // sin buscar: los recientes
        $this->actingAs($this->admin())->getJson("{$url}?q=dani")->assertJsonCount(0, 'results');

        // Los ya elegidos vuelven con sus datos; los desconocidos, solo con su valor.
        $this->actingAs($this->admin())->getJson("{$url}?selected[]=2&selected[]=carla@example.com&selected[]=99")
            // (en el orden en que se guarda la lista: 2, 99, carla@…)
            ->assertJsonPath('selected.0.name', 'Beto')
            ->assertJsonPath('selected.1.value', '99')
            ->assertJsonPath('selected.1.id', null)
            ->assertJsonPath('selected.2.name', 'Carla');

        // Solo quien puede editar o proponer en esa celda.
        $viewer = User::where('email', 'viewer@example.com')->firstOrFail();
        $this->actingAs($viewer)->getJson($url)->assertForbidden();
        $developer = User::where('email', 'developer@example.com')->firstOrFail();
        $this->actingAs($developer)->getJson('/flags/tienda/dark-mode/production/users')->assertOk(); // propone
    }

    public function test_the_table_shows_names_instead_of_ids(): void
    {
        $this->visit('staging', '2', 'Beto', 'beto@example.com', 'seller');

        $this->editFlag($this->admin(), 'dark-mode', 'staging', [
            'enabled' => true, 'percentage' => 0, 'roles' => [], 'users' => "2\n99", 'reason' => 'Beta con Beto',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->admin())->get('/flags?app=tienda')
            ->assertInertia(fn (Assert $page) => $page->where('flags', fn ($flags) => collect($flags)
                ->firstWhere('key', 'dark-mode')['states']['staging']['user_labels'] === ['Beto (Vendedor)', '99']));
    }
}
