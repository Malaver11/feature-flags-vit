<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Environment;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\TestCase;

/**
 * Fase 3: auditoría.
 * Ejecutar con: php artisan test --filter=AuditLogTest
 */
class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->first();
    }

    public function test_reason_is_required(): void
    {
        $this->actingAs($this->user('admin@example.com'))
            ->patch('/flags/tienda/dark-mode/production', ['enabled' => true, 'percentage' => 10])
            ->assertSessionHasErrors('reason');
    }

    public function test_applied_change_is_logged_with_old_and_new_values(): void
    {
        $user = $this->user('release@example.com');
        $this->actingAs($user)->postJson('/flags/tienda/dark-mode/production/lock')->assertOk();

        $this->actingAs($user)
            ->withServerVariables(['REMOTE_ADDR' => '10.0.0.5'])
            ->patch('/flags/tienda/dark-mode/production', [
                'enabled' => true, 'percentage' => 10, 'reason' => 'Prueba en producción', 'version' => 1,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $log = AuditLog::latest('id')->first();

        $this->assertSame('applied', $log->result);
        $this->assertSame(['enabled' => false, 'percentage' => 0, 'roles' => [], 'users' => [], 'users_off' => []], $log->old_value);
        $this->assertSame(['enabled' => true, 'percentage' => 10, 'roles' => [], 'users' => [], 'users_off' => []], $log->new_value);
        $this->assertSame('Prueba en producción', $log->reason);
        $this->assertSame('10.0.0.5', $log->ip_address);
    }

    public function test_denied_attempt_is_logged_and_flag_is_unchanged(): void
    {
        $before = AuditLog::count();

        $this->actingAs($this->user('developer@example.com'))
            ->patch('/flags/tienda/dark-mode/production', ['enabled' => true, 'percentage' => 100])
            ->assertForbidden();

        $this->assertSame($before + 1, AuditLog::count());
        $log = AuditLog::latest('id')->first();
        $this->assertSame('denied', $log->result);
        $this->assertSame(['enabled' => true, 'percentage' => 100, 'roles' => [], 'users' => [], 'users_off' => []], $log->new_value);

        // El flag sigue apagado en producción.
        $this->assertDatabaseHas('environment_feature', [
            'feature_id' => $log->feature_id,
            'environment_id' => $log->environment_id,
            'enabled' => false,
        ]);
    }

    public function test_saving_without_changes_is_rejected(): void
    {
        // dark-mode en production ya está OFF al 0% (seeder)
        $this->actingAs($this->user('admin@example.com'))
            ->patch('/flags/tienda/dark-mode/production', ['enabled' => false, 'percentage' => 0, 'reason' => 'Sin cambios', 'version' => 1])
            ->assertSessionHasErrors('enabled');
    }

    public function test_audit_logs_cannot_be_updated_via_eloquent(): void
    {
        $log = AuditLog::first();

        $this->expectException(LogicException::class);
        $log->update(['reason' => 'manipulado']);
    }

    public function test_audit_logs_cannot_be_deleted_via_eloquent(): void
    {
        $this->expectException(LogicException::class);
        AuditLog::first()->delete();
    }

    public function test_database_trigger_blocks_raw_sql_delete(): void
    {
        $this->expectException(QueryException::class);
        DB::table('audit_logs')->delete();
    }

    public function test_history_page_can_be_filtered(): void
    {
        $this->actingAs($this->user('viewer@example.com'))
            ->get('/audit?result=denied')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('audit/Index')
                ->has('logs.data', 1) // el seeder crea 1 rechazado
                ->where('logs.data.0.result', 'denied')
            );
    }

    public function test_history_can_be_filtered_by_application_even_if_deleted(): void
    {
        $tiendaLogs = AuditLog::count();

        // Otra aplicación con un cambio en su historial, eliminada después.
        $almacen = Application::create(['name' => 'Almacén', 'key' => 'almacen']);
        $feature = $almacen->features()->create(['key' => 'module-stock', 'name' => 'Stock']);
        AuditLog::create([
            'user_id' => $this->user('admin@example.com')->id,
            'feature_id' => $feature->id,
            'environment_id' => Environment::where('key', 'production')->value('id'),
            'result' => AuditLog::RESULT_APPLIED,
            'old_value' => ['enabled' => true, 'percentage' => 100, 'roles' => []],
            'new_value' => ['enabled' => false, 'percentage' => 100, 'roles' => []],
            'reason' => 'Prueba del filtro',
            'ip_address' => '127.0.0.1',
        ]);
        $almacen->remove();
        $key = Application::withTrashed()->where('name', 'Almacén')->value('key');

        $viewer = $this->user('viewer@example.com');

        $this->actingAs($viewer)->get('/audit?application=tienda')
            ->assertInertia(fn (Assert $page) => $page
                ->where('logs.total', $tiendaLogs)
                ->where('options.applications', fn ($apps) => collect($apps)->contains('name', 'Almacén (eliminada)'))
                ->where('options.features', fn ($features) => collect($features)->contains('application', $key))
            );

        $this->actingAs($viewer)->get("/audit?application={$key}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('logs.total', 1)
                ->where('logs.data.0.application', 'Almacén (eliminada)')
            );
    }
}
