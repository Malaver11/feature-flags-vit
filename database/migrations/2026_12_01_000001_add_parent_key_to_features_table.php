<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Submódulos: el módulo que contiene a este (key de otro flag de la misma aplicación).
 * Lo informa el sistema conectado: "modulo-reportes-stock" está dentro de "modulo-reportes".
 * Si el padre está apagado, el hijo también (lo decide FlagEvaluator).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('features', function (Blueprint $table) {
            $table->string('parent_key', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('features', function (Blueprint $table) {
            $table->dropColumn('parent_key');
        });
    }
};
