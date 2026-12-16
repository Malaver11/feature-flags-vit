<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Environment;
use App\Models\Feature;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\EditsFlags;
use Tests\TestCase;

/**
 * Editor del mapa: renombrar, mover a otro módulo y crear grupos en el portal.
 * Lo acomodado a mano se mantiene con el sync y nunca cambia lo que reciben los sistemas.
 *
 * Ejecutar con: php artisan test --filter=FlagMapTest
 */
class FlagMapTest extends TestCase
{
    use EditsFlags, RefreshDatabase;

    private Application $ventas;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);

        $this->ventas = Application::create(['key' => 'ventas', 'name' => 'Ventas VIT']);
        $this->ventas->approve($this->user('admin@example.com'));
        $this->token = $this->ventas->issueToken(Environment::where('key', 'development')->firstOrFail());

        $this->sync([
            ['key' => 'modulo-facturas', 'name' => 'Facturas', 'default' => true, 'parent' => null],
            ['key' => 'modulo-facturas-anular', 'name' => 'Anular', 'default' => true, 'parent' => 'modulo-facturas'],
            ['key' => 'modulo-clientes', 'name' => 'Clientes', 'default' => true, 'parent' => null],
            ['key' => 'modulo-viejo', 'name' => 'Viejo', 'default' => false, 'parent' => null],
        ])->assertOk();
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    private function feature(string $key): Feature
    {
        return $this->ventas->features()->where('key', $key)->firstOrFail();
    }

    /** @param  list<array<string, mixed>>  $flags */
    private function sync(array $flags): TestResponse
    {
        return $this->postJson('/api/sync', ['flags' => $flags], ['Authorization' => "Bearer {$this->token}"]);
    }

    /** @return array<string, bool> */
    private function apiFlags(): array
    {
        return $this->getJson('/api/flags/development?user=1', ['Authorization' => "Bearer {$this->token}"])
            ->assertOk()
            ->json('flags');
    }

    /** @param  array<string, mixed>  $data */
    private function organize(string $key, array $data, string $as = 'developer@example.com'): TestResponse
    {
        return $this->actingAs($this->user($as))->patch("/flags/ventas/{$key}/map", $data);
    }

    public function test_a_renamed_and_moved_module_keeps_its_place_after_the_sync(): void
    {
        $this->organize('modulo-facturas-anular', ['name' => 'Anular factura', 'parent' => 'modulo-clientes'])
            ->assertSessionHasNoErrors();

        // El sistema vuelve a informar lo suyo: no pisa lo acomodado.
        $this->sync([
            ['key' => 'modulo-facturas-anular', 'name' => 'Anular', 'default' => true, 'parent' => 'modulo-facturas'],
        ])->assertOk();

        $feature = $this->feature('modulo-facturas-anular');
        $this->assertSame('Anular factura', $feature->name);
        $this->assertSame('modulo-clientes', $feature->parent_key);

        $this->actingAs($this->user('admin@example.com'))->get('/flags?app=ventas')
            ->assertInertia(fn (Assert $page) => $page
                ->where('canOrganize', true)
                ->where('flags', function ($flags) {
                    $flag = collect($flags)->firstWhere('key', 'modulo-facturas-anular');

                    return $flag['name_edited_by'] === 'Diego Developer'
                        && $flag['parent_edited_by'] === 'Diego Developer'
                        && $flag['system_name'] === 'Anular'
                        && $flag['system_parent'] === 'modulo-facturas';
                }));
    }

    public function test_going_back_to_what_the_system_detects(): void
    {
        $this->organize('modulo-facturas-anular', ['name' => 'Anular factura', 'parent' => null])
            ->assertSessionHasNoErrors();

        $this->organize('modulo-facturas-anular', ['name' => '', 'parent_from_system' => true])
            ->assertSessionHasNoErrors();

        $feature = $this->feature('modulo-facturas-anular');
        $this->assertSame('Anular', $feature->name);
        $this->assertSame('modulo-facturas', $feature->parent_key);
        $this->assertNull($feature->name_edited_at);
        $this->assertNull($feature->parent_edited_at);

        // Y el sistema vuelve a decidirlo.
        $this->sync([['key' => 'modulo-facturas-anular', 'name' => 'Anular (nuevo)', 'parent' => null]])->assertOk();
        $this->assertSame('Anular (nuevo)', $this->feature('modulo-facturas-anular')->name);
        $this->assertNull($this->feature('modulo-facturas-anular')->parent_key);
    }

    public function test_a_group_collects_modules_without_changing_what_systems_receive(): void
    {
        $before = $this->apiFlags();

        $this->actingAs($this->user('developer@example.com'))
            ->post('/flags/ventas/groups', ['name' => 'Ventas'])
            ->assertSessionHasNoErrors();

        $group = $this->feature('modulo-ventas');
        $this->assertTrue($group->created_in_portal);
        $this->assertSame(3, $group->states()->where('enabled', true)->where('percentage', 100)->count());

        $this->organize('modulo-facturas', ['name' => '', 'parent' => 'modulo-ventas'])->assertSessionHasNoErrors();
        $this->organize('modulo-clientes', ['name' => '', 'parent' => 'modulo-ventas'])->assertSessionHasNoErrors();

        $after = $this->apiFlags();
        $this->assertTrue($after['modulo-ventas']);
        unset($after['modulo-ventas']);
        // Lo que recibe cada flag no cambia; el orden de la lista da igual.
        ksort($before);
        ksort($after);
        $this->assertSame($before, $after);

        // Un grupo no está en el código: nunca sale como "sin uso".
        $this->travel(40)->days();
        $this->assertFalse(Feature::unused()->whereKey($group->id)->exists());

        // Mismo nombre otra vez: ya existe.
        $this->actingAs($this->user('developer@example.com'))
            ->post('/flags/ventas/groups', ['name' => 'Ventas'])
            ->assertSessionHasErrors('name');
    }

    public function test_it_will_not_move_into_or_out_of_a_module_that_is_off_or_limited(): void
    {
        // "Viejo" está apagado: meter Clientes dentro lo apagaría.
        $this->organize('modulo-clientes', ['parent' => 'modulo-viejo'])->assertSessionHasErrors('parent');
        $this->assertNull($this->feature('modulo-clientes')->parent_key);

        // Facturas al 50 % en Pruebas: sacar Anular de ahí lo cambiaría.
        $this->feature('modulo-facturas')->states()
            ->whereRelation('environment', 'key', 'staging')
            ->update(['percentage' => 50]);
        $this->organize('modulo-facturas-anular', ['parent' => null])->assertSessionHasErrors('parent');
        $this->assertSame('modulo-facturas', $this->feature('modulo-facturas-anular')->parent_key);
    }

    public function test_it_will_not_put_a_module_inside_itself_or_what_it_contains(): void
    {
        $this->organize('modulo-facturas', ['parent' => 'modulo-facturas'])->assertSessionHasErrors('parent');
        $this->organize('modulo-facturas', ['parent' => 'modulo-facturas-anular'])->assertSessionHasErrors('parent');
        $this->organize('modulo-facturas', ['parent' => 'no-existe'])->assertSessionHasErrors('parent');
    }

    public function test_only_admin_and_developer_can_organize(): void
    {
        foreach (['release@example.com', 'viewer@example.com'] as $email) {
            $this->organize('modulo-clientes', ['name' => 'Otro'], $email)->assertForbidden();
            $this->actingAs($this->user($email))->post('/flags/ventas/groups', ['name' => 'X'])->assertForbidden();
        }

        $this->assertSame('Clientes', $this->feature('modulo-clientes')->name);
    }
}
