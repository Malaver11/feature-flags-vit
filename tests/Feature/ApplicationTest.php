<?php

namespace Tests\Feature;

use App\Models\Application;
use App\Models\Feature;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\EditsFlags;
use Tests\TestCase;

/**
 * Conexión de aplicaciones:
 *  Admin/Developer crea la aplicación en el portal -> token -> pendiente
 *  -> el sistema informa sus flags (POST /api/sync) -> un Admin aprueba -> recibe sus flags
 *
 * Cada token es de un ambiente: el que se crea con la aplicación, de desarrollo.
 */
class ApplicationTest extends TestCase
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

    private function admin(): User
    {
        return $this->user('admin@example.com');
    }

    /**
     * Crea "Almacén" desde el portal como lo haría un usuario y devuelve su token.
     */
    private function createAlmacen(string $as = 'developer@example.com'): string
    {
        $this->actingAs($this->user($as))
            ->post('/applications', ['name' => 'Almacén'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        return $this->flashedToken($as);
    }

    /** El token llega una sola vez como dato flash de Inertia. */
    private function flashedToken(string $as = 'admin@example.com'): string
    {
        return $this->actingAs($this->user($as))->get('/applications')->viewData('page')['flash']['newToken']['token']
            ?? $this->fail('No llegó el token');
    }

    private function issueToken(string $environment, string $as = 'admin@example.com'): TestResponse
    {
        return $this->actingAs($this->user($as))->post('/applications/almacen/token', ['environment' => $environment]);
    }

    private function almacen(): Application
    {
        return Application::where('key', 'almacen')->firstOrFail();
    }

    private function sync(string $token, array $flags, array $roles = []): TestResponse
    {
        return $this->postJson('/api/sync', ['flags' => $flags, 'roles' => $roles], [
            'Authorization' => "Bearer {$token}",
        ]);
    }

    private function flags(string $token, string $env = 'development', ?string $role = null): TestResponse
    {
        return $this->getJson('/api/flags/'.$env.'?'.http_build_query(['user' => '7', 'role' => $role]), [
            'Authorization' => "Bearer {$token}",
        ]);
    }

    public function test_developer_creates_an_application_and_sees_its_token_once(): void
    {
        $this->actingAs($this->user('developer@example.com'))
            ->post('/applications', ['name' => 'Almacén Central'])
            ->assertRedirect();

        $app = Application::where('key', 'almacen-central')->firstOrFail(); // key sacada del nombre
        $this->assertSame('pending', $app->status);

        $page = $this->get('/applications')->viewData('page');
        $token = $page['flash']['newToken']['token'];
        $this->assertSame('development', $page['flash']['newToken']['environment']); // por defecto, desarrollo
        $this->assertSame(hash('sha256', $token), $app->tokens()->sole()->token_hash); // en la base solo está el hash

        // En la siguiente visita el token ya no aparece.
        $this->assertArrayNotHasKey('newToken', $this->get('/applications')->viewData('page')['flash'] ?? []);
    }

    public function test_release_manager_and_viewer_cannot_create_applications(): void
    {
        foreach (['release@example.com', 'viewer@example.com'] as $email) {
            $this->actingAs($this->user($email))->post('/applications', ['name' => 'Almacén'])->assertForbidden();
        }

        $this->assertNull(Application::where('key', 'almacen')->first());
    }

    public function test_keys_must_be_unique_and_valid(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post('/applications', ['name' => 'Tienda'])->assertSessionHasErrors('key');
        $this->actingAs($admin)->post('/applications', ['name' => 'X', 'key' => 'Con Espacios'])->assertSessionHasErrors('key');
    }

    public function test_pending_application_reports_its_flags_but_receives_none(): void
    {
        $token = $this->createAlmacen();

        $this->flags($token)->assertForbidden()->assertJsonPath('status', 'pending');

        $this->sync($token, [['key' => 'module-stock', 'default' => true], ['key' => 'barcode-scanner']])
            ->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('created', []);

        // Se guardan para que el Admin vea qué usa, pero aún no existen como flags.
        $this->assertSame(['module-stock', 'barcode-scanner'], $this->almacen()->declaredFlagKeys());
        $this->assertSame(0, $this->almacen()->features()->count());
    }

    public function test_approving_creates_the_reported_flags_with_their_defaults(): void
    {
        $token = $this->createAlmacen();
        $this->sync($token, [['key' => 'module-stock', 'default' => true], ['key' => 'barcode-scanner']]);

        $this->actingAs($this->admin())->post('/applications/almacen/approve')->assertRedirect();

        $this->flags($token)->assertOk()->assertExactJson([
            'application' => 'almacen',
            'environment' => 'development',
            'user' => '7',
            'role' => null,
            'flags' => ['barcode-scanner' => false, 'module-stock' => true],
            'notices' => [],
        ]);
        // Sin nombre, se usa la key legible.
        $this->assertSame('Module stock', $this->almacen()->features()->where('key', 'module-stock')->value('name'));
    }

    public function test_once_approved_new_flags_appear_by_themselves(): void
    {
        $token = $this->createAlmacen();
        $this->almacen()->approve($this->admin());

        $this->sync($token, [['key' => 'module-shipping', 'name' => 'Módulo Envíos', 'default' => true]])
            ->assertOk()
            ->assertJsonPath('created', ['module-shipping']);

        $this->flags($token)->assertJsonPath('flags.module-shipping', true);
    }

    public function test_sync_only_adds_and_never_overwrites_portal_decisions(): void
    {
        $token = $this->createAlmacen();
        $this->almacen()->approve($this->admin());
        $this->sync($token, [['key' => 'module-stock', 'name' => 'Módulo Stock', 'default' => true]]);

        $this->editFlag($this->admin(), 'module-stock', 'development', [
            'app' => 'almacen', 'enabled' => false, 'percentage' => 0, 'reason' => 'Mantenimiento',
        ])->assertSessionHasNoErrors();

        // Otra petición informa otro flag, y el mismo sin nombre: nada se pierde.
        $this->sync($token, [['key' => 'module-stock'], ['key' => 'legacy.report_v2']])->assertOk();

        $this->flags($token)->assertJsonPath('flags', ['legacy.report_v2' => false, 'module-stock' => false]);
        $this->assertSame('Módulo Stock', $this->almacen()->features()->where('key', 'module-stock')->value('name'));
    }

    public function test_roles_are_discovered_and_can_be_labelled_later(): void
    {
        $token = $this->createAlmacen();
        $this->sync($token, [], [['value' => 'ENCARGADO']]);
        $this->sync($token, [], [['value' => 'ENCARGADO', 'label' => 'Encargado'], ['value' => 'OPERARIO']]);

        $this->assertSame(['ENCARGADO' => 'Encargado', 'OPERARIO' => 'OPERARIO'], $this->almacen()->roles());
    }

    public function test_the_token_dialog_follows_the_connection_until_roles_arrive(): void
    {
        $token = $this->createAlmacen();
        $check = fn (string $as = 'developer@example.com') => $this->actingAs($this->user($as))
            ->getJson('/applications/almacen/connection?environment=development');

        $check()->assertOk()->assertJson(['connected' => false, 'modules' => 0, 'roles' => []]);

        $this->sync($token, [['key' => 'module-stock', 'name' => 'Stock']]);
        $check()->assertJson(['connected' => true, 'modules' => 1, 'roles' => []]);

        $this->sync($token, [['key' => 'module-stock', 'name' => 'Stock']], [['value' => '1', 'label' => 'Encargado']]);
        $check()->assertJson(['connected' => true, 'roles' => ['Encargado']]);

        // Un token nuevo empieza otra vez sin conexión.
        $this->issueToken('development');
        $check()->assertJson(['connected' => false, 'roles' => []]);

        $check('viewer@example.com')->assertForbidden();
    }

    public function test_each_application_only_receives_its_own_flags(): void
    {
        $token = $this->createAlmacen();
        $this->almacen()->approve($this->admin());
        $this->sync($token, [['key' => 'dark-mode', 'default' => true]]);

        // Misma key que un flag de la tienda: son flags distintos.
        $this->assertSame(2, Feature::where('key', 'dark-mode')->count());
        $this->flags($token)->assertJsonPath('flags', ['dark-mode' => true]); // en la tienda está apagado
    }

    public function test_admin_can_regenerate_a_token_keeping_the_others_and_the_approval(): void
    {
        $oldToken = $this->createAlmacen();
        $this->almacen()->approve($this->admin());
        $this->issueToken('production')->assertRedirect();
        $production = $this->flashedToken();

        $this->issueToken('development')->assertRedirect();
        $newToken = $this->flashedToken();

        $this->flags($oldToken)->assertUnauthorized();
        $this->flags($newToken)->assertOk();
        $this->flags($production, 'production')->assertOk(); // el de otro ambiente no cambia
        $this->assertSame('approved', $this->almacen()->status);
    }

    public function test_each_token_only_reads_its_own_environment(): void
    {
        $development = $this->createAlmacen();
        $this->almacen()->approve($this->admin());
        $this->issueToken('production')->assertRedirect();
        $production = $this->flashedToken();

        $this->flags($development, 'development')->assertOk()->assertJsonPath('environment', 'development');
        $this->flags($production, 'production')->assertOk()->assertJsonPath('environment', 'production');

        // El .env de desarrollo copiado a producción: el portal no le da nada.
        foreach (['staging', 'production'] as $environment) {
            $this->flags($development, $environment)
                ->assertForbidden()
                ->assertJsonPath('status', 'wrong_environment')
                ->assertJsonPath('token_environment', 'development');
        }
        $this->flags($production, 'development')->assertForbidden()->assertJsonPath('token_environment', 'production');

        // Y no cuenta como tráfico de ese ambiente.
        $this->assertSame(2, (int) DB::table('application_requests')->sum('count'));
    }

    public function test_developer_only_creates_missing_tokens_outside_production(): void
    {
        $this->createAlmacen();
        $developer = 'developer@example.com';

        $this->issueToken('production', $developer)->assertForbidden();
        $this->issueToken('development', $developer)->assertForbidden(); // ya tiene: cambiarlo es del Admin
        $this->issueToken('staging', $developer)->assertRedirect();
        $this->issueToken('staging', $developer)->assertForbidden();

        $this->assertSame(['development', 'staging'], $this->almacen()->tokens()->with('environment')->get()
            ->pluck('environment.key')->sort()->values()->all());

        // Al crear una aplicación tampoco puede pedir el de producción.
        $this->actingAs($this->user($developer))
            ->post('/applications', ['name' => 'Bodega', 'environment' => 'production'])
            ->assertForbidden();
        $this->assertNull(Application::where('key', 'bodega')->first());

        // La lista le dice qué puede generar.
        $this->actingAs($this->user($developer))->get('/applications')->assertInertia(fn (Assert $page) => $page
            ->where('environments', [['key' => 'development', 'name' => 'Desarrollo'], ['key' => 'staging', 'name' => 'Pruebas']])
            ->where('applications.0.key', 'almacen')
            ->where('applications.0.tokens.0.exists', true)
            ->where('applications.0.tokens.0.can_issue', false)
            ->where('applications.0.tokens.2.environment', 'production')
            ->where('applications.0.tokens.2.exists', false)
            ->where('applications.0.tokens.2.can_issue', false));
    }

    public function test_admin_can_create_an_application_with_a_production_token(): void
    {
        $this->actingAs($this->admin())
            ->post('/applications', ['name' => 'Almacén', 'environment' => 'production'])
            ->assertSessionHasNoErrors();
        $token = $this->flashedToken();
        $this->almacen()->approve($this->admin());

        $this->flags($token, 'production')->assertOk();
        $this->flags($token, 'development')->assertForbidden();
    }

    public function test_only_admin_can_approve_revoke_or_regenerate(): void
    {
        $this->createAlmacen();

        foreach (['developer@example.com', 'release@example.com', 'viewer@example.com'] as $email) {
            $this->actingAs($this->user($email))->post('/applications/almacen/approve')->assertForbidden();
            $this->issueToken('development', $email)->assertForbidden();
            $this->issueToken('production', $email)->assertForbidden();
        }
        $this->assertSame('pending', $this->almacen()->status);

        $this->actingAs($this->admin())->post('/applications/almacen/approve');
        $this->actingAs($this->user('developer@example.com'))->post('/applications/almacen/revoke')->assertForbidden();
        $this->actingAs($this->admin())->post('/applications/almacen/revoke')->assertRedirect();

        $this->assertSame('pending', $this->almacen()->status);
    }

    public function test_connection_files_can_be_downloaded_with_the_token(): void
    {
        $token = $this->createAlmacen();

        $response = $this->actingAs($this->user('developer@example.com'))
            ->post('/applications/almacen/package', ['token' => $token])
            ->assertOk()
            ->assertDownload('conexion-almacen.zip');

        $zip = new \ZipArchive;
        $zip->open($response->baseResponse->getFile()->getPathname());

        // El paquete (sin vendor), las instrucciones y el .env con la URL y el token.
        $this->assertNotFalse($zip->locateName('flags-client/composer.json'));
        $this->assertNotFalse($zip->locateName('flags-client/src/FlagsClient.php'));
        $this->assertFalse($zip->locateName('flags-client/vendor/autoload.php'));
        $this->assertStringContainsString("FLAGS_TOKEN={$token}", $zip->getFromName('flags.env'));
        $this->assertStringContainsString('# Token de Desarrollo: solo sirve en un sistema con APP_ENV=local.', $zip->getFromName('flags.env'));
        $this->assertStringContainsString('Conectar "Almacén"', $zip->getFromName('INSTALAR.md'));
        $this->assertStringContainsString("FLAGS_TOKEN={$token}", $zip->getFromName('INSTALAR.md'));
        $this->assertFalse($zip->locateName('flags-client/standalone/flags.php'));
        // El instalador va en la raíz del zip, no dentro del paquete.
        $this->assertStringContainsString('Instalador del portal de feature flags', $zip->getFromName('instalar.php'));
        $this->assertFalse($zip->locateName('flags-client/installer/instalar.php'));
        $this->assertStringContainsString('instalar.php', $zip->getFromName('INSTALAR.md'));
        // Doble clic: instalar.bat con saltos de línea de Windows e instalar.sh ejecutable.
        $this->assertStringContainsString("instalar.php\r\n", $zip->getFromName('instalar.bat'));
        $this->assertStringContainsString('php instalar.php', $zip->getFromName('instalar.sh'));
        $zip->getExternalAttributesName('instalar.sh', $system, $attributes);
        $this->assertSame(0755, ($attributes >> 16) & 0777);
        // Sin carpeta indicada: el instalador busca el sistema solo.
        $this->assertSame(['aplicacion' => 'Almacén', 'ambiente' => 'Desarrollo', 'carpeta' => null],
            json_decode($zip->getFromName('instalar.json'), true));
        $zip->close();
    }

    public function test_download_for_php_without_framework_is_a_single_configured_file(): void
    {
        $token = $this->createAlmacen();

        $response = $this->actingAs($this->user('developer@example.com'))
            ->post('/applications/almacen/package', ['token' => $token, 'type' => 'php'])
            ->assertOk()
            ->assertDownload('conexion-almacen.zip');

        $zip = new \ZipArchive;
        $zip->open($response->baseResponse->getFile()->getPathname());

        // Solo flags.php, con la URL y el token puestos, y las instrucciones.
        $this->assertSame(2, $zip->numFiles);
        $flags = $zip->getFromName('flags.php');
        $this->assertStringContainsString("'token' => '{$token}'", $flags);
        $this->assertStringContainsString("'url' => '".config('app.url')."'", $flags);
        $this->assertStringNotContainsString("'__FLAGS_TOKEN__'", $flags);
        $this->assertStringContainsString("'environment' => 'development',", $flags); // el del token
        $this->assertStringContainsString("require_once __DIR__ . '/flags.php';", $zip->getFromName('INSTALAR.md'));
        $zip->close();

        $this->actingAs($this->user('developer@example.com'))
            ->post('/applications/almacen/package', ['token' => $token, 'type' => 'java'])
            ->assertSessionHasErrors('type');
    }

    public function test_the_download_writes_the_chosen_way_of_grouping_modules(): void
    {
        $token = $this->createAlmacen();
        $download = function (array $data): \ZipArchive {
            $response = $this->actingAs($this->user('developer@example.com'))
                ->post('/applications/almacen/package', ['token' => $data['token']] + $data)
                ->assertOk();
            $zip = new \ZipArchive;
            $zip->open($response->baseResponse->getFile()->getPathname());

            return $zip;
        };

        // PHP sin framework: queda en CONFIG de flags.php.
        $zip = $download(['token' => $token, 'type' => 'php', 'by' => 'controller']);
        $this->assertStringContainsString("'by' => 'controller',", $zip->getFromName('flags.php'));
        $this->assertStringNotContainsString("'by' => 'pages',", $zip->getFromName('flags.php'));
        $this->assertStringContainsString("viene puesto `'by' => 'controller'`", $zip->getFromName('INSTALAR.md'));
        $this->assertStringContainsString("'by' => 'pages',", $download(['token' => $token, 'type' => 'php'])->getFromName('flags.php'));

        // Laravel: la carpeta del sistema va en instalar.json y en INSTALAR.md, no en flags.env.
        $zip = $download(['token' => $token, 'path' => '  C:\\xampp\\htdocs\\almacen ']);
        $this->assertSame('C:\\xampp\\htdocs\\almacen', json_decode($zip->getFromName('instalar.json'), true)['carpeta']);
        $this->assertStringContainsString('C:\\xampp\\htdocs\\almacen', $zip->getFromName('INSTALAR.md'));
        $this->assertStringNotContainsString('xampp', $zip->getFromName('flags.env'));

        // Laravel: queda en flags.env.
        $zip = $download(['token' => $token, 'by' => 'carpeta']);
        $this->assertStringContainsString("FLAGS_MODULES_BY=carpeta\n", $zip->getFromName('flags.env'));
        $this->assertStringContainsString('FLAGS_MODULES_BY=carpeta', $zip->getFromName('INSTALAR.md'));
        $this->assertStringContainsString("FLAGS_MODULES_BY=url\n", $download(['token' => $token])->getFromName('flags.env'));

        // Cada tipo solo acepta los suyos.
        $this->actingAs($this->user('developer@example.com'))
            ->post('/applications/almacen/package', ['token' => $token, 'by' => 'pages'])
            ->assertSessionHasErrors('by');
        $this->actingAs($this->user('developer@example.com'))
            ->post('/applications/almacen/package', ['token' => $token, 'type' => 'php', 'by' => 'url'])
            ->assertSessionHasErrors('by');
    }

    public function test_the_zip_points_to_the_address_other_machines_can_reach(): void
    {
        $token = $this->createAlmacen();
        config(['app.url' => 'http://localhost:8000']);

        $download = function (string $url) use ($token): string {
            $response = $this->actingAs($this->user('developer@example.com'))
                ->post($url, ['token' => $token])
                ->assertOk();
            $zip = new \ZipArchive;
            $zip->open($response->baseResponse->getFile()->getPathname());
            $env = (string) $zip->getFromName('flags.env');
            $zip->close();

            return $env;
        };

        // Con APP_URL=localhost, si se entra al portal por la IP de la red, el zip lleva la IP.
        $this->assertStringContainsString('FLAGS_URL=http://192.168.1.20:8000'."\n", $download('http://192.168.1.20:8000/applications/almacen/package'));
        // Desde la misma máquina, APP_URL tal cual.
        $this->assertStringContainsString('FLAGS_URL=http://localhost:8000'."\n", $download('http://localhost:8000/applications/almacen/package'));
        // FLAGS_PUBLIC_URL manda siempre.
        config(['flags.public_url' => 'https://flags.empresa.local/']);
        $this->assertStringContainsString('FLAGS_URL=https://flags.empresa.local'."\n", $download('http://192.168.1.20:8000/applications/almacen/package'));
    }

    public function test_a_description_written_in_the_portal_is_not_overwritten_by_the_system(): void
    {
        $token = $this->createAlmacen();
        $this->almacen()->approve($this->admin());
        $this->sync($token, [['key' => 'modulo-producto', 'description' => 'Detectado solo: página productos.php']]);

        $this->actingAs($this->user('developer@example.com'))
            ->patch('/flags/almacen/modulo-producto', ['description' => 'Alta, edición y baja de productos.'])
            ->assertRedirect();

        // El sistema vuelve a informar su descripción: la escrita en el portal manda.
        $this->sync($token, [['key' => 'modulo-producto', 'description' => 'Otra descripción del sistema']]);
        $feature = Feature::where('key', 'modulo-producto')->first();
        $this->assertSame('Alta, edición y baja de productos.', $feature->description);
        $this->assertSame('Diego Developer', $feature->descriptionEditor->name);

        // Vacía: vuelve la última que informó el sistema.
        $this->actingAs($this->admin())
            ->patch('/flags/almacen/modulo-producto', ['description' => ''])
            ->assertRedirect();
        $feature->refresh();
        $this->assertSame('Otra descripción del sistema', $feature->description);
        $this->assertNull($feature->description_edited_by);
    }

    public function test_only_admin_and_developer_can_write_descriptions(): void
    {
        $token = $this->createAlmacen();
        $this->almacen()->approve($this->admin());
        $this->sync($token, [['key' => 'modulo-producto']]);

        foreach (['release@example.com', 'viewer@example.com'] as $email) {
            $this->actingAs($this->user($email))
                ->patch('/flags/almacen/modulo-producto', ['description' => 'No debería'])
                ->assertForbidden();
        }

        $this->assertNull(Feature::where('key', 'modulo-producto')->first()->description);
    }

    public function test_download_needs_the_right_token_and_permission(): void
    {
        $token = $this->createAlmacen();

        $this->actingAs($this->admin())
            ->post('/applications/almacen/package', ['token' => 'otro'])
            ->assertSessionHasErrors('token');

        $this->actingAs($this->user('viewer@example.com'))
            ->post('/applications/almacen/package', ['token' => $token])
            ->assertForbidden();
    }

    public function test_an_application_without_history_is_deleted_completely(): void
    {
        $token = $this->createAlmacen();
        $this->almacen()->approve($this->admin());
        $this->sync($token, [['key' => 'module-stock']]);

        $this->actingAs($this->admin())->delete('/applications/almacen')->assertRedirect();

        $this->assertNull(Application::withTrashed()->where('name', 'Almacén')->first());
        $this->assertSame(0, Feature::where('key', 'module-stock')->count());
        $this->flags($token)->assertUnauthorized();
    }

    public function test_an_application_with_history_is_hidden_but_its_history_kept(): void
    {
        $token = $this->createAlmacen();
        $this->almacen()->approve($this->admin());
        $this->sync($token, [['key' => 'module-stock', 'default' => true]]);
        $this->editFlag($this->admin(), 'module-stock', 'development', [
            'app' => 'almacen', 'enabled' => false, 'percentage' => 0, 'reason' => 'Antes de eliminarla',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->admin())->delete('/applications/almacen')->assertRedirect();

        // Ya no aparece ni funciona su token...
        $this->assertNull(Application::where('name', 'Almacén')->first());
        $this->flags($token)->assertUnauthorized();
        $this->actingAs($this->admin())->get('/applications')
            ->assertInertia(fn (Assert $page) => $page->has('applications', 1)); // solo la tienda

        // ...su key queda libre...
        $this->createAlmacen();
        $this->assertSame('pending', $this->almacen()->status);

        // ...y el historial la sigue mostrando.
        $this->actingAs($this->admin())->get('/audit')
            ->assertInertia(fn (Assert $page) => $page->where('logs.data.0.application', 'Almacén (eliminada)'));
    }

    public function test_only_admin_can_delete(): void
    {
        $this->createAlmacen();

        foreach (['developer@example.com', 'release@example.com', 'viewer@example.com'] as $email) {
            $this->actingAs($this->user($email))->delete('/applications/almacen')->assertForbidden();
        }

        $this->assertNotNull(Application::where('key', 'almacen')->first());
    }

    public function test_sync_needs_a_valid_token(): void
    {
        $this->sync('inventado', [['key' => 'x']])->assertUnauthorized();
    }

    public function test_applications_page_lists_pending_first(): void
    {
        $token = $this->createAlmacen();
        $this->sync($token, [['key' => 'module-stock'], ['key' => 'module-shipping']]);

        $this->actingAs($this->user('viewer@example.com'))
            ->get('/applications')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('applications/Index')
                ->where('canCreate', false)
                ->where('applications.0.key', 'almacen')
                ->where('applications.0.status', 'pending')
                ->where('applications.0.declared_flags', 2)
                ->where('applications.0.can_approve', false)
                ->where('applications.1.key', 'tienda'));
    }

    public function test_flags_page_shows_one_application_at_a_time(): void
    {
        $token = $this->createAlmacen();
        $this->almacen()->approve($this->admin());
        $this->sync($token, [['key' => 'module-stock'], ['key' => 'module-shipping']], [['value' => 'manager', 'label' => 'Encargado']]);

        $this->actingAs($this->user('viewer@example.com'))
            ->get('/flags?app=almacen')
            ->assertInertia(fn (Assert $page) => $page
                ->where('application.key', 'almacen')
                ->has('applications', 2)
                ->has('flags', 2)
                ->where('clientRoles', [['value' => 'manager', 'label' => 'Encargado']]));
    }

    public function test_role_limits_use_the_roles_of_each_application(): void
    {
        $token = $this->createAlmacen();
        $this->almacen()->approve($this->admin());
        $this->sync($token, [['key' => 'module-stock', 'default' => true]], [['value' => 'manager']]);

        // "seller" es un rol de la tienda, no del almacén.
        $this->editFlag($this->admin(), 'module-stock', 'development', [
            'app' => 'almacen', 'enabled' => true, 'percentage' => 100, 'roles' => ['seller'], 'reason' => 'Rol de otra app',
        ])->assertSessionHasErrors('roles.0');

        $this->editFlag($this->admin(), 'module-stock', 'development', [
            'app' => 'almacen', 'enabled' => true, 'percentage' => 100, 'roles' => ['manager'], 'reason' => 'Solo encargados',
        ])->assertSessionHasNoErrors();

        $this->flags($token, 'development', 'manager')->assertJsonPath('flags.module-stock', true);
        $this->flags($token, 'development')->assertJsonPath('flags.module-stock', false);
    }

    public function test_the_application_reports_which_flags_its_code_uses(): void
    {
        $token = $this->createAlmacen();
        $this->almacen()->approve($this->admin());
        $this->sync($token, [['key' => 'module-stock'], ['key' => 'module-shipping']]);

        // "new-checkout" es de la tienda: el almacén no puede marcarlo como usado.
        $this->postJson('/api/sync', ['used' => ['module-stock', 'new-checkout']], [
            'Authorization' => "Bearer {$token}",
        ])->assertOk();

        $features = Feature::whereIn('key', ['module-stock', 'module-shipping', 'new-checkout'])->get()->keyBy('key');
        $this->assertNotNull($features['module-stock']->last_used_at);
        $this->assertNull($features['module-shipping']->last_used_at);
        $this->assertNull($features['new-checkout']->last_used_at);
    }

    public function test_submodules_keep_their_parent_and_go_off_with_it(): void
    {
        $token = $this->createAlmacen();
        $this->almacen()->approve($this->admin());

        $this->sync($token, [
            ['key' => 'modulo-reportes', 'default' => true, 'parent' => null],
            ['key' => 'modulo-reportes-stock', 'default' => true, 'parent' => 'modulo-reportes'],
        ])->assertOk();

        $this->assertSame('modulo-reportes', Feature::where('key', 'modulo-reportes-stock')->value('parent_key'));
        $this->flags($token)->assertJsonPath('flags.modulo-reportes-stock', true);

        // Un flag descubierto al usarse no dice nada del padre: no se lo quita.
        $this->sync($token, [['key' => 'modulo-reportes-stock']])->assertOk();
        $this->assertSame('modulo-reportes', Feature::where('key', 'modulo-reportes-stock')->value('parent_key'));

        // El padre manda: apagado el módulo, el submódulo llega apagado aunque esté encendido.
        $this->editFlag($this->admin(), 'modulo-reportes', 'development', [
            'app' => 'almacen', 'enabled' => false, 'percentage' => 0, 'reason' => 'Mantenimiento de reportes',
        ])->assertSessionHasNoErrors();

        $this->flags($token)
            ->assertJsonPath('flags.modulo-reportes', false)
            ->assertJsonPath('flags.modulo-reportes-stock', false);

        $this->actingAs($this->admin())->get('/flags?app=almacen')->assertInertia(fn (Assert $page) => $page
            ->where('flags', fn ($flags) => collect($flags)->firstWhere('key', 'modulo-reportes-stock')['parent'] === 'modulo-reportes'));

        // Un flag no puede ser su propio padre.
        $this->sync($token, [['key' => 'modulo-x', 'default' => true, 'parent' => 'modulo-x']])->assertOk();
        $this->assertNull(Feature::where('key', 'modulo-x')->value('parent_key'));
    }

    public function test_a_function_inside_a_controller_inside_a_folder_goes_off_with_the_folder(): void
    {
        $token = $this->createAlmacen();
        $this->almacen()->approve($this->admin());

        // Carpeta › controller › función ('by' => 'carpeta' en flags.php). Los nietos
        // llegan antes que el padre para comprobar que el orden no importa.
        $this->sync($token, [
            ['key' => 'modulo-ventas-factura-anular', 'default' => true, 'parent' => 'modulo-ventas-factura'],
            ['key' => 'modulo-ventas-factura', 'default' => true, 'parent' => 'modulo-ventas'],
            ['key' => 'modulo-ventas', 'default' => true, 'parent' => null],
        ])->assertOk();
        $this->flags($token)->assertJsonPath('flags.modulo-ventas-factura-anular', true);

        $this->editFlag($this->admin(), 'modulo-ventas', 'development', [
            'app' => 'almacen', 'enabled' => false, 'percentage' => 0, 'reason' => 'Cierre de ventas',
        ])->assertSessionHasNoErrors();

        $this->flags($token)
            ->assertJsonPath('flags.modulo-ventas', false)
            ->assertJsonPath('flags.modulo-ventas-factura', false)
            ->assertJsonPath('flags.modulo-ventas-factura-anular', false);
    }
}
