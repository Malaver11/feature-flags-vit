<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cambios programados a la vez (todos los flags de un ambiente, o un flag en todos
 * los ambientes) comparten batch_id: así se pueden cancelar juntos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scheduled_changes', function (Blueprint $table) {
            $table->uuid('batch_id')->nullable()->after('paired_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('scheduled_changes', function (Blueprint $table) {
            $table->dropColumn('batch_id');
        });
    }
};
