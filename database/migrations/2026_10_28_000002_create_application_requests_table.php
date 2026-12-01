<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tráfico de cada aplicación: cuántas veces pidió sus flags al portal, por
 * ambiente y día. Solo contadores (una fila por aplicación, ambiente y día), no
 * una fila por consulta. Ojo: los sistemas guardan la respuesta unos segundos en
 * caché, así que no son visitas exactas; sirven para ver la actividad.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('application_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('count')->default(0);

            $table->unique(['application_id', 'environment_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_requests');
    }
};
