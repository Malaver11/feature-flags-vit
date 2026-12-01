<?php

namespace Tests\Feature;

use App\Models\EnvironmentFeature;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\EditsFlags;
use Tests\TestCase;

/**
 * Pruebas de la pantalla de feature flags.
 * Ejecutar con: php artisan test --filter=FeatureFlagTest
 */
class FeatureFlagTest extends TestCase
{
    // Base de datos limpia en cada prueba.
    use EditsFlags, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get('/flags')->assertRedirect('/login');
    }

    public function test_flags_page_lists_flags_and_environments(): void
    {
        $user = User::where('email', 'admin@example.com')->first();

        $this->actingAs($user)
            ->get('/flags?app=tienda')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('flags/Index')
                ->has('environments', 3)
                ->has('flags', 6)
            );
    }

    public function test_without_a_project_nothing_is_loaded_until_one_is_chosen(): void
    {
        $user = User::where('email', 'admin@example.com')->first();

        $this->actingAs($user)
            ->get('/flags')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('application', null)
                ->has('applications', 1)
                ->has('flags', 0)
            );
    }

    public function test_a_flag_can_be_updated(): void
    {
        $user = User::where('email', 'admin@example.com')->first();

        $this->editFlag($user, 'dark-mode', 'production', ['enabled' => true, 'percentage' => 30, 'reason' => 'Prueba de rollout'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $state = EnvironmentFeature::whereRelation('feature', 'key', 'dark-mode')
            ->whereRelation('environment', 'key', 'production')
            ->first();

        $this->assertTrue($state->enabled);
        $this->assertSame(30, $state->percentage);
    }

    public function test_percentage_must_be_between_0_and_100(): void
    {
        $user = User::where('email', 'admin@example.com')->first();

        $this->editFlag($user, 'dark-mode', 'production', ['enabled' => true, 'percentage' => 150, 'reason' => 'Prueba de rollout'])
            ->assertSessionHasErrors('percentage');
    }
}
