<?php

namespace FlagsPortal\Client;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Busca el rol de los usuarios en la estructura de la base de datos, para los sistemas
 * donde no está en una columna con nombre de rol (rol, perfil, role_id...):
 *
 *  - belongs: una columna del usuario que apunta a otra tabla (users.acceso -> grupos_usuario.id).
 *  - pivot:   una tabla que une usuarios con roles (usuario_grupo: usuario_id + grupo_id).
 *  - boolean: una columna sí/no (is_admin): roles "admin" y "usuario".
 *
 * Se usan las relaciones declaradas en la base (foreign keys) y, si no las hay, los nombres
 * (grupo_id -> tabla grupos). Solo se elige sola una tabla que se llame como un rol (roles,
 * perfiles, grupos, niveles...): una que apunte a empresas o sucursales solo se ofrece en
 * php artisan flags:roles. Solo lee: nunca escribe en la base. Lo encontrado se guarda un día.
 */
class RoleSchema
{
    /** Palabras de un nombre que casi siempre son un rol. */
    private const STRONG = ['rol', 'roles', 'role', 'perfil', 'perfiles', 'profile', 'profiles', 'cargo', 'cargos',
        'privilegio', 'privilegios', 'usertype', 'usertypes', 'tipousuario', 'tiposusuario', 'tipousuarios',
        'tiposusuarios', 'nivelacceso', 'nivelesacceso', 'accesslevel', 'accesslevels'];

    /** Palabras que suelen ser un rol si apuntan desde el usuario. */
    private const WEAK = ['grupo', 'grupos', 'group', 'groups', 'nivel', 'niveles', 'level', 'levels', 'puesto',
        'puestos', 'rango', 'rangos', 'rank', 'ranks', 'acceso', 'accesos', 'jerarquia', 'jerarquias'];

    /** Nunca son el rol: los permisos van por debajo del rol. */
    private const NEVER = ['permission', 'permissions', 'permiso', 'permisos', 'ability', 'abilities'];

    /** Columnas sí/no que dicen si el usuario es administrador. */
    public const ADMIN_FLAGS = ['is_admin', 'isadmin', 'es_admin', 'esadmin', 'admin', 'administrador', 'es_administrador',
        'is_superadmin', 'is_super_admin', 'superadmin', 'super_admin', 'es_superadmin', 'superusuario',
        'es_superusuario', 'is_superuser', 'superuser', 'is_staff', 'staff'];

    /** Columnas con el nombre del rol, en orden de preferencia (el valor que se envía). */
    private const NAME_COLUMNS = ['name', 'nombre', 'slug', 'codigo', 'code', 'clave', 'key', 'rol', 'perfil', 'grupo',
        'cargo', 'nivel', 'descripcion', 'description', 'titulo', 'title', 'display_name', 'label', 'etiqueta'];

    /** Columnas con un nombre para mostrar en el portal, si hay otra con el valor. */
    private const LABEL_COLUMNS = ['display_name', 'nombre_mostrar', 'label', 'etiqueta', 'titulo', 'title'];

    /** Partes del nombre de una tabla que indican los usuarios. */
    private const USER_WORDS = ['user', 'users', 'usuario', 'usuarios', 'usr', 'account', 'accounts', 'cuenta', 'cuentas'];

    /** Lo ya leído en este proceso. */
    private array $memo = [];

    /**
     * Dónde está el rol, elegido solo, o null. Solo los que se llaman como un rol.
     *
     * @return array<string, mixed>|null
     */
    public function source(Model $user): ?array
    {
        foreach ($this->candidates($user) as $candidate) {
            if ($candidate['score'] >= 2) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Todos los sitios posibles, el mejor primero (para php artisan flags:roles):
     *   ['type' => 'belongs', 'attribute' => 'acceso', 'table' => 'grupos_usuario', 'key' => 'id', 'name' => 'nombre', ...]
     *   ['type' => 'pivot', 'attribute' => 'usuario_grupo.grupo_id', 'pivot' => 'usuario_grupo', 'user' => 'usuario_id', ...]
     *   ['type' => 'boolean', 'attribute' => 'is_admin']
     *
     * @return list<array<string, mixed>>
     */
    public function candidates(Model $user): array
    {
        $key = 'candidates:'.$user->getTable();

        return $this->memo[$key] ??= $this->cached($key, fn () => $this->discover($user)) ?? [];
    }

    /**
     * El sitio de un atributo puesto a mano (FLAGS_ROLE_ATTRIBUTE): "tabla.columna" para
     * una tabla intermedia, o una columna del usuario que apunta a otra tabla o es sí/no.
     * null si es una columna o relación normal (se lee como siempre).
     *
     * @return array<string, mixed>|null
     */
    public function sourceFor(Model $user, string $attribute): ?array
    {
        foreach ($this->candidates($user) as $candidate) {
            if ($candidate['attribute'] === $attribute) {
                return $candidate;
            }
        }

        return null;
    }

    /** Rol del usuario según el sitio encontrado, o null. */
    public function roleOf(Model $user, ?array $source): ?string
    {
        if ($source === null) {
            return null;
        }

        try {
            return match ($source['type']) {
                'boolean' => self::booleanRole($source['attribute'], $user->getAttribute($source['attribute'])),
                'belongs' => $this->names($source)[(string) $user->getAttribute($source['attribute'])] ?? null,
                'pivot' => $this->pivotRole($user, $source),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Roles posibles de un sitio: [valor => nombre para mostrar o null].
     *
     * @return array<string, string|null>
     */
    public function rolesOf(?array $source): array
    {
        if ($source === null) {
            return [];
        }
        if ($source['type'] === 'boolean') {
            return [self::booleanRole($source['attribute'], true) => 'Administrador', 'usuario' => 'Usuario'];
        }

        $roles = [];
        foreach ($this->rows($source) as $row) {
            $roles[$row['value']] = $row['label'];
        }

        return $roles;
    }

    /** "tabla usuario_grupo (usuario_id -> grupos.nombre)" para flags:status. */
    public function describe(array $source): string
    {
        return match ($source['type']) {
            'boolean' => "columna sí/no {$source['attribute']} (".self::booleanRole($source['attribute'], true).' / usuario)',
            'belongs' => "columna {$source['attribute']} -> tabla {$source['table']}.{$source['name']}",
            'pivot' => "tabla {$source['pivot']} ({$source['user']} -> {$source['table']}.{$source['name']})",
            default => $source['attribute'],
        };
    }

    /** Nombre del rol de una columna sí/no: is_admin -> "admin", es_superusuario -> "superusuario". */
    public static function booleanRole(string $column, mixed $value): string
    {
        $truthy = $value === true || in_array($value, [1, '1', 't', 'true', 'y', 's', 'si', 'yes'], true);

        return $truthy ? ((string) preg_replace('/^(is|es)_?/', '', strtolower($column)) ?: 'admin') : 'usuario';
    }

    /** ¿Es una columna sí/no de administrador con valores sí/no? */
    public static function isAdminFlag(string $column, mixed $value): bool
    {
        return in_array(strtolower($column), self::ADMIN_FLAGS, true)
            && ($value === null || is_bool($value) || in_array($value, [0, 1, '0', '1', 't', 'f'], true));
    }

    /**
     * Valores posibles de una columna según la base: enum de PostgreSQL o MySQL y
     * CHECK (rol IN ('a', 'b')), que es como Laravel guarda $table->enum() en
     * PostgreSQL y SQLite. Así salen todos aunque ningún usuario tenga todavía alguno.
     *
     * @return list<string>
     */
    public function choices(Model $user, string $column): array
    {
        $key = 'choices:'.$user->getTable().'.'.$column;

        return $this->memo[$key] ??= $this->cached($key, function () use ($user, $column): array {
            $db = $user->getConnection();
            $table = $user->getTable();
            $values = [];
            switch ($db->getDriverName()) {
                case 'pgsql':
                    $values = $db->table('pg_attribute as a')
                        ->join('pg_class as c', 'c.oid', '=', 'a.attrelid')
                        ->join('pg_enum as e', 'e.enumtypid', '=', 'a.atttypid')
                        ->whereRaw('c.relnamespace in (select oid from pg_namespace where nspname = any(current_schemas(false)))')
                        ->where('c.relname', $table)->where('a.attname', $column)
                        ->orderBy('e.enumsortorder')->pluck('e.enumlabel')->all();
                    if (! $values) {
                        $checks = $db->table('pg_constraint as con')
                            ->join('pg_class as c', 'c.oid', '=', 'con.conrelid')
                            ->whereRaw('c.relnamespace in (select oid from pg_namespace where nspname = any(current_schemas(false)))')
                            ->where('c.relname', $table)->where('con.contype', 'c')
                            ->selectRaw('pg_get_constraintdef(con.oid) as def')->pluck('def')->all();
                        foreach ($checks as $check) {
                            if (preg_match('/^CHECK \(+"?'.preg_quote($column, '/').'"?(\)|::|\s)/', (string) $check)) {
                                preg_match_all("/'((?:[^']|'')*)'/", (string) $check, $matches);
                                $values = str_replace("''", "'", $matches[1]);
                                break;
                            }
                        }
                    }
                    break;
                case 'mysql':
                case 'mariadb':
                    $type = (string) $db->table('information_schema.columns')
                        ->whereRaw('table_schema = database()')->where('table_name', $table)->where('column_name', $column)
                        ->selectRaw('column_type as type')->value('type');
                    if (preg_match('/^(enum|set)\((.*)\)$/i', $type, $match)) {
                        preg_match_all("/'((?:[^']|'')*)'/", $match[2], $matches);
                        $values = str_replace("''", "'", $matches[1]);
                    }
                    break;
                case 'sqlite':
                    $sql = (string) $db->table('sqlite_master')->where('type', 'table')->where('name', $table)->value('sql');
                    if (preg_match('/check\s*\(\s*["`]?'.preg_quote($column, '/').'["`]?\s+in\s*\(([^)]*)\)/i', $sql, $match)) {
                        preg_match_all("/'((?:[^']|'')*)'/", $match[1], $matches);
                        $values = str_replace("''", "'", $matches[1]);
                    }
                    break;
            }

            return array_values(array_slice(array_filter(array_map(
                fn ($value) => mb_substr((string) $value, 0, 50), $values), fn ($value) => $value !== ''), 0, 50));
        }) ?? [];
    }

    /**
     * Roles que aparecen en el código cuando la base no dice nada: hasRole('x'),
     *
     * @role('x'), middleware role:x,y, Role::create(['name' => 'x']), $user->rol == 'x'...
     * Solo sirven para que el portal tenga la lista. Se guarda un día.
     *
     * @return list<string>
     */
    public function fromCode(): array
    {
        return $this->memo['code'] ??= $this->cached('code', function (): array {
            $found = [];
            $read = 0;
            foreach (['app', 'routes', 'resources/views', 'database/seeders', 'Modules', 'modules'] as $dir) {
                $path = base_path($dir);
                if (! is_dir($path)) {
                    continue;
                }
                $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
                foreach ($files as $file) {
                    if ($file->getExtension() !== 'php' || $file->getSize() > 1_000_000 || ++$read > 4000) {
                        continue;
                    }
                    foreach (self::rolesInCode((string) @file_get_contents($file->getPathname())) as $role) {
                        $found[$role] = true;
                    }
                }
            }

            return array_slice(array_keys($found), 0, 50);
        }) ?? [];
    }

    /**
     * @return list<string>
     */
    public static function rolesInCode(string $code): array
    {
        $found = [];
        $quoted = '([\'"])([^\'"\r\n]{1,50})\1';
        $add = function (string $list) use (&$found) {
            preg_match_all('/([\'"])([^\'"\r\n]{1,50})\1/', $list, $values);
            foreach ($values[2] as $value) {
                foreach (preg_split('/[|,]/', $value) ?: [] as $role) {
                    if (($role = trim($role)) !== '') {
                        $found[$role] = true;
                    }
                }
            }
        };

        // hasRole('x'), hasAnyRole(['x', 'y']), assignRole('x')
        if (preg_match_all('/->(?:hasRole|hasAnyRole|hasAllRoles|hasExactRoles|assignRole|syncRoles|removeRole)\s*\(([^)]*)\)/', $code, $matches)) {
            array_map($add, $matches[1]);
        }
        // Bouncer: $user->isA('x'), auth()->user()->isAn('x'). Solo sobre un usuario: isA() es
        // un nombre corriente (BookStack: $pagina->isA('chapter') no es un rol).
        $user = '(?:\$\w*(?:user|usuario|usr|account|cuenta)\w*|auth\(\)->user\(\)|Auth::user\(\)|request\(\)->user\(\)|\$this->user)';
        if (preg_match_all('/'.$user.'\s*->(?:isA|isAn|isNotA|isNotAn)\s*\(([^)]*)\)/i', $code, $matches)) {
            array_map($add, $matches[1]);
        }
        // @role('x'), @hasrole('x|y'), @hasanyrole('x|y'), @unlessrole('x')
        if (preg_match_all('/@(?:role|hasrole|hasanyrole|hasallroles|unlessrole|hasexactroles)\s*\(\s*([^)]*)\)/i', $code, $matches)) {
            array_map($add, $matches[1]);
        }
        // middleware: 'role:admin,editor', 'role:admin|editor', 'perfil:1', 'role_or_permission:x'
        // (no ->load('roles:id,name') ni with('roles:id,name'): eso elige columnas de Eloquent)
        if (preg_match_all('/[\'"](?:role|roles|rol|roles?_or_permission|perfil|perfiles|check_?role|has_?role|is_?role|cargo)\s*:\s*([^\'"\r\n]{1,200})[\'"]/i', $code, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as $i => [$whole, $offset]) {
                $before = substr($code, max(0, $offset - 80), min(80, $offset));
                if (preg_match('/(?:load|with|loadMissing|without|withCount|loadCount)\s*\([^;]*$/i', $before)) {
                    continue;
                }
                $add("'".str_replace("'", '', $matches[1][$i][0])."'");
            }
        }
        // Role::create(['name' => 'x']), Role::firstOrCreate(['nombre' => 'x'])
        if (preg_match_all('/\b(?:Role|Rol|Perfil|Profile|Cargo|Grupo|Group)::(?:create|firstOrCreate|updateOrCreate|findOrCreate|findByName)\s*\(\s*(?:\[\s*[\'"](?:name|nombre|slug)[\'"]\s*=>\s*)?'.$quoted.'/', $code, $matches)) {
            foreach ($matches[2] as $role) {
                $found[$role] = true;
            }
        }
        // $user->rol == 'x', $user->role->name === 'x', 'x' == auth()->user()->perfil
        $property = '->(?:role|rol|perfil|cargo|tipo_usuario|user_type|usertype|nivel_acceso)(?:->(?:name|nombre|slug|codigo))?';
        if (preg_match_all('/'.$property.'\s*(?:===?|!==?|<>)\s*'.$quoted.'/i', $code, $matches)) {
            foreach ($matches[2] as $role) {
                $found[$role] = true;
            }
        }
        if (preg_match_all('/'.$quoted.'\s*(?:===?|!==?|<>)\s*[^;\r\n]{0,60}?'.$property.'\b/i', $code, $matches)) {
            foreach ($matches[2] as $role) {
                $found[$role] = true;
            }
        }

        return array_keys($found);
    }

    /**
     * 3 si el nombre es de un rol (roles, perfil_id, tbl_perfiles...), 2 si suele serlo
     * (grupos, nivel), 0 si no o si es de permisos.
     */
    public static function score(string $name): int
    {
        $parts = preg_split('/[_\-.\s]+|(?<=[a-z])(?=[A-Z])/', $name) ?: [];
        $parts = array_values(array_filter(array_map('strtolower', $parts),
            fn ($part) => ! in_array($part, ['id', 'tbl', 'tb', 'cat', 'fk', 'cod', 'codigo', ''], true)));

        if (array_intersect($parts, self::NEVER)) {
            return 0;
        }
        if (array_intersect($parts, self::STRONG) || in_array(implode('', $parts), self::STRONG, true)) {
            return 3;
        }

        return array_intersect($parts, self::WEAK) || in_array(implode('', $parts), self::WEAK, true) ? 2 : 0;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function discover(Model $user): array
    {
        $db = $user->getConnection();
        $users = $user->getTable();
        $tables = $this->tables($db);
        if (! in_array($users, $tables, true)) {
            return [];
        }

        // Tablas que interesan: los usuarios, las que se llaman como un rol y las que
        // pueden unir usuarios con algo (sus columnas se leen una por una).
        $relevant = array_values(array_filter($tables, fn (string $table) => $table === $users || self::score($table) > 0
            || array_intersect($this->words($table), self::USER_WORDS)));
        $foreign = $this->foreignKeys($db, $relevant);
        $columns = [];
        foreach ($relevant as $table) {
            $columns[$table] = $this->columns($db, $table);
        }
        $foreign = array_merge($foreign, $this->guessedKeys($tables, $columns, $foreign, $db, $users));

        $found = [];
        $userKey = $user->getKeyName();

        // La columna del usuario apunta a otra tabla.
        foreach ($foreign as $fk) {
            if ($fk['table'] !== $users || $fk['foreign_table'] === $users) {
                continue;
            }
            if ($target = $this->target($db, $fk['foreign_table'], $fk['foreign_column'])) {
                $found[] = ['type' => 'belongs', 'attribute' => $fk['column'],
                    'score' => max(self::score($fk['column']), self::score($fk['foreign_table'])), 'order' => 0] + $target;
            }
        }

        // Una tabla une usuarios con otra (pocas columnas: es una tabla intermedia).
        foreach ($foreign as $toUser) {
            if ($toUser['foreign_table'] !== $users || $toUser['table'] === $users || count($columns[$toUser['table']] ?? []) > 8) {
                continue;
            }
            foreach ($foreign as $fk) {
                if ($fk['table'] !== $toUser['table'] || in_array($fk['foreign_table'], [$users, $fk['table']], true)) {
                    continue;
                }
                if ($target = $this->target($db, $fk['foreign_table'], $fk['foreign_column'])) {
                    $found[] = ['type' => 'pivot', 'attribute' => $fk['table'].'.'.$fk['column'], 'pivot' => $fk['table'],
                        'user' => $toUser['column'], 'user_key' => $toUser['foreign_column'] ?: $userKey,
                        'role' => $fk['column'],
                        'score' => max(self::score($fk['column']), self::score($fk['foreign_table']), min(2, self::score($fk['table']))),
                        'order' => 1] + $target;
                }
            }
        }

        // Una columna sí/no de administrador.
        foreach ($columns[$users] ?? [] as $column => $type) {
            if (in_array(strtolower($column), self::ADMIN_FLAGS, true) && preg_match('/bool|bit|tinyint|smallint|^int|integer|char/i', $type)) {
                $found[] = ['type' => 'boolean', 'attribute' => $column, 'score' => 2, 'order' => 2];
            }
        }

        usort($found, fn ($a, $b) => [$b['score'], $a['order']] <=> [$a['score'], $b['order']]);

        return array_slice($found, 0, 12);
    }

    /**
     * Tabla de roles a la que se apunta: su columna clave, la del nombre y la de mostrar.
     * null si no tiene una columna de texto o tiene demasiadas filas para ser de roles.
     *
     * @return array{table: string, key: string, name: string, label: string|null}|null
     */
    private function target(Connection $db, string $table, string $key): ?array
    {
        $columns = $this->columns($db, $table);
        $text = array_keys(array_filter($columns, fn (string $type) => (bool) preg_match('/char|text|string|enum|citext/i', $type)));
        $name = collect(self::NAME_COLUMNS)->first(fn ($column) => in_array($column, $text, true))
            ?? collect($text)->first(fn ($column) => ! preg_match('/(^|_)(uuid|guard_name|guard|password|token|hash|email|icon|icono|color|url)$|_at$/i', $column));
        if ($name === null || ! isset($columns[$key])) {
            return null;
        }
        try {
            if ($db->table($table)->count() > 200) {
                return null;
            }
        } catch (Throwable) {
            return null;
        }
        $label = collect(self::LABEL_COLUMNS)->first(fn ($column) => $column !== $name && in_array($column, $text, true));

        return ['table' => $table, 'key' => $key, 'name' => $name, 'label' => $label];
    }

    /**
     * Filas de la tabla de roles: valor (su nombre) y nombre para mostrar.
     *
     * @return list<array{id: string, value: string, label: string|null}>
     */
    private function rows(array $source): array
    {
        $key = 'rows:'.$source['table'].'.'.$source['name'];

        return $this->memo[$key] ??= $this->cached($key, function () use ($source): array {
            $model = config('auth.providers.users.model');
            $db = is_string($model) && class_exists($model) ? (new $model)->getConnection() : app('db')->connection();

            return $db->table($source['table'])->orderBy($source['key'])->limit(50)
                ->get(array_filter([$source['key'], $source['name'], $source['label']]))
                ->filter(fn ($row) => ($row->{$source['name']} ?? '') !== '')
                ->map(fn ($row) => [
                    'id' => (string) $row->{$source['key']},
                    'value' => mb_substr((string) $row->{$source['name']}, 0, 50),
                    'label' => $source['label'] && ($row->{$source['label']} ?? '') !== '' ? mb_substr((string) $row->{$source['label']}, 0, 100) : null,
                ])->values()->all();
        }, 3600) ?? [];
    }

    /**
     * [id => valor] de la tabla de roles de un sitio (para una columna con el número).
     *
     * @return array<string, string>
     */
    public function idNames(?array $source): array
    {
        return $source === null || $source['type'] === 'boolean' ? [] : $this->names($source);
    }

    /** @return array<string, string> [id => valor] */
    private function names(array $source): array
    {
        return array_column($this->rows($source), 'value', 'id');
    }

    private function pivotRole(Model $user, array $source): ?string
    {
        $id = $user->getAttribute($source['user_key']);
        if ($id === null) {
            return null;
        }
        $names = $this->names($source);
        // El primero de sus roles (como Spatie): el de número más bajo, casi siempre el principal.
        $ids = $user->getConnection()->table($source['pivot'])->where($source['user'], $id)
            ->whereNotNull($source['role'])->orderBy($source['role'])->limit(10)->pluck($source['role']);
        foreach ($ids as $roleId) {
            if (isset($names[(string) $roleId])) {
                return $names[(string) $roleId];
            }
        }

        return null;
    }

    /** @return list<string> */
    private function tables(Connection $db): array
    {
        // SQL directo: con DB_PREFIX, $db->table() se lo añadiría también a pg_tables.
        $names = match ($db->getDriverName()) {
            'pgsql' => array_column($db->select('select tablename as name from pg_tables where schemaname = any(current_schemas(false))'), 'name'),
            'mysql', 'mariadb' => array_column($db->select(
                "select table_name as name from information_schema.tables where table_schema = database() and table_type = 'BASE TABLE'"
            ), 'name'),
            'sqlite' => array_column($db->select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'"), 'name'),
            'sqlsrv' => array_column($db->select('select name from sys.tables'), 'name'),
            // Laravel 9 y 10 no tienen getTables(): con otra base no se busca tabla por tabla.
            default => method_exists($db->getSchemaBuilder(), 'getTables')
                ? array_map(fn ($table) => (string) $table['name'], $db->getSchemaBuilder()->getTables()) : [],
        };

        // Con DB_PREFIX, Laravel trabaja con los nombres sin él: solo cuentan las tablas que lo llevan.
        $prefix = $db->getTablePrefix();
        if ($prefix === '') {
            return array_map('strval', $names);
        }

        return array_values(array_filter(array_map(
            fn ($name) => str_starts_with((string) $name, $prefix) ? substr((string) $name, strlen($prefix)) : null,
            $names,
        )));
    }

    /** Nombre sin el DB_PREFIX de Laravel (las claves foráneas lo traen puesto). */
    private function unprefixed(Connection $db, string $table): string
    {
        $prefix = $db->getTablePrefix();

        return $prefix !== '' && str_starts_with($table, $prefix) ? substr($table, strlen($prefix)) : $table;
    }

    /**
     * Columnas de una tabla con su tipo, como getColumns() de Laravel 11+. En Laravel 9 y
     * 10 (no lo tienen, o no en todas sus versiones) se leen con SQL de cada base.
     *
     * @return list<array{name: string, type: string, type_name: string}>
     */
    public static function columnsOf(Connection $db, string $table): array
    {
        $schema = $db->getSchemaBuilder();
        if (method_exists($schema, 'getColumns')) {
            return array_map(fn ($column) => [
                'name' => (string) $column['name'],
                'type' => (string) ($column['type'] ?? $column['type_name'] ?? ''),
                'type_name' => (string) ($column['type_name'] ?? $column['type'] ?? ''),
            ], $schema->getColumns($table));
        }

        $full = $db->getTablePrefix().$table;
        $rows = match ($db->getDriverName()) {
            'pgsql' => $db->select(
                'select column_name as name, data_type as type, udt_name as type_name from information_schema.columns '
                .'where table_name = ? and table_schema = any(current_schemas(false)) order by ordinal_position',
                [$full],
            ),
            'mysql', 'mariadb' => $db->select(
                'select column_name as name, column_type as type, data_type as type_name from information_schema.columns '
                .'where table_name = ? and table_schema = database() order by ordinal_position',
                [$full],
            ),
            'sqlite' => array_map(
                fn ($row) => (object) ['name' => $row->name, 'type' => $row->type, 'type_name' => strtolower(preg_replace('/\\W.*$/', '', (string) $row->type))],
                $db->select('pragma table_info('.$db->getQueryGrammar()->wrapTable($table).')'),
            ),
            'sqlsrv' => $db->select(
                'select column_name as name, data_type as type, data_type as type_name from information_schema.columns '
                .'where table_name = ? order by ordinal_position',
                [$full],
            ),
            default => [],
        };

        return array_map(fn ($row) => [
            'name' => (string) $row->name,
            'type' => strtolower((string) $row->type),
            'type_name' => strtolower((string) $row->type_name),
        ], $rows);
    }

    /** @return array<string, string> [columna => tipo] */
    private function columns(Connection $db, string $table): array
    {
        return $this->memo["columns:{$table}"] ??= (function () use ($db, $table): array {
            try {
                return collect(self::columnsOf($db, $table))
                    ->mapWithKeys(fn ($column) => [(string) $column['name'] => strtolower((string) ($column['type'] ?? $column['type_name'] ?? ''))])->all();
            } catch (Throwable) {
                return [];
            }
        })();
    }

    /**
     * Relaciones declaradas en la base (de una sola columna). En PostgreSQL y MySQL de
     * una vez; en las demás, tabla por tabla de las que interesan.
     *
     * @param  list<string>  $relevant
     * @return list<array{table: string, column: string, foreign_table: string, foreign_column: string}>
     */
    private function foreignKeys(Connection $db, array $relevant): array
    {
        try {
            $rows = match ($db->getDriverName()) {
                'pgsql' => $db->select(<<<'SQL'
                    select cl.relname as "table", a.attname as "column", fcl.relname as foreign_table, fa.attname as foreign_column
                    from pg_constraint c
                    join pg_class cl on cl.oid = c.conrelid
                    join pg_namespace n on n.oid = cl.relnamespace
                    join pg_class fcl on fcl.oid = c.confrelid
                    join pg_attribute a on a.attrelid = c.conrelid and a.attnum = c.conkey[1]
                    join pg_attribute fa on fa.attrelid = c.confrelid and fa.attnum = c.confkey[1]
                    where c.contype = 'f' and cardinality(c.conkey) = 1 and n.nspname = any(current_schemas(false))
                    SQL),
                'mysql', 'mariadb' => $db->select(<<<'SQL'
                    select table_name as `table`, column_name as `column`, referenced_table_name as foreign_table,
                        referenced_column_name as foreign_column
                    from information_schema.key_column_usage
                    where table_schema = database() and referenced_table_name is not null
                    SQL),
                default => null,
            };
        } catch (Throwable) {
            $rows = null;
        }

        if ($rows === null) {
            $rows = [];
            foreach ($relevant as $table) {
                try {
                    if ($db->getDriverName() === 'sqlite' && ! method_exists($db->getSchemaBuilder(), 'getForeignKeys')) {
                        foreach ($db->select('pragma foreign_key_list('.$db->getQueryGrammar()->wrapTable($table).')') as $fk) {
                            $rows[] = ['table' => $table, 'column' => $fk->from, 'foreign_table' => $fk->table, 'foreign_column' => $fk->to ?? 'id'];
                        }

                        continue;
                    }
                    if (! method_exists($db->getSchemaBuilder(), 'getForeignKeys')) {
                        break;
                    }
                    foreach ($db->getSchemaBuilder()->getForeignKeys($table) as $fk) {
                        if (count($fk['columns']) === 1) {
                            $rows[] = ['table' => $table, 'column' => $fk['columns'][0],
                                'foreign_table' => $fk['foreign_table'], 'foreign_column' => $fk['foreign_columns'][0] ?? 'id'];
                        }
                    }
                } catch (Throwable) {
                    continue;
                }
            }
        }

        return array_map(function ($row) use ($db): array {
            $row = array_map('strval', (array) $row);
            $row['table'] = $this->unprefixed($db, $row['table']);
            $row['foreign_table'] = $this->unprefixed($db, $row['foreign_table']);

            return $row;
        }, $rows);
    }

    /**
     * Relaciones sin declarar, por el nombre: grupo_id / id_grupo / idgrupo -> tabla
     * grupos (o grupo, grupoes) con su columna id (o id_grupo...).
     *
     * @param  list<string>  $tables
     * @param  array<string, array<string, string>>  $columns
     * @param  list<array<string, string>>  $declared
     * @return list<array{table: string, column: string, foreign_table: string, foreign_column: string}>
     */
    private function guessedKeys(array $tables, array $columns, array $declared, Connection $db, string $users = ''): array
    {
        $known = [];
        foreach ($declared as $fk) {
            $known[$fk['table'].'.'.$fk['column']] = true;
        }

        // Muchos sistemas ponen su propio prefijo a todas las tablas (nexopos_users,
        // wp_users, sis_usuarios): role_id también puede ir a nexopos_roles.
        $prefixes = ['', 'tbl_'];
        foreach (array_keys($columns) as $name) {
            if (preg_match('/^([a-z0-9]+_)/i', $name, $m) && count(array_filter($tables, fn ($t) => str_starts_with($t, $m[1]))) >= 3) {
                $prefixes[] = $m[1];
            }
        }
        $prefixes = array_values(array_unique($prefixes));

        $guessed = [];
        foreach ($columns as $table => $list) {
            foreach (array_keys($list) as $column) {
                if (isset($known["{$table}.{$column}"]) || ! preg_match('/^(?:id_?(?<a>[a-z]\w*)|(?<b>\w+?)_?id)$/i', $column, $match)) {
                    continue;
                }
                $base = strtolower($match['a'] ?: $match['b']);
                $names = [Str::plural($base), $base.'s', $base.'es', $base];
                $candidates = [];
                // usuario_id / user_id / id_usuario: la tabla de usuarios del sistema, se llame como se llame
                // (usuarios_prueba, sis_usuarios, usuarios_sistema).
                if ($users !== '' && in_array($base, self::USER_WORDS, true)) {
                    $candidates[] = $users;
                }
                foreach ($prefixes as $prefix) {
                    foreach ($names as $name) {
                        $candidates[] = $prefix.$name;
                    }
                }
                foreach (array_unique($candidates) as $candidate) {
                    if ($candidate === $table || ! in_array($candidate, $tables, true)) {
                        continue;
                    }
                    $targetColumns = $columns[$candidate] ?? $this->columns($db, $candidate);
                    $key = collect(['id', 'id_'.$base, $base.'_id', 'id'.$base, 'codigo', 'code'])->first(fn ($k) => isset($targetColumns[$k]));
                    if ($key !== null) {
                        $guessed[] = ['table' => $table, 'column' => $column, 'foreign_table' => $candidate, 'foreign_column' => $key];
                        break;
                    }
                }
            }
        }

        return $guessed;
    }

    /** @return list<string> */
    private function words(string $name): array
    {
        return array_map('strtolower', preg_split('/[_\-.\s]+|(?<=[a-z])(?=[A-Z])/', $name) ?: []);
    }

    /**
     * Guarda en la caché (un día salvo otro plazo). Si algo falla, null: el sistema
     * sigue sin rol en vez de romperse, y no se vuelve a intentar hasta la próxima hora.
     */
    private function cached(string $key, \Closure $find, int $seconds = 86400): mixed
    {
        try {
            $value = Cache::get(self::prefix().$key);
            if (is_array($value)) {
                return $value;
            }
            $value = $find();
            Cache::put(self::prefix().$key, $value, $seconds);

            return $value;
        } catch (Throwable) {
            try {
                Cache::put(self::prefix().$key, [], 3600);
            } catch (Throwable) {
                // sin caché: nada que guardar
            }

            return null;
        }
    }

    /** Olvida todo lo encontrado: se vuelve a buscar (php artisan flags:roles). */
    public static function forget(): void
    {
        try {
            Cache::forever('flags-client:role-schema:generation', (int) Cache::get('flags-client:role-schema:generation', 0) + 1);
        } catch (Throwable) {
            // sin caché no hay nada guardado
        }
    }

    private static function prefix(): string
    {
        return 'flags-client:role-schema:v1:'.(int) Cache::get('flags-client:role-schema:generation', 0).':';
    }
}
