<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nombres de los ambientes en español. Solo cambia el nombre que se ve: las claves
 * (development, staging, production) siguen igual porque las usan la API y los
 * sistemas conectados (FLAGS_ENVIRONMENT). Solo toca los que tienen el nombre de
 * fábrica, por si alguien ya les puso otro.
 */
return new class extends Migration
{
    private const NAMES = [
        'development' => ['Development', 'Desarrollo'],
        'staging' => ['Staging', 'Pruebas'],
        'production' => ['Production', 'Producción'],
    ];

    public function up(): void
    {
        foreach (self::NAMES as $key => [$english, $spanish]) {
            DB::table('environments')->where('key', $key)->where('name', $english)->update(['name' => $spanish]);
        }
    }

    public function down(): void
    {
        foreach (self::NAMES as $key => [$english, $spanish]) {
            DB::table('environments')->where('key', $key)->where('name', $spanish)->update(['name' => $english]);
        }
    }
};
