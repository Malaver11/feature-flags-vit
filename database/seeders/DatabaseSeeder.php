<?php

namespace Database\Seeders;

use App\Models\Environment;
use Illuminate\Database\Seeder;

/**
 * Lo mínimo para arrancar el portal: los tres ambientes.
 * Se ejecuta al instalar con: php artisan migrate --seed
 *
 * El primer Admin se crea después con: php artisan flags:admin
 * Las aplicaciones se conectan desde el portal (Aplicaciones → Nueva aplicación).
 * Los datos de ejemplo de los tests están en DemoSeeder.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Las claves (development, staging, production) las usan los tokens, la API y los
        // sistemas conectados (FLAGS_ENVIRONMENT): no se cambian. El nombre es el que se ve.
        $environments = [
            ['key' => 'development', 'name' => 'Desarrollo', 'sort_order' => 1],
            ['key' => 'staging', 'name' => 'Pruebas', 'sort_order' => 2],
            ['key' => 'production', 'name' => 'Producción', 'sort_order' => 3],
        ];

        foreach ($environments as $environment) {
            // firstOrCreate: se puede ejecutar otra vez sin duplicar nada.
            Environment::firstOrCreate(['key' => $environment['key']], $environment);
        }
    }
}
