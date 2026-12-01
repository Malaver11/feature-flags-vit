<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Environment;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Instalación limpia: migrate --seed deja solo los ambientes y flags:admin crea el primer Admin.
 */
class CreateAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_installation_seeds_only_the_environments(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class); // se puede repetir sin duplicar

        $this->assertSame(['development', 'staging', 'production'], Environment::orderBy('sort_order')->pluck('key')->all());
        $this->assertSame(0, User::count());
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseCount('features', 0);
    }

    public function test_the_first_admin_is_created_from_the_console(): void
    {
        $this->artisan('flags:admin', ['--name' => 'Ana Pérez', '--email' => 'ana@empresa.com'])
            ->expectsQuestion('Contraseña', 'una-clave-segura')
            ->expectsQuestion('Repite la contraseña', 'una-clave-segura')
            ->assertSuccessful();

        $user = User::where('email', 'ana@empresa.com')->sole();
        $this->assertSame(Role::Admin, $user->role);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue(Hash::check('una-clave-segura', $user->password));
    }

    public function test_it_refuses_a_bad_password_or_a_taken_email(): void
    {
        $this->artisan('flags:admin', ['--name' => 'Ana', '--email' => 'ana@empresa.com'])
            ->expectsQuestion('Contraseña', 'corta')
            ->expectsQuestion('Repite la contraseña', 'otra')
            ->assertFailed();

        User::factory()->create(['email' => 'ana@empresa.com']);
        $this->artisan('flags:admin', ['--name' => 'Ana', '--email' => 'ana@empresa.com'])
            ->expectsQuestion('Contraseña', 'una-clave-segura')
            ->expectsQuestion('Repite la contraseña', 'una-clave-segura')
            ->assertFailed();

        $this->assertSame(1, User::count());
    }
}
