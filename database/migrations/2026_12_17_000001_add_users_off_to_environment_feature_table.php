<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Usuarios concretos a los que se les APAGA el flag en un ambiente, aunque su rol o el
 * porcentaje se lo darían: ["3", "dani@example.com"]. Es la otra mitad del interruptor
 * por usuario (la columna "users" son los que lo reciben siempre). Manda sobre todo lo
 * demás. Por ambiente, como "users". null o [] = nadie.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environment_feature', function (Blueprint $table) {
            $table->json('users_off')->nullable()->after('users');
        });
    }

    public function down(): void
    {
        Schema::table('environment_feature', function (Blueprint $table) {
            $table->dropColumn('users_off');
        });
    }
};
