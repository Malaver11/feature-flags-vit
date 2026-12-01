<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\ChangeRequest;
use App\Models\User;
use App\Notifications\FlagsChanged;
use App\Notifications\ProposalDecided;
use App\Notifications\ProposalSubmitted;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\EditsFlags;
use Tests\TestCase;

/**
 * Punto 7: avisos por correo de los cambios en producción y de las propuestas.
 * Punto 8: verificación en dos pasos obligatoria para el Admin y copias de seguridad.
 */
class NotificationsAndSecurityTest extends TestCase
{
    use EditsFlags, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    // ---------------- 7. Avisos ----------------

    public function test_a_production_change_emails_admins_and_release_managers_but_not_its_author(): void
    {
        Notification::fake();
        config(['flags.notify.emails' => ['equipo@example.com']]);

        $this->editFlag($this->user('release@example.com'), 'new-checkout', 'production', [
            'enabled' => false, 'percentage' => 25, 'reason' => 'Falla el cobro',
        ])->assertSessionHasNoErrors();

        Notification::assertSentTo($this->user('admin@example.com'), FlagsChanged::class,
            fn (FlagsChanged $n) => count($n->logs) === 1 && $n->logs[0]->feature->key === 'new-checkout');
        Notification::assertNotSentTo($this->user('release@example.com'), FlagsChanged::class); // lo hizo ella
        Notification::assertNotSentTo($this->user('developer@example.com'), FlagsChanged::class);
        Notification::assertSentOnDemand(FlagsChanged::class,
            fn ($n, $channels, AnonymousNotifiable $to) => $to->routes['mail'] === 'equipo@example.com');
    }

    public function test_a_bulk_change_is_a_single_email_and_other_environments_send_none(): void
    {
        Notification::fake();

        $this->actingAs($this->user('admin@example.com'))
            ->post('/flags/tienda/bulk/production', [
                'enabled' => false,
                'features' => ['module-products', 'module-customers', 'module-orders'],
                'reason' => 'Mantenimiento general',
            ])->assertSessionHasNoErrors();

        Notification::assertSentToTimes($this->user('release@example.com'), FlagsChanged::class, 1);
        Notification::assertSentTo($this->user('release@example.com'), FlagsChanged::class, fn (FlagsChanged $n) => count($n->logs) === 3);

        // En staging no se avisa (config: solo production).
        Notification::fake();
        $this->editFlag($this->user('developer@example.com'), 'new-checkout', 'staging', [
            'enabled' => false, 'percentage' => 100, 'reason' => 'Prueba en staging',
        ]);
        Notification::assertNothingSent();
    }

    public function test_scheduled_changes_are_also_announced(): void
    {
        Notification::fake();

        $this->actingAs($this->user('release@example.com'))->post('/flags/tienda/new-checkout/production/schedule', [
            'enabled' => false, 'run_at' => now()->addHour()->toIso8601String(), 'reason' => 'Fin de la campaña',
        ]);
        $this->travel(2)->hours();
        $this->artisan('flags:run-scheduled');

        Notification::assertSentTo($this->user('admin@example.com'), FlagsChanged::class);
    }

    public function test_proposals_notify_approvers_and_then_the_proposer(): void
    {
        Notification::fake();

        $this->actingAs($this->user('developer@example.com'))->post('/flags/tienda/new-checkout/production/propose', [
            'enabled' => true, 'percentage' => 50, 'roles' => [], 'reason' => 'Subimos al 50',
        ])->assertSessionHasNoErrors();

        Notification::assertSentTo($this->user('release@example.com'), ProposalSubmitted::class);
        Notification::assertSentTo($this->user('admin@example.com'), ProposalSubmitted::class);
        Notification::assertNotSentTo($this->user('viewer@example.com'), ProposalSubmitted::class);

        $proposal = ChangeRequest::latest('id')->firstOrFail();
        $this->actingAs($this->user('release@example.com'))->post("/approvals/{$proposal->id}/reject", ['note' => 'Esperemos al lunes']);

        Notification::assertSentTo($this->user('developer@example.com'), ProposalDecided::class,
            fn (ProposalDecided $n) => $n->proposal->status === ChangeRequest::STATUS_REJECTED);
    }

    public function test_the_change_email_reads_well(): void
    {
        $this->editFlag($this->user('release@example.com'), 'new-checkout', 'production', [
            'enabled' => true, 'percentage' => 50, 'reason' => 'Subimos al 50',
        ]);

        $log = AuditLog::latest('id')->firstOrFail();
        $mail = (new FlagsChanged([$log]))->toMail($this->user('admin@example.com'));

        $this->assertSame('Nuevo checkout en Producción (Tienda)', $mail->subject);
        $this->assertStringContainsString('ON · 25 % → ON · 50 % — Rita Release: Subimos al 50', implode("\n", $mail->introLines));
    }

    // ---------------- 8. Verificación en dos pasos ----------------

    public function test_an_admin_without_two_factor_can_only_reach_security_settings(): void
    {
        config(['flags.require_two_factor' => ['admin']]);
        $admin = $this->user('admin@example.com');

        $this->actingAs($admin)->get('/dashboard')->assertRedirect(route('security.edit'));
        $this->actingAs($admin)->get('/flags')->assertRedirect(route('security.edit'));
        // Seguridad pide confirmar la contraseña (como siempre); ese paso también se permite.
        $this->actingAs($admin)->get(route('security.edit'))->assertRedirect(route('password.confirm'));
        $this->actingAs($admin)->get(route('password.confirm'))->assertOk();
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))->assertOk();

        // Los demás roles no lo necesitan.
        $this->actingAs($this->user('developer@example.com'))->get('/dashboard')->assertOk();

        // Con la verificación activada, entra normalmente.
        $admin->forceFill(['two_factor_secret' => encrypt('x'), 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($admin->fresh())->get('/dashboard')->assertOk();
    }

    // ---------------- 8. Copias de seguridad ----------------

    public function test_backup_creates_a_compressed_dump_and_keeps_the_latest(): void
    {
        $dir = storage_path('framework/testing/backups');
        File::deleteDirectory($dir);
        config(['flags.backup.path' => $dir, 'flags.backup.keep_days' => 2]);

        // Una copia de hace 5 días, que el comando debe borrar, y una de ayer, que se queda.
        File::ensureDirectoryExists($dir);
        File::put("{$dir}/feature_flags_test-2020-01-01-0300.sql.gz", 'vieja');
        File::put("{$dir}/feature_flags_test-2020-01-02-0300.sql.gz", 'vieja');
        touch("{$dir}/feature_flags_test-2020-01-01-0300.sql.gz", now()->subDays(5)->getTimestamp());
        touch("{$dir}/feature_flags_test-2020-01-02-0300.sql.gz", now()->subDay()->getTimestamp());

        $this->artisan('flags:backup')->assertSuccessful();

        $files = File::glob("{$dir}/*.sql.gz");
        $this->assertCount(2, $files); // la nueva y la de ayer
        $this->assertFileDoesNotExist("{$dir}/feature_flags_test-2020-01-01-0300.sql.gz");

        $new = collect($files)->sort()->last();
        $this->assertStringContainsString('CREATE TABLE', (string) gzdecode((string) file_get_contents($new)));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($new)), -4));

        File::deleteDirectory($dir);
    }

    public function test_the_dashboard_warns_the_admin_when_there_is_no_recent_backup(): void
    {
        $dir = storage_path('framework/testing/backups-empty');
        File::deleteDirectory($dir);
        config(['flags.backup.path' => $dir]);

        $this->actingAs($this->user('admin@example.com'))->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('alerts.backup.last', null));
        $this->actingAs($this->user('release@example.com'))->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('alerts.backup', null));

        File::ensureDirectoryExists($dir);
        File::put("{$dir}/feature_flags-hoy.sql.gz", 'x');
        $this->actingAs($this->user('admin@example.com'))->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('alerts.backup', null));

        File::deleteDirectory($dir);
    }
}
