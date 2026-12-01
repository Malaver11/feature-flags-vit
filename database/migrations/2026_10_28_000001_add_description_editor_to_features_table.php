<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Descripción escrita en el portal: quién y cuándo. Desde que alguien la escribe,
 * la que informa el sistema conectado ya no la pisa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('features', function (Blueprint $table) {
            $table->foreignId('description_edited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('description_edited_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('features', function (Blueprint $table) {
            $table->dropConstrainedForeignId('description_edited_by');
            $table->dropColumn('description_edited_at');
        });
    }
};
