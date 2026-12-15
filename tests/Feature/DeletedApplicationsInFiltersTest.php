<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Las aplicaciones eliminadas salen en los filtros (Tablero, Historial, Problemas)
 * solo durante un plazo que elige el Admin (90 días por defecto). Su historial no se borra.
 */
class DeletedApplicationsInFiltersTest extends TestCase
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

    /** Una aplicación eliminada hace $days días. */
    private function deleted(string $key, int $days): Application
    {
        $app = Application::create(['key' => $key, 'name' => ucfirst($key)]);
        $app->delete();
        Application::withTrashed()->whereKey($app->id)->update(['deleted_at' => now()->subDays($days)]);

        return $app;
    }

    /** @return list<string> keys del filtro "Aplicación" de una página */
    private function filterKeys(string $url): array
    {
        $keys = [];
        $this->actingAs($this->user('admin@example.com'))->get($url)->assertOk()
            ->assertInertia(function (Assert $page) use (&$keys) {
                $keys = array_column($page->toArray()['props']['options']['applications'], 'key');
            });

        return $keys;
    }

    public function test_old_deleted_applications_leave_the_filters_after_the_default_90_days(): void
    {
        $this->deleted('reciente', 10);
        $this->deleted('antigua', 120);

        foreach (['/board', '/audit', '/errors'] as $url) {
            $keys = $this->filterKeys($url);
            $this->assertContains('tienda', $keys, $url);
            $this->assertContains('reciente', $keys, $url);
            $this->assertNotContains('antigua', $keys, $url);
            // Las eliminadas, al final.
            $this->assertSame('reciente', end($keys), $url);
        }
    }

    public function test_the_admin_changes_the_period_and_nothing_is_deleted(): void
    {
        $this->deleted('reciente', 10);
        $antigua = $this->deleted('antigua', 120);

        $this->actingAs($this->user('admin@example.com'))
            ->patch('/applications/settings', ['deleted_visible_days' => 365])
            ->assertSessionHasNoErrors();
        $this->assertSame('365', Setting::get(Application::DELETED_VISIBLE_DAYS_SETTING));
        $this->assertContains('antigua', $this->filterKeys('/board'));

        // 0 = ninguna eliminada en los filtros; siguen en la base.
        $this->patch('/applications/settings', ['deleted_visible_days' => 0])->assertSessionHasNoErrors();
        $keys = $this->filterKeys('/audit');
        $this->assertNotContains('reciente', $keys);
        $this->assertNotContains('antigua', $keys);
        $this->assertNotNull(Application::withTrashed()->find($antigua->id));

        // Un enlace antiguo que filtra por una oculta sigue funcionando.
        $this->get('/board?application=antigua')->assertOk();
    }

    public function test_only_the_admin_changes_the_period_and_sees_the_deleted_list(): void
    {
        $this->deleted('antigua', 120);

        foreach (['developer', 'release', 'viewer'] as $role) {
            $this->actingAs($this->user("{$role}@example.com"))
                ->patch('/applications/settings', ['deleted_visible_days' => 5])
                ->assertForbidden();
            $this->get('/applications')->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('deleted', null));
        }

        $this->actingAs($this->user('admin@example.com'))->get('/applications')->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('deleted.days', 90)
                ->where('deleted.applications.0.name', 'Antigua')
                ->where('deleted.applications.0.visible', false));

        $this->patch('/applications/settings', ['deleted_visible_days' => -1])
            ->assertSessionHasErrors('deleted_visible_days');
    }
}
