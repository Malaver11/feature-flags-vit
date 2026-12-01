<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Un token por aplicación Y ambiente (antes, uno por aplicación para todo).
 *
 * El token de desarrollo solo puede leer los flags de desarrollo: si alguien copia
 * el .env de su máquina al servidor de producción, el portal rechaza la consulta
 * en vez de darle a producción los flags de desarrollo.
 *
 * Los tokens que ya existían pasan a ser de "development", que es lo que usan los
 * sistemas conectados en local: siguen funcionando sin tocar su .env.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('application_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            // Solo el hash SHA-256 del token, nunca el token.
            $table->string('token_hash', 64)->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->unique(['application_id', 'environment_id']); // uno por ambiente
        });

        $development = DB::table('environments')->where('key', 'development')->value('id');

        if ($development) {
            foreach (DB::table('applications')->whereNotNull('token_hash')->get() as $application) {
                DB::table('application_tokens')->insert([
                    'application_id' => $application->id,
                    'environment_id' => $development,
                    'token_hash' => $application->token_hash,
                    'last_used_at' => $application->last_seen_at,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn('token_hash');
        });
    }

    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->string('token_hash', 64)->nullable()->unique()->after('status');
        });

        // Vuelve a quedar uno por aplicación: el de desarrollo (los demás se pierden).
        $development = DB::table('environments')->where('key', 'development')->value('id');

        foreach (DB::table('application_tokens')->where('environment_id', $development)->get() as $token) {
            DB::table('applications')->where('id', $token->application_id)->update(['token_hash' => $token->token_hash]);
        }

        Schema::dropIfExists('application_tokens');
    }
};
