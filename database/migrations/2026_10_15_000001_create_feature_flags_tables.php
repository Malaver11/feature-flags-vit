<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 1: crea las 3 tablas del sistema de feature flags.
 *
 *  environments          -> los ambientes (development, staging, production)
 *  features              -> los flags (ej. "nuevo-checkout")
 *  environment_feature   -> tabla pivote: el estado de CADA flag en CADA ambiente
 *
 * El nombre "environment_feature" sigue la convención de Laravel para tablas
 * pivote: los dos modelos en singular y en orden alfabético.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('environments', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();   // identificador técnico: "production"
            $table->string('name');            // nombre visible: "Producción"
            $table->unsignedTinyInteger('sort_order')->default(0); // para ordenar columnas en la UI
            $table->timestamps();
        });

        Schema::create('features', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();   // lo que usa el código: "new-checkout"
            $table->string('name');            // nombre legible: "Nuevo checkout"
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('environment_feature', function (Blueprint $table) {
            $table->id();
            // constrained() crea la llave foránea; cascadeOnDelete() borra estas
            // filas si se borra el flag o el ambiente.
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('feature_id')->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            // Porcentaje de usuarios que ven el flag cuando está encendido (0-100).
            $table->unsignedTinyInteger('percentage')->default(100);
            $table->timestamps();

            // Un flag solo puede tener UNA fila por ambiente.
            $table->unique(['environment_id', 'feature_id']);
        });
    }

    public function down(): void
    {
        // Se borran en orden inverso por las llaves foráneas.
        Schema::dropIfExists('environment_feature');
        Schema::dropIfExists('features');
        Schema::dropIfExists('environments');
    }
};
