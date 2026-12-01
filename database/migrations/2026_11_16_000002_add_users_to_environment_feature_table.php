<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Usuarios concretos (beta testers) que reciben el flag en un ambiente, sin importar
 * el porcentaje ni el rol: ["2", "beto@example.com"]. Por ambiente, porque el mismo
 * ID puede ser otra persona en la base de producción. null o [] = nadie en especial.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environment_feature', function (Blueprint $table) {
            $table->json('users')->nullable()->after('roles');
        });
    }

    public function down(): void
    {
        Schema::table('environment_feature', function (Blueprint $table) {
            $table->dropColumn('users');
        });
    }
};
