<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\ChangeRequestItem;
use App\Models\Environment;
use App\Models\User;
use App\Services\FlagEvaluator;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\EditsFlags;
use Tests\TestCase;

/**
 * Fase 5: endpoint GET /api/flags/{ambiente}?user=ID
 * Ejecutar con: php artisan test --filter=FlagApiTest
 */
class FlagApiTest extends TestCase
{
    use EditsFlags, RefreshDatabase;

    private Application $tienda;

    /**
     * Tokens de la tienda, uno por ambiente (se generan en cada test).
     *
     * @var array<string, string>
     */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);

        $this->tienda = Application::where('key', 'tienda')->firstOrFail();
        foreach (Environment::all() as $environment) {
            $this->tokens[$environment->key] = $this->tienda->issueToken($environment);
        }
    }

    private function api(string $env, string $user, ?string $token = null, ?string $role = null, bool $anonymous = false)
    {
        // Por defecto, el token del mismo ambiente que se pide.
        $token = $anonymous ? null : ($token ?? $this->tokens[$env] ?? $this->tokens['production']);
        $headers = $token ? ['Authorization' => "Bearer {$token}"] : [];
        $query = http_build_query(['user' => $user, 'role' => $role]);

        return $this->getJson("/api/flags/{$env}?{$query}", $headers);
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    public function test_requires_a_valid_token(): void
    {
        $this->api('production', '1', anonymous: true)->assertUnauthorized();
        $this->api('production', '1', token: 'incorrecto')->assertUnauthorized();
    }

    public function test_requires_the_user_parameter(): void
    {
        $this->getJson('/api/flags/production', ['Authorization' => 'Bearer '.$this->tokens['production']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user');
    }

    public function test_unknown_environment_returns_404(): void
    {
        $this->api('marte', '1')->assertNotFound();
    }

    public function test_returns_every_flag_as_boolean(): void
    {
        $this->api('development', '42')
            ->assertOk()
            ->assertExactJson([
                'application' => 'tienda',
                'environment' => 'development',
                'user' => '42',
                'role' => null,
                // En development todos están encendidos al 100% (seeder)
                'flags' => [
                    'ai-search' => true,
                    'dark-mode' => true,
                    'module-customers' => true,
                    'module-orders' => true,
                    'module-products' => true,
                    'new-checkout' => true,
                ],
                'notices' => [], // sin cortes programados con aviso
            ]);
    }

    public function test_disabled_flags_are_false(): void
    {
        // En production, dark-mode y ai-search están apagados (seeder)
        $this->api('production', '42')
            ->assertJsonPath('flags.dark-mode', false)
            ->assertJsonPath('flags.ai-search', false);
    }

    public function test_rollout_is_deterministic_and_matches_the_formula(): void
    {
        // new-checkout en production: encendido al 25%
        foreach (['1', '2', '3', '42', '1000'] as $userId) {
            $expected = crc32("new-checkout:{$userId}") % 100 < 25;

            // Dos llamadas -> mismo resultado (determinista)
            $this->api('production', $userId)->assertJsonPath('flags.new-checkout', $expected);
            $this->api('production', $userId)->assertJsonPath('flags.new-checkout', $expected);
        }
    }

    public function test_rollout_percentage_is_roughly_respected(): void
    {
        $evaluator = new FlagEvaluator;
        $inside = collect(range(1, 10000))
            ->filter(fn ($id) => $evaluator->inRollout('new-checkout', (string) $id, 25))
            ->count();

        // Con 10.000 usuarios, alrededor del 25% (margen amplio para la prueba)
        $this->assertGreaterThan(2200, $inside);
        $this->assertLessThan(2800, $inside);
    }

    public function test_config_is_cached_and_cleared_when_a_flag_changes(): void
    {
        $key = (new FlagEvaluator)->cacheKey($this->tienda->id, 'production');

        $this->api('production', '42')->assertJsonPath('flags.dark-mode', false);
        $this->assertTrue(Cache::has($key), 'La configuración debería quedar en caché');

        // Un release manager enciende dark-mode al 100% en production.
        $release = User::where('email', 'release@example.com')->first();
        $this->editFlag($release, 'dark-mode', 'production', [
            'enabled' => true, 'percentage' => 100, 'reason' => 'Lanzamiento completo',
        ])->assertSessionHasNoErrors();

        $this->assertFalse(Cache::has($key), 'La caché debería limpiarse al cambiar el flag');

        // La API ya responde el valor nuevo.
        $this->api('production', '42')->assertJsonPath('flags.dark-mode', true);
    }

    public function test_flag_limited_to_roles_is_only_on_for_those_roles(): void
    {
        // Ana (admin del portal) limita ai-search en development a Admin y Vendedor de la tienda.
        $this->editFlag($this->user('admin@example.com'), 'ai-search', 'development', [
            'enabled' => true, 'percentage' => 100, 'roles' => ['seller', 'admin'], 'reason' => 'Solo personal interno',
        ])->assertSessionHasNoErrors();

        $this->api('development', '42', role: 'admin')->assertJsonPath('flags.ai-search', true);
        $this->api('development', '42', role: 'seller')->assertJsonPath('flags.ai-search', true);
        $this->api('development', '42', role: 'viewer')->assertJsonPath('flags.ai-search', false);
        // Sin rol no se puede saber si le toca: apagado.
        $this->api('development', '42')->assertJsonPath('flags.ai-search', false);
        // Los flags sin roles siguen llegando a todos.
        $this->api('development', '42', role: 'viewer')->assertJsonPath('flags.dark-mode', true);
    }

    public function test_roles_and_percentage_are_combined(): void
    {
        $this->editFlag($this->user('admin@example.com'), 'new-checkout', 'development', [
            'enabled' => true, 'percentage' => 25, 'roles' => ['seller'], 'reason' => 'Piloto con vendedores',
        ])->assertSessionHasNoErrors();

        foreach (['1', '2', '3', '42', '1000'] as $userId) {
            $this->api('development', $userId, role: 'seller')
                ->assertJsonPath('flags.new-checkout', crc32("new-checkout:{$userId}") % 100 < 25);
            $this->api('development', $userId, role: 'admin')
                ->assertJsonPath('flags.new-checkout', false);
        }
    }

    public function test_unknown_roles_are_rejected_when_editing(): void
    {
        $this->editFlag($this->user('admin@example.com'), 'ai-search', 'development', [
            'enabled' => true, 'percentage' => 100, 'roles' => ['jefe'], 'reason' => 'Rol que no existe',
        ])->assertSessionHasErrors('roles.0');
    }

    public function test_a_module_can_be_turned_off_for_some_roles_while_the_team_keeps_it(): void
    {
        // Una sola copia de la tienda: se apaga Pedidos a Vendedor y Consulta mientras Admin trabaja en él.
        $this->editFlag($this->user('admin@example.com'), 'module-orders', 'development', [
            'enabled' => true, 'percentage' => 100, 'roles_mode' => 'except', 'roles' => ['seller', 'viewer'],
            'reason' => 'Arreglando el módulo de pedidos',
        ])->assertSessionHasNoErrors();

        // Se guarda como "solo los demás", que es lo que ya entienden los sistemas.
        $this->assertSame(['admin'], $this->tienda->features()->where('key', 'module-orders')->first()
            ->states()->whereRelation('environment', 'key', 'development')->first()->roles);

        $this->api('development', '42', role: 'admin')->assertJsonPath('flags.module-orders', true);
        $this->api('development', '42', role: 'seller')->assertJsonPath('flags.module-orders', false);
        $this->api('development', '42', role: 'viewer')->assertJsonPath('flags.module-orders', false);
        // Los otros módulos y los otros ambientes no cambian.
        $this->api('development', '42', role: 'viewer')->assertJsonPath('flags.module-products', true);
        $this->api('production', '42', role: 'viewer')->assertJsonPath('flags.module-orders', true);

        // "Todos los roles" lo vuelve a dar a todos.
        $this->editFlag($this->user('admin@example.com'), 'module-orders', 'development', [
            'enabled' => true, 'percentage' => 100, 'roles_mode' => 'all', 'roles' => ['seller'],
            'reason' => 'Pedidos listo otra vez',
        ])->assertSessionHasNoErrors();
        $this->api('development', '42', role: 'viewer')->assertJsonPath('flags.module-orders', true);
    }

    public function test_turning_off_for_all_roles_or_for_none_is_rejected(): void
    {
        foreach ([['admin', 'seller', 'viewer'], []] as $roles) {
            $this->editFlag($this->user('admin@example.com'), 'module-orders', 'development', [
                'enabled' => true, 'percentage' => 100, 'roles_mode' => 'except', 'roles' => $roles,
                'reason' => 'Apagar para todos',
            ])->assertSessionHasErrors('roles');
        }

        // Sin cambios: sigue llegando a todos.
        $this->api('development', '42', role: 'admin')->assertJsonPath('flags.module-orders', true);
    }

    public function test_a_developer_can_propose_turning_off_a_module_for_some_roles_in_production(): void
    {
        $this->actingAs($this->user('developer@example.com'))
            ->post('/flags/tienda/module-orders/production/propose', [
                'enabled' => true, 'percentage' => 100, 'roles_mode' => 'except', 'roles' => ['viewer'],
                'reason' => 'Consulta no debe ver Pedidos',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(['admin', 'seller'], ChangeRequestItem::latest('id')->firstOrFail()->new_value['roles']);
        // Hasta que se apruebe, no cambia nada.
        $this->api('production', '42', role: 'viewer')->assertJsonPath('flags.module-orders', true);
    }

    public function test_api_does_not_start_a_session(): void
    {
        $this->api('production', '42')->assertCookieMissing(config('session.cookie'));
    }

    public function test_each_request_is_counted_per_environment_and_day(): void
    {
        $this->api('production', '1')->assertOk();
        $this->api('production', '2')->assertOk();
        $this->api('staging', '1')->assertOk();
        $this->api('production', '1', token: 'incorrecto')->assertUnauthorized(); // no cuenta

        $counts = DB::table('application_requests')
            ->join('environments', 'environments.id', '=', 'application_requests.environment_id')
            ->where('application_id', $this->tienda->id)
            ->where('day', today()->toDateString())
            ->pluck('count', 'environments.key');

        $this->assertSame(['production' => 2, 'staging' => 1], $counts->map(fn ($c) => (int) $c)->sortKeys()->all());

        // El Dashboard lo muestra en la tarjeta de la aplicación.
        $this->actingAs($this->user('viewer@example.com'))->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('applications.0.key', 'tienda')
                ->where('applications.0.requests.today', 3)
                ->where('applications.0.requests.period', 3)
                ->has('applications.0.requests.per_day', 30)
                ->etc());
    }
}
