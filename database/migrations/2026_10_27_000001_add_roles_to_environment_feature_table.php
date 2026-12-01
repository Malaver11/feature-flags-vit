<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Segmentación por rol: a qué roles de la aplicación cliente (la tienda)
 * se les activa el flag, por ejemplo ["admin", "seller"].
 *
 * null o [] = a todos los roles. Los roles posibles los declara cada aplicación (applications.manifest).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environment_feature', function (Blueprint $table) {
            $table->json('roles')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('environment_feature', function (Blueprint $table) {
            $table->dropColumn('roles');
        });
    }
};
