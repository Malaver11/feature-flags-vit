<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Horarios ("apagar de 9:00 a 13:00") y aviso a los usuarios del sistema conectado.
 *
 *  notice_hours -> cuántas horas antes empieza el aviso; null = no se avisa
 *  paired_id    -> el otro cambio del horario (el de las 9:00 apunta al de las 13:00 y al revés)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scheduled_changes', function (Blueprint $table) {
            $table->unsignedSmallInteger('notice_hours')->nullable()->after('run_at');
            $table->foreignId('paired_id')->nullable()->after('notice_hours')->constrained('scheduled_changes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('scheduled_changes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('paired_id');
            $table->dropColumn('notice_hours');
        });
    }
};
