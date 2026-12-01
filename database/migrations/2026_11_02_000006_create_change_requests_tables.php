<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Aprobación en producción: un Developer propone cambios (uno o varios flags de una
 * aplicación en un ambiente) y un Release Manager o Admin los aprueba o rechaza.
 * También las crea "Pasar de un ambiente a otro" cuando el destino necesita aprobación.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->constrained();
            // Si viene de "Pasar de un ambiente a otro": el ambiente de origen.
            $table->foreignId('source_environment_id')->nullable()->constrained('environments');
            $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();
            $table->text('reason');
            $table->string('ip_address', 45);
            $table->string('status', 10)->default('pending'); // pending | approved | rejected | cancelled
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable(); // por qué se rechazó (o nota al aprobar)
            $table->timestamps();

            $table->index(['status', 'environment_id']);
        });

        Schema::create('change_request_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('change_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_feature_id')->constrained('environment_feature')->cascadeOnDelete();
            $table->json('old_value'); // cómo estaba al proponerlo
            $table->json('new_value'); // cómo quedará
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('change_request_items');
        Schema::dropIfExists('change_requests');
    }
};
