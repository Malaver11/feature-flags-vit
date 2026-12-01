<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reporte de errores del portal (ver App\Models\ErrorReport):
 *  - source "portal": fallos internos del portal (excepciones, error 500).
 *  - source "api": llamadas de los sistemas conectados que el portal rechazó
 *    (token inválido, aplicación pendiente, ambiente equivocado, datos mal enviados...).
 *  - source "manual": un problema que reporta una persona desde la pantalla "Errores"
 *    (título en message, explicación en description, quién lo reportó en user_id).
 *
 * Los iguales se agrupan en una fila (fingerprint) y se cuentan en "occurrences":
 * un sistema mal configurado consulta cada pocos segundos y si no llenaría la tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('error_reports', function (Blueprint $table) {
            $table->id();
            $table->string('source', 20);
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->string('message', 1000);
            $table->text('description')->nullable(); // reportes manuales: qué pasó
            $table->string('exception')->nullable(); // clase, p. ej. Illuminate\Database\QueryException
            $table->string('file')->nullable();
            $table->unsignedInteger('line')->nullable();
            $table->text('trace')->nullable();
            $table->string('method', 10)->nullable();
            $table->string('url', 1000)->nullable();
            $table->foreignId('application_id')->nullable()->constrained()->nullOnDelete();
            $table->string('environment_key', 50)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->string('fingerprint', 64)->index();
            $table->unsignedInteger('occurrences')->default(1);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at')->index();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('error_reports');
    }
};
