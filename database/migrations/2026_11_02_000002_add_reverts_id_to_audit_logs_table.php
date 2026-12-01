<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Volver atrás" desde el Historial: la entrada nueva apunta a la que deshace.
 * (Agregar una columna no toca las filas: los triggers de solo lectura no saltan.)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->foreignId('reverts_id')->nullable()->after('environment_id')->constrained('audit_logs');
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reverts_id');
        });
    }
};
