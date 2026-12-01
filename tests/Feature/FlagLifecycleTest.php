<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Environment;
use App\Models\Feature;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\EditsFlags;
use Tests\TestCase;

/**
 * Ciclo de vida de los flags: fecha de caducidad, archivar / restaurar y eliminar.
 *
 * - Archivar (Admin y Developer): sale de la lista y no se puede cambiar, pero los
 *   sistemas siguen recibiendo su valor.
 * - Eliminar (solo Admin, solo archivados): los sistemas dejan de recibirlo, no vuelve
 *   con la sincronización y el historial se conserva.
 *
 * Ejecutar con: php artisan test --filter=FlagLifecycleTest
 */
class FlagLifecycleTest extends TestCase
{
    use EditsFlags, RefreshDatabase;

    private Application $tienda;

    /** @var array<string, string> */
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

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function feature(string $key): Feature
    {
        return Feature::withTrashed()->where('key', $key)->firstOrFail();
    }

    /** @return array<string, bool> los flags que recibe la tienda en ese ambiente */
    private function apiFlags(string $env): array
    {
        return $this->getJson("/api/flags/{$env}?user=1", ['Authorization' => "Bearer {$this->tokens[$env]}"])
            ->assertOk()
            ->json('flags');
    }

    private function archive(string $email, string $key)
    {
        return $this->actingAs($this->user($email))->post("/flags/tienda/{$key}/archive");
    }

    public function test_an_archived_flag_leaves_the_list_but_systems_keep_its_value(): void
    {
        $this->archive('developer@example.com', 'new-checkout')->assertSessionHasNoErrors();

        $feature = $this->feature('new-checkout');
        $this->assertTrue($feature->isArchived());
        $this->assertSame($this->user('developer@example.com')->id, $feature->archived_by);

        $this->actingAs($this->user('admin@example.com'))->get('/flags?app=tienda')
            ->assertInertia(fn (Assert $page) => $page
                ->where('flags', fn ($flags) => collect($flags)->doesntContain('key', 'new-checkout'))
                ->where('archived.0.key', 'new-checkout')
                ->where('archived.0.archived_by', 'Diego Developer')
                ->where('archived.0.can_delete', true));

        // Sigue llegando con el mismo valor (encendido en desarrollo).
        $this->assertArrayHasKey('new-checkout', $this->apiFlags('development'));
        $this->assertTrue($this->apiFlags('development')['new-checkout']);
    }

    public function test_an_archived_flag_cannot_be_changed_until_it_is_restored(): void
    {
        $this->archive('admin@example.com', 'dark-mode')->assertSessionHasNoErrors();
        $admin = $this->user('admin@example.com');

        $this->actingAs($admin)->postJson('/flags/tienda/dark-mode/development/lock')->assertStatus(409);
        $this->actingAs($admin)->patch('/flags/tienda/dark-mode/development', [
            'enabled' => false, 'percentage' => 100, 'roles' => [], 'reason' => 'Apagar el archivado', 'version' => 1,
        ])->assertSessionHasErrors('enabled');
        $this->actingAs($admin)->post('/flags/tienda/dark-mode/environments', [
            'enabled' => false, 'environments' => ['development'], 'reason' => 'Apagar el archivado',
        ])->assertSessionHasErrors('enabled');

        // El cambio masivo del ambiente lo salta sin fallar.
        $this->actingAs($admin)->post('/flags/tienda/bulk/development', [
            'enabled' => false, 'features' => ['dark-mode', 'ai-search'], 'reason' => 'Apagar todo',
        ])->assertSessionHasNoErrors();
        $this->assertTrue($this->apiFlags('development')['dark-mode']);
        $this->assertFalse($this->apiFlags('development')['ai-search']);

        // Restaurado, vuelve a la lista y se puede cambiar.
        $this->actingAs($admin)->post('/flags/tienda/dark-mode/restore')->assertSessionHasNoErrors();
        $this->assertFalse($this->feature('dark-mode')->isArchived());
        $this->editFlag($admin, 'dark-mode', 'development', [
            'enabled' => false, 'percentage' => 100, 'roles' => [], 'reason' => 'Ya restaurado',
        ])->assertSessionHasNoErrors();
    }

    public function test_cannot_archive_with_pending_scheduled_changes(): void
    {
        $this->actingAs($this->user('admin@example.com'))->post('/flags/tienda/dark-mode/development/schedule', [
            'enabled' => false, 'run_at' => now()->addDay()->toIso8601String(), 'reason' => 'Apagar mañana',
        ])->assertSessionHasNoErrors();

        $this->archive('admin@example.com', 'dark-mode')->assertSessionHasErrors('archive');
        $this->assertFalse($this->feature('dark-mode')->isArchived());
    }

    public function test_viewers_and_release_managers_cannot_archive(): void
    {
        $this->archive('viewer@example.com', 'dark-mode')->assertForbidden();
        $this->archive('release@example.com', 'dark-mode')->assertForbidden();
    }

    public function test_only_the_admin_deletes_and_only_archived_flags(): void
    {
        $admin = $this->user('admin@example.com');

        // Sin archivar, no.
        $this->actingAs($admin)->delete('/flags/tienda/ai-search', ['confirmation' => 'ai-search'])->assertForbidden();

        $this->archive('admin@example.com', 'ai-search');

        // El Developer archiva, pero no elimina.
        $this->actingAs($this->user('developer@example.com'))
            ->delete('/flags/tienda/ai-search', ['confirmation' => 'ai-search'])->assertForbidden();

        // Hay que escribir la key.
        $this->actingAs($admin)->delete('/flags/tienda/ai-search', ['confirmation' => 'otra cosa'])
            ->assertSessionHasErrors('confirmation');
        $this->assertFalse($this->feature('ai-search')->trashed());

        $this->actingAs($admin)->delete('/flags/tienda/ai-search', ['confirmation' => 'ai-search'])
            ->assertSessionHasNoErrors();
        $this->assertTrue($this->feature('ai-search')->trashed());
        $this->assertSame($admin->id, $this->feature('ai-search')->deleted_by);
    }

    public function test_a_deleted_flag_is_no_longer_sent_does_not_come_back_and_keeps_its_history(): void
    {
        $admin = $this->user('admin@example.com');
        $this->editFlag($admin, 'ai-search', 'development', [
            'enabled' => false, 'percentage' => 100, 'roles' => [], 'reason' => 'Antes de quitarlo',
        ])->assertSessionHasNoErrors();
        $id = $this->feature('ai-search')->id;

        $this->archive('admin@example.com', 'ai-search');
        $this->actingAs($admin)->delete('/flags/tienda/ai-search', ['confirmation' => 'ai-search'])->assertSessionHasNoErrors();

        // La API ya no lo envía: el sistema usa su valor por defecto.
        $this->assertArrayNotHasKey('ai-search', $this->apiFlags('development'));

        // El sistema lo sigue declarando: no se crea otra vez (ni falla por la key repetida).
        $this->postJson('/api/sync', ['flags' => [['key' => 'ai-search', 'default' => false]]], [
            'Authorization' => "Bearer {$this->tokens['development']}",
        ])->assertOk()->assertJsonPath('created', []);
        $this->assertSame(1, Feature::withTrashed()->where('key', 'ai-search')->count());

        // El historial lo sigue mostrando.
        $this->assertTrue(AuditLog::where('feature_id', $id)->exists());
        $this->actingAs($admin)->get('/audit?feature='.$id)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('logs.data.0.feature', 'Búsqueda con IA (eliminado)')
                ->where('logs.data.0.can_revert', false));

        // Y el Tablero y el Dashboard no fallan.
        $this->actingAs($admin)->get('/board')->assertOk();
        $this->actingAs($admin)->get('/dashboard')->assertOk();
    }

    public function test_expiry_date_is_shown_in_the_list_and_the_dashboard(): void
    {
        $developer = $this->user('developer@example.com');

        $this->actingAs($developer)->patch('/flags/tienda/dark-mode/expiry', ['expires_on' => 'mañana'])
            ->assertSessionHasErrors('expires_on');

        $this->actingAs($developer)->patch('/flags/tienda/dark-mode/expiry', ['expires_on' => today()->addWeek()->toDateString()])
            ->assertSessionHasNoErrors();
        $this->actingAs($developer)->get('/flags?app=tienda')
            ->assertInertia(fn (Assert $page) => $page->where('flags', fn ($flags) => collect($flags)
                ->firstWhere('key', 'dark-mode')['expired'] === false));
        $this->actingAs($developer)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->has('alerts.expired', 0));

        // Llega el día: caducado.
        $this->travel(7)->days();
        $this->actingAs($developer)->get('/flags?app=tienda')
            ->assertInertia(fn (Assert $page) => $page->where('flags', fn ($flags) => collect($flags)
                ->firstWhere('key', 'dark-mode')['expired'] === true));
        $this->actingAs($developer)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->has('alerts.expired', 1)
                ->where('alerts.expired.0.key', 'dark-mode')
                ->where('alerts.expired.0.ago', 'hoy'));

        // Archivado ya no avisa; sin fecha, tampoco.
        $this->archive('developer@example.com', 'dark-mode');
        $this->actingAs($developer)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->has('alerts.expired', 0));

        $this->actingAs($developer)->patch('/flags/tienda/dark-mode/expiry', ['expires_on' => null])->assertSessionHasNoErrors();
        $this->assertNull($this->feature('dark-mode')->expires_on);

        $this->actingAs($this->user('viewer@example.com'))
            ->patch('/flags/tienda/dark-mode/expiry', ['expires_on' => today()->toDateString()])->assertForbidden();
    }
}
