<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Última vez que el código de la aplicación consultó el flag (lo informa el cliente
 * en /api/sync, como mucho una vez por hora). Sirve para encontrar flags que ya no
 * usa nadie y se pueden borrar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('features', function (Blueprint $table) {
            $table->timestamp('last_used_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('features', function (Blueprint $table) {
            $table->dropColumn('last_used_at');
        });
    }
};
