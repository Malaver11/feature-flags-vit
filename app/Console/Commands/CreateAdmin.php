<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * Crea el primer Admin del portal al instalarlo (no hay registro público: el resto de
 * usuarios los crea un Admin desde "Usuarios"). Pregunta lo que no se pase como opción:
 *
 *   php artisan flags:admin
 *   php artisan flags:admin --name="Ana Pérez" --email=ana@empresa.com
 *
 * La contraseña siempre se pregunta (así no queda en el historial de la terminal).
 * Al entrar por primera vez el portal le pedirá activar la verificación en dos pasos.
 */
class CreateAdmin extends Command
{
    protected $signature = 'flags:admin
        {--name= : Nombre que se verá en el portal}
        {--email= : Correo con el que entrará}';

    protected $description = 'Crea un usuario Admin del portal (el primero, al instalar)';

    public function handle(): int
    {
        $name = $this->stringOption('name') ?? text('Nombre', required: true);
        $email = $this->stringOption('email') ?? text('Correo', required: true);
        $password = password('Contraseña', required: true, hint: 'Mínimo 8 caracteres');
        $confirmation = password('Repite la contraseña', required: true);

        $validator = Validator::make(
            ['name' => $name, 'email' => $email, 'password' => $password, 'password_confirmation' => $confirmation],
            [
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255', 'unique:users,email'],
                'password' => ['required', 'string', Password::default(), 'confirmed'],
            ],
            attributes: ['name' => 'nombre', 'email' => 'correo', 'password' => 'contraseña'],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        // "role" no está en #[Fillable] a propósito: se asigna aparte.
        $user = new User(['name' => $name, 'email' => $email, 'password' => $password]);
        $user->forceFill(['role' => Role::Admin, 'email_verified_at' => now()])->save();

        $this->info("Admin creado: {$user->email}. Entra en ".url('/login').' (te pedirá activar la verificación en dos pasos).');

        return self::SUCCESS;
    }

    /** La opción si se pasó con texto; si no, null (y se pregunta). */
    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
