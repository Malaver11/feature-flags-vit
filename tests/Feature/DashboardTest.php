<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\EnvironmentFeature;
use App\Models\Feature;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_visit_the_dashboard()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));
        $response->assertOk();
    }

    public function test_alerts_show_what_needs_attention(): void
    {
        $this->seed(DemoSeeder::class);

        // Pendiente de aprobar, una aprobada que nunca se conectó y un módulo
        // apagado en producción.
        Application::create(['name' => 'Almacén', 'key' => 'almacen']);
        Application::where('key', 'tienda')->update(['last_seen_at' => now()->subDays(3)]);
        EnvironmentFeature::whereRelation('feature', 'key', 'module-orders')
            ->whereRelation('environment', 'key', 'production')
            ->update(['enabled' => false]);

        $this->actingAs(User::where('email', 'admin@example.com')->first())
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard')
                ->where('alerts.pending.0.name', 'Almacén')
                ->where('alerts.pending.0.can_approve', true)
                ->where('alerts.silent.0.key', 'tienda')
                ->has('alerts.modules_off', 1)
                ->where('alerts.modules_off.0.key', 'module-orders')
                ->has('applications', 2)
                ->has('activity.per_day', 30)
                ->etc()
            );
    }

    public function test_summary_counts_flags_on_per_environment(): void
    {
        $this->seed(DemoSeeder::class);

        $this->actingAs(User::where('email', 'viewer@example.com')->first())
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('applications.0.key', 'tienda')
                ->where('applications.0.flags', 6)
                ->where('applications.0.environments', fn ($envs) => collect($envs)->every(
                    fn ($env) => $env['total'] === 6 && $env['on'] >= 3 && $env['on'] <= 6,
                ))
                ->etc()
            );
    }

    public function test_flags_the_code_no_longer_uses_are_listed(): void
    {
        $this->seed(DemoSeeder::class);
        $this->travelTo(now()->addDays(60)); // ya hay más de 30 días con datos de uso

        $features = Feature::whereRelation('application', 'key', 'tienda')->get()->keyBy('key');
        $features['new-checkout']->forceFill(['last_used_at' => now()->subDays(40)])->save();
        $features['dark-mode']->forceFill(['last_used_at' => now()->subDays(2)])->save();
        Feature::whereRelation('application', 'key', 'tienda')
            ->whereNotIn('key', ['new-checkout', 'dark-mode'])
            ->update(['last_used_at' => now()->subHour()]);

        $this->actingAs(User::where('email', 'admin@example.com')->first())
            ->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('alerts.unused', 1)
                ->where('alerts.unused.0.application_key', 'tienda')
                ->has('alerts.unused.0.flags', 1)
                ->where('alerts.unused.0.flags.0.key', 'new-checkout')
                ->etc()
            );

        $this->actingAs(User::where('email', 'admin@example.com')->first())
            ->get('/flags?app=tienda')
            ->assertInertia(fn (Assert $page) => $page
                ->where('flags', fn ($flags) => collect($flags)->firstWhere('key', 'new-checkout')['unused'] === true
                    && collect($flags)->firstWhere('key', 'dark-mode')['unused'] === false)
                ->etc()
            );
    }

    public function test_never_used_flags_wait_until_there_is_enough_usage_data(): void
    {
        $this->seed(DemoSeeder::class);
        Feature::query()->update(['created_at' => now()->subYear()]);

        // Sin uso registrado, pero los clientes aún no llevan 30 días informando.
        $this->travelTo(Carbon::parse(Feature::USAGE_TRACKED_SINCE)->addDays(10));
        $this->assertSame(0, Feature::unused()->count());

        $this->travelTo(Carbon::parse(Feature::USAGE_TRACKED_SINCE)->addDays(31));
        $this->assertSame(Feature::count(), Feature::unused()->count());
    }
}
