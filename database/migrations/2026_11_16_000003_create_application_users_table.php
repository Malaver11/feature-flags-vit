<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Usuarios de los sistemas conectados que ya consultaron sus flags, por ambiente.
 * Sirven para elegir "usuarios concretos" de una lista con buscador en vez de
 * escribir su ID. Se anotan solos con cada consulta a la API (nombre, email y rol
 * que envía el sistema). external_id es el ID del usuario en ESE sistema.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('application_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 100);
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('role', 50)->nullable();
            $table->timestamp('last_seen_at');

            $table->unique(['application_id', 'environment_id', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_users');
    }
};
