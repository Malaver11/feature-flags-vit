<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Aplicaciones conectadas al portal (la tienda, un almacén, ...).
 *
 * Cada aplicación se registra sola con la clave común (FLAGS_REGISTRATION_KEY),
 * recibe su propio token y queda "pending" hasta que un Admin la aprueba.
 * Cada flag pertenece a una aplicación.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('applications', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();    // identificador técnico: "tienda"
            $table->string('name');             // nombre visible: "Tienda"
            $table->string('status')->default('pending'); // pending | approved
            // Solo guardamos el hash SHA-256 del token, nunca el token.
            $table->string('token_hash', 64)->nullable()->unique();
            // Lo que la aplicación declara: sus roles y sus flags (ver App\Models\Application).
            $table->json('manifest')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::table('features', function (Blueprint $table) {
            $table->foreignId('application_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
        });

        // Los flags que ya existían son de la tienda de prueba.
        if (DB::table('features')->exists()) {
            $tiendaId = DB::table('applications')->insertGetId([
                'key' => 'tienda',
                'name' => 'Tienda',
                'status' => 'approved',
                'approved_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('features')->update(['application_id' => $tiendaId]);
        }

        Schema::table('features', function (Blueprint $table) {
            $table->foreignId('application_id')->nullable(false)->change();
            // La misma key puede existir en dos aplicaciones distintas.
            $table->dropUnique(['key']);
            $table->unique(['application_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::table('features', function (Blueprint $table) {
            $table->dropUnique(['application_id', 'key']);
            $table->dropConstrainedForeignId('application_id');
            $table->unique('key');
        });

        Schema::dropIfExists('applications');
    }
};
