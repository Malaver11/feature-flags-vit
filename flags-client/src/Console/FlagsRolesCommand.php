<?php

namespace FlagsPortal\Client\Console;

use FlagsPortal\Client\FlagsClient;
use FlagsPortal\Client\RoleSchema;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Para cuando el paquete no encuentra solo los roles del sistema:
 *
 *   php artisan flags:roles                        busca en la base de datos dónde puede estar el rol
 *                                                  de los usuarios, deja elegir y envía los roles al portal
 *   php artisan flags:roles --attribute=tipo_cta   usa esa columna (o relación) del usuario
 *   php artisan flags:roles --attribute=usuario_grupo.grupo_id   o esa tabla que une usuarios con roles
 *   php artisan flags:roles Admin "Jefe de caja"   envía esos roles tal cual (valor=Nombre para ponerles nombre)
 */
class FlagsRolesCommand extends Command
{
    protected $signature = 'flags:roles
        {roles?* : Roles para enviar tal cual, sin buscar (valor o valor=Nombre)}
        {--attribute= : Columna o relación del usuario con el rol, o tabla.columna de una tabla que une usuarios con roles}';

    protected $description = 'Busca los roles del sistema (o los recibe escritos) y los envía al portal de flags';

    /** Partes del nombre de una columna que suelen guardar el rol. */
    private const ROLE_WORDS = ['rol', 'role', 'roles', 'perfil', 'perfiles', 'cargo', 'privilegio', 'privilegios',
        'usertype', 'tipousuario', 'nivelacceso', 'grupo', 'group', 'permiso', 'acceso', 'puesto', 'categoria', 'clase', 'nivel', 'tipo'];

    /** Columnas que nunca son el rol. */
    private const NOT_ROLE = ['id', 'uuid', 'name', 'nombre', 'nombres', 'apellido', 'apellidos', 'email', 'correo',
        'password', 'clave', 'contrasena', 'remember_token', 'username', 'usuario', 'login', 'telefono', 'phone',
        'celular', 'direccion', 'address', 'avatar', 'foto', 'imagen', 'cedula', 'dni', 'documento', 'slug', 'token'];

    public function handle(FlagsClient $flags): int
    {
        if ($typed = $this->argument('roles')) {
            return $this->send($flags, $this->parseTyped($typed));
        }

        // Se busca de nuevo: lo guardado en la caché puede ser de antes de un cambio en la base.
        RoleSchema::forget();
        Cache::forget('flags-client:known-roles');

        $current = $flags->roleAttributeInUse();
        $this->line('Ahora el rol se lee de: '.$flags->roleSource());

        if ($attribute = $this->option('attribute')) {
            return $this->useAttribute($flags, (string) $attribute, $current);
        }

        $candidates = $this->candidates();
        $code = $candidates ? [] : (new RoleSchema)->fromCode();

        if (! $candidates) {
            $this->warn('No se encontró en la base de datos dónde guarda el sistema el rol de cada usuario.');
            if ($code) {
                $this->line('En el código sí salen estos roles: '.implode(', ', array_slice($code, 0, 12)).'.');
            }
        }

        $options = [];
        foreach ($candidates as $candidate) {
            $label = $candidate['description'].': '.implode(', ', array_slice($candidate['roles'], 0, 6))
                .(count($candidate['roles']) > 6 ? '...' : '').($candidate['attribute'] === $current ? '  (la de ahora)' : '');
            $options[$label] = $candidate['attribute'];
        }
        if ($code) {
            $options['Solo enviar los roles del código: '.implode(', ', array_slice($code, 0, 6)).(count($code) > 6 ? '...' : '')] = '__code';
        }
        $options['Escribirlos a mano'] = '__typed';
        $options['Salir sin cambiar nada'] = '__exit';

        if (! $this->input->isInteractive()) {
            // Sin preguntar: se envía lo que ya se lee y se muestran las opciones.
            $this->line('');
            foreach (array_keys($options) as $label) {
                if (! in_array($options[$label], ['__typed', '__exit', '__code'], true)) {
                    $this->line('  '.$label);
                    $this->line('      php artisan flags:roles --attribute='.$options[$label]);
                }
            }

            return $current !== null ? $this->send($flags, $flags->rolesOf($current)) : self::SUCCESS;
        }

        $this->line('');
        $choice = $options[$this->choice('¿Dónde está el rol de cada usuario?', array_keys($options), 0)];

        return match ($choice) {
            '__exit' => self::SUCCESS,
            '__typed' => $this->typed($flags),
            '__code' => $this->send($flags, $code),
            default => $this->useAttribute($flags, $choice, $current),
        };
    }

    /** Lee los roles de esa columna, los envía y ofrece guardarla en el .env. */
    private function useAttribute(FlagsClient $flags, string $attribute, ?string $current): int
    {
        $configured = config('flags.role');
        config(['flags.role' => $attribute]);
        Cache::forget('flags-client:known-roles');
        Cache::forget('flags-client:role-names:'.$attribute);

        $roles = $flags->rolesOf($attribute);
        if (! $roles) {
            $this->error("En {$attribute} no hay roles: no es una columna ni una relación del usuario, o está vacía.");

            return self::FAILURE;
        }
        $this->line("Roles en {$attribute}: ".implode(', ', $roles));

        $labels = $flags->roleLabels($attribute);
        $result = $this->send($flags, array_map(fn (string $role) => ['value' => $role, 'label' => $labels[$role] ?? null], $roles));

        // Si ya se leía de ahí sin configurarlo, no hace falta tocar el .env.
        if ($configured !== $attribute && $attribute !== $current) {
            if ($this->input->isInteractive() && $this->confirm("¿Guardar FLAGS_ROLE_ATTRIBUTE={$attribute} en el .env? Así se lee el rol de cada usuario de ahí", true)) {
                $this->writeEnv('FLAGS_ROLE_ATTRIBUTE', $attribute);
                $this->info('Guardado en el .env.'.(app()->configurationIsCached() ? ' Ejecuta php artisan config:clear para que se use.' : ''));
            } else {
                $this->line("Para que se use, añadir al .env: FLAGS_ROLE_ATTRIBUTE={$attribute}");
            }
        }

        return $result;
    }

    private function typed(FlagsClient $flags): int
    {
        $answer = (string) $this->ask('Roles separados por coma (valor o valor=Nombre, p. ej. 1=Administrador, 2=Cajero)');
        $roles = $this->parseTyped(explode(',', $answer));
        if (! $roles) {
            $this->warn('No se escribió ningún rol.');

            return self::FAILURE;
        }

        $result = $this->send($flags, $roles);
        $this->line('El portal ya los conoce. Para saber el rol de cada usuario, el paquete necesita leerlo de algún sitio:');
        $this->line('FLAGS_ROLE_ATTRIBUTE=<columna> (o tabla.columna) en el .env, o Flags::resolveRoleUsing(fn ($user) => ...) en AppServiceProvider.');

        return $result;
    }

    /**
     * @param  list<string|array{value: string, label?: string|null}>  $roles
     */
    private function send(FlagsClient $flags, array $roles): int
    {
        $result = $flags->sendRoles($roles);
        if (! $result['ok']) {
            $this->error($result['message']);

            return self::FAILURE;
        }
        $this->info(count($roles).' roles enviados al portal: ya se pueden elegir en los flags.');

        return self::SUCCESS;
    }

    /**
     * ["Admin", "1=Cajero"] -> [['value' => 'Admin'], ['value' => '1', 'label' => 'Cajero']]
     *
     * @param  array<int, string>  $typed
     * @return list<array{value: string, label: string|null}>
     */
    private function parseTyped(array $typed): array
    {
        $roles = [];
        foreach ($typed as $item) {
            [$value, $label] = array_pad(array_map('trim', explode('=', (string) $item, 2)), 2, null);
            if ($value !== '') {
                $roles[] = ['value' => $value, 'label' => $label ?: null];
            }
        }

        return $roles;
    }

    /**
     * Columnas de la tabla de usuarios que pueden ser el rol: pocos valores distintos
     * y repetidos entre usuarios. Primero las que se llaman como un rol.
     *
     * @return list<array{attribute: string, description: string, roles: list<string>}>
     */
    private function candidates(): array
    {
        $user = $this->userModel();
        if ($user === null) {
            return [];
        }

        try {
            $table = $user->getTable();
            $total = DB::table($table)->count();
            $columns = Schema::getColumns($table);
        } catch (Throwable) {
            return [];
        }

        $found = [];
        foreach ($columns as $column) {
            $name = (string) $column['name'];
            $type = strtolower((string) ($column['type_name'] ?? ''));
            if (in_array(strtolower($name), self::NOT_ROLE, true) || preg_match('/(_at|_token|_secret|password|email|^two_factor|_hash)$/i', $name)
                || preg_match('/bool|date|time|json|text|blob|bytea|uuid/', $type) && ! preg_match('/^(var)?char|character varying/', $type)) {
                continue;
            }
            try {
                $distinct = DB::table($table)->whereNotNull($name)->distinct()->orderBy($name)->limit(21)->pluck($name);
            } catch (Throwable) {
                continue;
            }
            // Un rol se repite: si cada usuario tiene un valor distinto es otra cosa (salvo con muy pocos usuarios).
            if ($distinct->isEmpty() || $distinct->count() > 20 || ($total >= 4 && $distinct->count() >= $total)
                || $distinct->contains(fn ($value) => ! is_scalar($value) || mb_strlen((string) $value) > 50)) {
                continue;
            }
            $score = $this->roleScore($name);
            if ($score === 0 && $distinct->count() < 2) {
                continue;
            }
            $roles = app(FlagsClient::class)->rolesOf($name);
            $found[] = ['attribute' => $name, 'roles' => $roles ?: $distinct->map(fn ($value) => (string) $value)->all(), 'score' => $score];
        }

        usort($found, fn ($a, $b) => $b['score'] <=> $a['score']);

        // Lo que dice la estructura de la base (columnas que apuntan a otra tabla, tablas
        // que unen usuarios con roles, sí/no) va antes: trae los nombres, no los números.
        $schema = new RoleSchema;
        $result = [];
        foreach ($schema->candidates($user) as $source) {
            $roles = array_keys($schema->rolesOf($source));
            if ($roles) {
                $result[$source['attribute']] = ['attribute' => $source['attribute'], 'description' => $schema->describe($source), 'roles' => $roles];
            }
        }
        foreach ($found as $candidate) {
            $result[$candidate['attribute']] ??= ['attribute' => $candidate['attribute'], 'description' => 'columna '.$candidate['attribute'], 'roles' => array_values($candidate['roles'])];
        }

        return array_slice(array_values($result), 0, 10);
    }

    /** 2 si la columna se llama como un rol (rol, perfil_id, tipo_usuario...), 1 si lo parece, 0 si no. */
    private function roleScore(string $column): int
    {
        if (in_array($column, FlagsClient::ROLE_ATTRIBUTES, true)) {
            return 2;
        }
        $parts = preg_split('/_|(?<=[a-z])(?=[A-Z])/', $column) ?: [];
        $parts = array_map('strtolower', array_filter($parts, fn ($part) => ! in_array(strtolower($part), ['id', 'cod', 'codigo'], true)));

        return array_intersect($parts, self::ROLE_WORDS) || in_array(implode('', $parts), self::ROLE_WORDS, true) ? 1 : 0;
    }

    private function userModel(): ?Model
    {
        $class = config('auth.providers.users.model');

        return is_string($class) && is_subclass_of($class, Model::class) ? new $class : null;
    }

    /** Pone (o cambia) una línea KEY=valor en el .env del sistema. */
    private function writeEnv(string $key, string $value): void
    {
        $path = app()->environmentFilePath();
        $env = is_file($path) ? (string) file_get_contents($path) : '';
        $line = $key.'='.$value;

        $env = preg_match("/^{$key}=.*$/m", $env)
            ? (string) preg_replace("/^{$key}=.*$/m", $line, $env)
            : rtrim($env, "\n").($env === '' ? '' : "\n").$line."\n";

        file_put_contents($path, $env);
    }
}
