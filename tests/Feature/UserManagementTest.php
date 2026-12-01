<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\EnvironmentFeature;
use App\Models\User;
use App\Notifications\UserInvited;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Página Usuarios: solo el Admin crea usuarios con su rol, se lo cambia,
 * los desactiva o los elimina. Nadie puede tocarse a sí mismo.
 */
class UserManagementTest extends TestCase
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

    private function admin(): User
    {
        return $this->user('admin@example.com');
    }

    public function test_only_admin_sees_the_users_page(): void
    {
        $this->actingAs($this->admin())
            ->get('/users')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('users/Index')
                ->has('users', 4)
                ->has('roles', 4));

        foreach (['developer@example.com', 'release@example.com', 'viewer@example.com'] as $email) {
            $this->actingAs($this->user($email))->get('/users')->assertForbidden();
        }
    }

    public function test_admin_creates_a_user_with_its_role_and_sends_the_invitation(): void
    {
        Notification::fake();

        $this->actingAs($this->admin())
            ->post('/users', ['name' => 'Nora Nueva', 'email' => 'nora@example.com', 'role' => 'release_manager'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $nora = $this->user('nora@example.com');
        $this->assertSame(Role::ReleaseManager, $nora->role);
        $this->assertNull($nora->email_verified_at); // pendiente hasta que elija contraseña

        Notification::assertSentTo($nora, UserInvited::class);
    }

    public function test_the_invited_user_sets_a_password_and_can_log_in(): void
    {
        Notification::fake();

        $this->actingAs($this->admin())
            ->post('/users', ['name' => 'Nora Nueva', 'email' => 'nora@example.com', 'role' => 'developer']);
        auth()->logout();

        $nora = $this->user('nora@example.com');
        $url = null;
        Notification::assertSentTo($nora, UserInvited::class, function (UserInvited $n) use (&$url) {
            $url = $n->url;

            return true;
        });

        // El enlace es el del restablecimiento: /reset-password/{token}?email=...
        $token = basename(parse_url($url, PHP_URL_PATH));
        $this->get($url)->assertOk();

        $this->post('/reset-password', [
            'token' => $token,
            'email' => 'nora@example.com',
            'password' => 'una-clave-larga',
            'password_confirmation' => 'una-clave-larga',
        ])->assertSessionHasNoErrors();

        $this->assertNotNull($nora->fresh()->email_verified_at);

        $this->post('/login', ['email' => 'nora@example.com', 'password' => 'una-clave-larga']);
        $this->assertAuthenticatedAs($nora);
        $this->get('/dashboard')->assertOk();
    }

    public function test_only_admin_creates_users(): void
    {
        $this->actingAs($this->user('developer@example.com'))
            ->post('/users', ['name' => 'X', 'email' => 'x@example.com', 'role' => 'admin'])
            ->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'x@example.com']);
    }

    public function test_validates_email_and_role(): void
    {
        $this->actingAs($this->admin())
            ->post('/users', ['name' => 'Copia', 'email' => 'viewer@example.com', 'role' => 'jefe'])
            ->assertSessionHasErrors(['email', 'role']);
    }

    public function test_admin_changes_the_role_of_another_user(): void
    {
        $viewer = $this->user('viewer@example.com');

        $this->actingAs($this->admin())
            ->patch("/users/{$viewer->id}", ['role' => 'developer'])
            ->assertRedirect();

        $this->assertSame(Role::Developer, $viewer->fresh()->role);
    }

    public function test_admin_cannot_change_deactivate_or_delete_itself(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->patch("/users/{$admin->id}", ['role' => 'viewer'])->assertForbidden();
        $this->actingAs($admin)->post("/users/{$admin->id}/deactivate")->assertForbidden();
        $this->actingAs($admin)->delete("/users/{$admin->id}")->assertForbidden();

        $this->assertSame(Role::Admin, $admin->fresh()->role);
    }

    public function test_a_deactivated_user_is_logged_out_and_cannot_log_in(): void
    {
        $viewer = $this->user('viewer@example.com');

        $this->actingAs($this->admin())->post("/users/{$viewer->id}/deactivate")->assertRedirect();
        $this->assertNotNull($viewer->fresh()->deactivated_at);

        // Con la sesión ya abierta: lo saca en la siguiente petición.
        $this->actingAs($viewer->fresh())->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();

        // Y aunque ponga bien la contraseña, no se queda dentro.
        $this->post('/login', ['email' => 'viewer@example.com', 'password' => 'password']);
        $this->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();

        $this->actingAs($this->admin())->post("/users/{$viewer->id}/activate");
        $this->assertNull($viewer->fresh()->deactivated_at);
    }

    public function test_a_user_without_history_can_be_deleted(): void
    {
        $viewer = $this->user('viewer@example.com');
        AuditLog::where('user_id', $viewer->id)->exists() && $this->markTestSkipped('El seeder le dio historial.');

        $this->actingAs($this->admin())->delete("/users/{$viewer->id}")->assertRedirect();

        $this->assertModelMissing($viewer);
    }

    public function test_a_user_with_history_is_not_deleted(): void
    {
        $developer = $this->user('developer@example.com');
        AuditLog::create([
            'user_id' => $developer->id,
            'feature_id' => EnvironmentFeature::first()->feature_id,
            'environment_id' => EnvironmentFeature::first()->environment_id,
            'result' => AuditLog::RESULT_APPLIED,
            'ip_address' => '127.0.0.1',
        ]);

        $this->actingAs($this->admin())->delete("/users/{$developer->id}")->assertRedirect();

        $this->assertModelExists($developer);
    }
}
