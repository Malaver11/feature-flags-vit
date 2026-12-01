<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\BackupSettings;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Página "Copias de seguridad" (solo Admin): elegir la hora de la copia diaria,
 * hacer una ahora y descargarlas.
 */
class BackupTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);

        $this->dir = storage_path('framework/testing/backups-page');
        File::deleteDirectory($this->dir);
        config(['flags.backup.path' => $this->dir, 'flags.backup.at' => '03:00', 'flags.backup.keep_days' => 14]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    public function test_only_the_admin_sees_the_page(): void
    {
        $this->actingAs($this->user('admin@example.com'))->get('/backups')
            ->assertInertia(fn (Assert $page) => $page
                ->component('backups/Index')
                ->where('settings.at', '03:00')
                ->where('settings.timezone', 'UTC')
                ->where('settings.keep_days', 14)
                ->has('backups', 0));

        foreach (['developer@example.com', 'release@example.com', 'viewer@example.com'] as $email) {
            $this->actingAs($this->user($email))->get('/backups')->assertForbidden();
            $this->actingAs($this->user($email))->post('/backups')->assertForbidden();
            $this->actingAs($this->user($email))
                ->patch('/backups/settings', ['at' => '09:00', 'timezone' => 'UTC', 'keep_days' => 5])
                ->assertForbidden();
        }
    }

    public function test_the_admin_changes_the_time_in_their_timezone(): void
    {
        $this->actingAs($this->user('admin@example.com'))
            ->patch('/backups/settings', ['at' => '09:00', 'timezone' => 'America/Caracas', 'keep_days' => 7])
            ->assertRedirect('/backups');

        $settings = app(BackupSettings::class);
        $this->assertSame('09:00', $settings->at());
        $this->assertSame('America/Caracas', $settings->timezone());
        $this->assertSame(7, $settings->keepDays());

        // 09:00 en Caracas (UTC-4) son las 13:00 UTC.
        $this->travelTo('2026-11-04 13:00:30');
        $this->assertTrue($settings->isDue());
        $this->assertSame('2026-11-05T13:00:00+00:00', $settings->nextRun()->toIso8601String());

        $this->travelTo('2026-11-04 09:00:00');
        $this->assertFalse($settings->isDue());
        $this->assertSame('2026-11-04T13:00:00+00:00', $settings->nextRun()->toIso8601String());
    }

    public function test_the_settings_are_validated(): void
    {
        $this->actingAs($this->user('admin@example.com'))
            ->patch('/backups/settings', ['at' => '25:00', 'timezone' => 'Marte/Olimpo', 'keep_days' => 0])
            ->assertSessionHasErrors(['at', 'timezone', 'keep_days']);

        $this->assertSame(0, Setting::count());
    }

    public function test_the_admin_makes_a_backup_now_and_downloads_it(): void
    {
        $admin = $this->user('admin@example.com');

        $this->actingAs($admin)->post('/backups')->assertRedirect('/backups');

        $files = File::glob("{$this->dir}/*.sql.gz");
        $this->assertCount(1, $files);
        $name = basename($files[0]);

        $this->actingAs($admin)->get('/backups')
            ->assertInertia(fn (Assert $page) => $page->where('backups.0.name', $name));

        $this->actingAs($admin)->get("/backups/{$name}")->assertOk()->assertDownload($name);
        $this->actingAs($admin)->get('/backups/no-existe.sql.gz')->assertNotFound();
        $this->actingAs($this->user('viewer@example.com'))->get("/backups/{$name}")->assertForbidden();
    }

    public function test_the_backup_deletes_the_ones_older_than_the_days_the_admin_chose(): void
    {
        app(BackupSettings::class)->save('03:00', 'UTC', 7);

        File::ensureDirectoryExists($this->dir);
        $old = "{$this->dir}/feature_flags_test-2026-10-01-0300.sql.gz";
        $recent = "{$this->dir}/feature_flags_test-2026-11-01-0300.sql.gz";
        File::put($old, 'vieja');
        File::put($recent, 'reciente');
        touch($old, now()->subDays(8)->getTimestamp());
        touch($recent, now()->subDays(3)->getTimestamp());

        $this->artisan('flags:backup')->assertSuccessful();

        $this->assertFileDoesNotExist($old); // más de 7 días
        $this->assertFileExists($recent);
        $this->assertCount(2, File::glob("{$this->dir}/*.sql.gz"));
    }
}
