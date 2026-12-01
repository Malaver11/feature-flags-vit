<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Environment;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Feature Flags muestra qué ambientes lee de verdad algún sistema de la aplicación
 * (por el último uso del token de cada ambiente). Un cambio en un ambiente que nadie
 * lee no lo nota ningún sistema: es lo que confundió al probar los roles en Producción.
 *
 * Ejecutar con: php artisan test --filter=EnvironmentReadersTest
 */
class EnvironmentReadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_environments_queried_with_their_token_are_marked_as_read(): void
    {
        $this->seed(DemoSeeder::class);
        $tienda = Application::where('key', 'tienda')->firstOrFail();
        $development = $tienda->issueToken(Environment::where('key', 'development')->firstOrFail());
        $tienda->issueToken(Environment::where('key', 'production')->firstOrFail()); // generado pero sin usar

        $admin = User::where('email', 'admin@example.com')->firstOrFail();

        // Nadie ha consultado todavía.
        $this->actingAs($admin)->get('/flags?app=tienda')
            ->assertInertia(fn (Assert $page) => $page
                ->where('readers.development', null)
                ->where('readers.staging', null)
                ->where('readers.production', null));

        // La tienda consulta Desarrollo con su token.
        $this->getJson('/api/flags/development?user=1', ['Authorization' => "Bearer {$development}"])->assertOk();

        $this->actingAs($admin)->get('/flags?app=tienda')
            ->assertInertia(fn (Assert $page) => $page
                ->where('readers.development.recent', true)
                ->where('readers.staging', null)
                ->where('readers.production', null));

        // Hace más de un día: se sigue mostrando cuándo, pero ya no cuenta como "lo lee".
        $this->travel(2)->days();
        $this->actingAs($admin)->get('/flags?app=tienda')
            ->assertInertia(fn (Assert $page) => $page
                ->where('readers.development.recent', false)
                ->where('readers.development.last', 'hace 2 días'));
    }
}
