<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Environment;
use App\Models\EnvironmentFeature;
use App\Models\Feature;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * Datos de DEMOSTRACIÓN para los tests: 4 usuarios de prueba (contraseña "password"),
 * una aplicación "Tienda" con sus flags e historial de ejemplo.
 * No se usa al instalar: para eso está DatabaseSeeder (solo los ambientes).
 */
class DemoSeeder extends Seeder
{
    use WithoutModelEvents;

    private const TIENDA_MANIFEST = [
        'roles' => [
            ['value' => 'admin', 'label' => 'Admin'],
            ['value' => 'seller', 'label' => 'Vendedor'],
            ['value' => 'viewer', 'label' => 'Consulta'],
        ],
        'flags' => [
            ['key' => 'module-products', 'name' => 'Módulo Productos', 'description' => 'Catálogo de productos de la tienda.', 'default' => true],
            ['key' => 'module-customers', 'name' => 'Módulo Clientes', 'description' => 'Gestión de clientes de la tienda.', 'default' => true],
            ['key' => 'module-orders', 'name' => 'Módulo Pedidos', 'description' => 'Pedidos de la tienda.', 'default' => true],
            ['key' => 'new-checkout', 'name' => 'Nuevo checkout', 'description' => 'Flujo de pago rediseñado en una sola página.', 'default' => false],
            ['key' => 'dark-mode', 'name' => 'Modo oscuro', 'description' => 'Tema oscuro para toda la aplicación.', 'default' => false],
            ['key' => 'ai-search', 'name' => 'Búsqueda con IA', 'description' => 'Buscador experimental con resultados semánticos.', 'default' => false],
        ],
    ];

    /**
     * Llena la base de datos con datos de prueba (lo usan los tests: $this->seed(DemoSeeder::class)).
     * A mano, solo en una base de pruebas: php artisan db:seed --class=DemoSeeder
     */
    public function run(): void
    {
        // --- 4 usuarios de prueba, uno por rol (contraseña de todos: "password") ---
        $users = [
            ['name' => 'Ana Admin', 'email' => 'admin@example.com', 'role' => Role::Admin],
            ['name' => 'Diego Developer', 'email' => 'developer@example.com', 'role' => Role::Developer],
            ['name' => 'Rita Release', 'email' => 'release@example.com', 'role' => Role::ReleaseManager],
            ['name' => 'Victor Viewer', 'email' => 'viewer@example.com', 'role' => Role::Viewer],
        ];

        foreach ($users as $user) {
            // La factory pone password = "password" y el email ya verificado.
            // (Las factories ignoran #[Fillable], por eso aquí sí podemos asignar "role".)
            User::factory()->create($user);
        }

        // --- Ambientes ---
        $environments = collect([
            ['key' => 'development', 'name' => 'Desarrollo', 'sort_order' => 1],
            ['key' => 'staging', 'name' => 'Pruebas', 'sort_order' => 2],
            ['key' => 'production', 'name' => 'Producción', 'sort_order' => 3],
        ])->map(fn (array $env) => Environment::create($env));

        // --- La tienda de prueba (~/Proyectos/prueba-crud-flags), ya aprobada ---
        // El manifest es lo mismo que la tienda declara en su config/flags.php
        // al conectarse; así la base queda lista sin esperar a que se conecte.
        $tienda = new Application(['key' => 'tienda', 'name' => 'Tienda']);
        $tienda->forceFill([
            'status' => Application::STATUS_APPROVED,
            'approved_by' => User::where('email', 'admin@example.com')->value('id'),
            'approved_at' => now(),
            'manifest' => self::TIENDA_MANIFEST,
        ])->save();

        // --- 3 flags de ejemplo de la tienda, con su estado inicial por ambiente ---
        // Formato del estado: [enabled, percentage]
        $features = [
            [
                'key' => 'new-checkout',
                'name' => 'Nuevo checkout',
                'description' => 'Flujo de pago rediseñado en una sola página.',
                'states' => ['development' => [true, 100], 'staging' => [true, 100], 'production' => [true, 25]],
            ],
            [
                'key' => 'dark-mode',
                'name' => 'Modo oscuro',
                'description' => 'Tema oscuro para toda la aplicación.',
                'states' => ['development' => [true, 100], 'staging' => [true, 50], 'production' => [false, 0]],
            ],
            [
                'key' => 'ai-search',
                'name' => 'Búsqueda con IA',
                'description' => 'Buscador experimental con resultados semánticos.',
                'states' => ['development' => [true, 100], 'staging' => [false, 0], 'production' => [false, 0]],
            ],
        ];

        foreach ($features as $data) {
            $feature = $tienda->features()->create([
                'key' => $data['key'],
                'name' => $data['name'],
                'description' => $data['description'],
            ]);

            foreach ($environments as $environment) {
                [$enabled, $percentage] = $data['states'][$environment->key];

                EnvironmentFeature::create([
                    'feature_id' => $feature->id,
                    'environment_id' => $environment->id,
                    'enabled' => $enabled,
                    'percentage' => $percentage,
                ]);
            }
        }

        // --- El resto de flags que declara la tienda (sus módulos, encendidos) ---
        $tienda->applyManifest();

        // --- Fase 3: un poco de historial de ejemplo ---
        $this->seedAuditHistory();
    }

    /**
     * Crea algunos registros de auditoría con fechas pasadas,
     * para que la página de historial no esté vacía al empezar.
     */
    private function seedAuditHistory(): void
    {
        $user = fn (string $email) => User::where('email', $email)->value('id');
        $feature = fn (string $key) => Feature::where('key', $key)->value('id');
        $env = fn (string $key) => Environment::where('key', $key)->value('id');

        $entries = [
            ['developer@example.com', 'new-checkout', 'staging', 'applied', [false, 0], [true, 100], 'Listo para QA en staging', 3],
            ['release@example.com', 'new-checkout', 'production', 'applied', [false, 0], [true, 25], 'Rollout inicial al 25%', 2],
            ['developer@example.com', 'new-checkout', 'production', 'denied', [true, 25], [true, 100], null, 1],
            ['admin@example.com', 'dark-mode', 'staging', 'applied', [true, 100], [true, 50], 'Reducimos para medir rendimiento', 1],
        ];

        foreach ($entries as [$email, $featureKey, $envKey, $result, $old, $new, $reason, $daysAgo]) {
            AuditLog::create([
                'user_id' => $user($email),
                'feature_id' => $feature($featureKey),
                'environment_id' => $env($envKey),
                'result' => $result,
                'old_value' => ['enabled' => $old[0], 'percentage' => $old[1]],
                'new_value' => ['enabled' => $new[0], 'percentage' => $new[1]],
                'reason' => $reason,
                'ip_address' => '127.0.0.1',
                'created_at' => now()->subDays($daysAgo),
            ]);
        }
    }
}
