<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 3: tabla de auditoría "solo agregar" (append-only).
 *
 * Cada fila registra un intento de cambio sobre un flag en un ambiente:
 *  - result = 'applied' -> el cambio se guardó
 *  - result = 'denied'  -> el usuario no tenía permiso (403)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();

            // Sin cascadeOnDelete a propósito: si existe historial, la BD no deja
            // borrar el usuario/flag/ambiente (el historial no debe quedar huérfano).
            $table->foreignId('user_id')->constrained();
            $table->foreignId('feature_id')->constrained();
            $table->foreignId('environment_id')->constrained();

            $table->string('result', 10);          // 'applied' | 'denied'
            // Guardamos el estado como JSON: {"enabled": true, "percentage": 50}
            // Así, si mañana el flag tiene más campos, la tabla no cambia.
            $table->json('old_value')->nullable();
            $table->json('new_value')->nullable();
            $table->text('reason')->nullable();     // obligatorio en 'applied' (lo valida el controlador)
            $table->string('ip_address', 45);       // 45 caracteres alcanza para IPv6

            // Solo created_at: un registro de auditoría nunca se "actualiza".
            $table->timestamp('created_at')->useCurrent();

            // Índices para que los filtros de la página de historial sean rápidos.
            $table->index(['feature_id', 'environment_id']);
            $table->index('created_at');
        });

        // Segunda capa de protección, en la PROPIA base de datos:
        // triggers que abortan cualquier UPDATE o DELETE sobre audit_logs,
        // aunque alguien se salte Laravel y use SQL directo.
        // En PostgreSQL el trigger llama a una función que lanza el error.
        DB::unprepared("
            CREATE OR REPLACE FUNCTION audit_logs_read_only() RETURNS trigger AS $$
            BEGIN RAISE EXCEPTION 'audit_logs es de solo lectura'; END;
            $$ LANGUAGE plpgsql;
        ");
        DB::unprepared('
            CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs
            FOR EACH ROW EXECUTE FUNCTION audit_logs_read_only();
        ');
        DB::unprepared('
            CREATE TRIGGER audit_logs_no_delete BEFORE DELETE ON audit_logs
            FOR EACH ROW EXECUTE FUNCTION audit_logs_read_only();
        ');
        // TRUNCATE no dispara triggers por fila; se bloquea por sentencia.
        DB::unprepared('
            CREATE TRIGGER audit_logs_no_truncate BEFORE TRUNCATE ON audit_logs
            FOR EACH STATEMENT EXECUTE FUNCTION audit_logs_read_only();
        ');
    }

    public function down(): void
    {
        // Borrar la tabla completa (DROP) sí está permitido; los triggers se van con ella.
        Schema::dropIfExists('audit_logs');

        // La función del trigger es un objeto aparte y no se borra con la tabla.
        DB::unprepared('DROP FUNCTION IF EXISTS audit_logs_read_only()');
    }
};
