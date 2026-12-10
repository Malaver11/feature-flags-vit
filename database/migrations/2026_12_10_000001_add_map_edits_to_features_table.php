<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Editor del mapa: una persona acomoda en el portal lo que detectó el sistema.
 *  - name_edited_*: renombrado a mano. Desde entonces el sistema ya no cambia el nombre.
 *  - parent_edited_*: movido a mano a otro módulo (o arriba del todo). El sistema ya no
 *    cambia dónde está.
 *  - created_in_portal / created_by: grupo creado en el portal para juntar cosas
 *    ("Ventas"). No existe en el código del sistema.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('features', function (Blueprint $table) {
            $table->foreignId('name_edited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('name_edited_at')->nullable();
            $table->foreignId('parent_edited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('parent_edited_at')->nullable();
            $table->boolean('created_in_portal')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('features', function (Blueprint $table) {
            $table->dropConstrainedForeignId('name_edited_by');
            $table->dropConstrainedForeignId('parent_edited_by');
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['name_edited_at', 'parent_edited_at', 'created_in_portal']);
        });
    }
};
