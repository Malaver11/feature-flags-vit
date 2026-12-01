<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Environment;
use App\Models\EnvironmentFeature;
use App\Models\User;
use App\Services\FlagEvaluator;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Apagar o encender varios flags de un ambiente a la vez.
 * Ejecutar con: php artisan test --filter=BulkFlagTest
 */
class BulkFlagTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = ['module-products', 'module-customers', 'module-orders', 'new-checkout', 'dark-mode', 'ai-search'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function bulk(User $user, string $env, bool $enabled, array $features = self::ALL)
    {
        return $this->actingAs($user)->post("/flags/tienda/bulk/{$env}", [
            'enabled' => $enabled,
            'features' => $features,
            'reason' => 'Mantenimiento programado',
        ]);
    }

    /** @return array<string, EnvironmentFeature> */
    private function states(string $env): array
    {
        return EnvironmentFeature::with('feature')
            ->whereRelation('environment', 'key', $env)
            ->get()
            ->keyBy('feature.key')
            ->all();
    }

    public function test_release_manager_turns_off_everything_in_production(): void
    {
        $tienda = Application::where('key', 'tienda')->first();
        $evaluator = app(FlagEvaluator::class);
        $evaluator->evaluate($tienda, Environment::where('key', 'production')->first(), '7', null);
        $before = collect($this->states('production'))->filter(fn ($state) => $state->enabled)->count();

        $this->bulk($this->user('release@example.com'), 'production', false)->assertRedirect();

        foreach ($this->states('production') as $state) {
            $this->assertFalse($state->enabled, $state->feature->key);
        }

        // Una entrada de historial por cada flag que cambió, con el motivo.
        $this->assertSame($before, AuditLog::where('reason', 'Cambio masivo: Mantenimiento programado')->count());
        // Los sistemas reciben el cambio al momento.
        $this->assertFalse(Cache::has($evaluator->cacheKey($tienda->id, 'production')));
    }

    public function test_turning_on_keeps_percentages_and_sends_zero_percent_flags_to_everyone(): void
    {
        $admin = $this->user('admin@example.com');
        $before = $this->states('staging');

        $this->bulk($admin, 'staging', false)->assertRedirect();
        $this->bulk($admin, 'staging', true)->assertRedirect();

        foreach ($this->states('staging') as $key => $state) {
            $this->assertTrue($state->enabled, $key);
            $expected = $before[$key]->percentage === 0 ? 100 : $before[$key]->percentage;
            $this->assertSame($expected, $state->percentage, $key);
            $this->assertSame($before[$key]->roles ?? [], $state->roles ?? [], $key);
        }
    }

    public function test_only_the_checked_flags_change(): void
    {
        $this->bulk($this->user('admin@example.com'), 'development', false, ['module-orders'])->assertRedirect();

        $states = $this->states('development');
        $this->assertFalse($states['module-orders']->enabled);
        $this->assertTrue($states['module-products']->enabled);
    }

    public function test_a_role_without_permission_is_denied_and_it_is_recorded(): void
    {
        $this->bulk($this->user('developer@example.com'), 'production', false)->assertForbidden();

        $this->assertTrue($this->states('production')['module-products']->enabled);
        $this->assertSame(count(self::ALL), AuditLog::where('result', AuditLog::RESULT_DENIED)
            ->where('reason', 'Cambio masivo: Mantenimiento programado')->count());
    }

    public function test_flags_someone_else_is_editing_are_skipped(): void
    {
        $developer = $this->user('developer@example.com');
        $this->actingAs($developer)->postJson('/flags/tienda/module-orders/staging/lock')->assertOk();

        $this->bulk($this->user('admin@example.com'), 'staging', false)->assertRedirect();

        $states = $this->states('staging');
        $this->assertTrue($states['module-orders']->enabled);
        $this->assertSame($developer->id, $states['module-orders']->locked_by);
        $this->assertFalse($states['module-products']->enabled);
    }

    private function everywhere(User $user, string $feature, bool $enabled, array $environments = ['development', 'staging', 'production'])
    {
        return $this->actingAs($user)->post("/flags/tienda/{$feature}/environments", [
            'enabled' => $enabled,
            'environments' => $environments,
            'reason' => 'Falla en pedidos',
        ]);
    }

    public function test_admin_turns_one_module_off_in_every_environment(): void
    {
        $this->everywhere($this->user('admin@example.com'), 'module-orders', false)->assertRedirect();

        foreach (['development', 'staging', 'production'] as $env) {
            $states = $this->states($env);
            $this->assertFalse($states['module-orders']->enabled, $env);
            $this->assertTrue($states['module-products']->enabled, $env); // los demás no se tocan
        }
        $this->assertSame(3, AuditLog::where('reason', 'Cambio masivo: Falla en pedidos')->count());
    }

    public function test_one_flag_everywhere_needs_permission_on_every_chosen_environment(): void
    {
        $developer = $this->user('developer@example.com');

        // Producción no es suya: no se cambia nada, ni siquiera desarrollo.
        $this->everywhere($developer, 'module-orders', false)->assertForbidden();
        $this->assertTrue($this->states('development')['module-orders']->enabled);
        $this->assertSame(1, AuditLog::where('result', AuditLog::RESULT_DENIED)
            ->where('reason', 'Cambio masivo: Falla en pedidos')->count());

        // Solo en los suyos, sí.
        $this->everywhere($developer, 'module-orders', false, ['development', 'staging'])->assertRedirect();
        $this->assertFalse($this->states('staging')['module-orders']->enabled);
        $this->assertTrue($this->states('production')['module-orders']->enabled);
    }

    public function test_a_reason_and_at_least_one_flag_are_required(): void
    {
        $this->actingAs($this->user('admin@example.com'))
            ->post('/flags/tienda/bulk/development', ['enabled' => false, 'features' => [], 'reason' => ''])
            ->assertSessionHasErrors(['features', 'reason']);
    }
}
