<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 4: bloqueo concurrente ("reservar el asiento") + control de versión.
 *
 *  locked_by     -> quién tiene reservada la fila (null = libre)
 *  locked_until  -> hasta cuándo dura la reserva (5 minutos)
 *  version       -> número que sube en cada guardado; si alguien intenta guardar
 *                   con un número viejo, sus datos están desactualizados.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environment_feature', function (Blueprint $table) {
            // nullOnDelete: si se borra el usuario, la reserva simplemente se libera.
            $table->foreignId('locked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('locked_until')->nullable();
            $table->unsignedInteger('version')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('environment_feature', function (Blueprint $table) {
            $table->dropConstrainedForeignId('locked_by');
            $table->dropColumn(['locked_until', 'version']);
        });
    }
};
