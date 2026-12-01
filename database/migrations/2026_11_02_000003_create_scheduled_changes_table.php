<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cambios programados: encender o apagar un flag en un ambiente a una fecha y hora.
 * Los aplica "php artisan flags:run-scheduled" (cada minuto, con el scheduler).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('environment_feature_id')->constrained('environment_feature')->cascadeOnDelete();
            // Quién lo programó: se aplica con SUS permisos y a su nombre en el historial.
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->boolean('enabled');
            $table->unsignedTinyInteger('percentage')->nullable(); // null = el que tenga (o 100 % si estaba al 0)
            $table->timestamp('run_at');
            $table->text('reason');
            $table->string('ip_address', 45);
            $table->string('status', 10)->default('pending'); // pending | applied | skipped | failed | cancelled
            $table->text('result')->nullable(); // por qué se saltó, falló o sigue esperando
            $table->foreignId('audit_log_id')->nullable()->constrained();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'run_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_changes');
    }
};
