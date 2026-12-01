<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ciclo de vida de los flags:
 *  - archived_at / archived_by: archivado (sale de la lista y no se puede cambiar,
 *    pero los sistemas siguen recibiendo su último valor). Se puede restaurar.
 *  - expires_on: fecha de caducidad opcional para los flags temporales.
 *  - deleted_at / deleted_by: eliminado. Es un borrado "suave" porque el historial
 *    (de solo lectura) apunta al flag y no puede quedar huérfano.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('features', function (Blueprint $table) {
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('expires_on')->nullable();
            $table->softDeletes();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('features', function (Blueprint $table) {
            $table->dropConstrainedForeignId('archived_by');
            $table->dropConstrainedForeignId('deleted_by');
            $table->dropColumn(['archived_at', 'expires_on', 'deleted_at']);
        });
    }
};
