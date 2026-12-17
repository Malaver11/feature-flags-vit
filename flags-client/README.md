# flags-portal/client

Cliente Laravel del portal de feature flags. Conecta cualquier sistema **Laravel 9, 10, 11, 12 o 13 con PHP 8.0.2+**
sin cambiar su código: se instala, se pone el token y el portal descubre solo sus
módulos (a partir de sus URL) y los flags que use.

## Instalación

1. En el portal, un Admin o Developer entra en **Aplicaciones → Nueva aplicación** (primer token para
   **Desarrollo**, el valor por defecto) y pulsa **Descargar archivos de conexión**. El zip trae este
   paquete, `INSTALAR.md` y `flags.env` con el token y el modo de los módulos que se eligió al descargar (`FLAGS_MODULES_BY`).
   **Lo más fácil:** descomprimirlo dentro de la carpeta del sistema y darle doble clic a `instalar.bat`
   (Windows) o `instalar.sh` (Linux): `installer/instalar.php` busca el sistema solo y hace los pasos 2 a 4.
   A mano, así:
2. Desde la raíz del sistema, copiar la carpeta `flags-client` del zip **dentro de `packages/`**
   (tiene que quedar `packages/flags-client/composer.json`) e instalarlo:
   ```bash
   mkdir -p packages
   cp -r /ruta/del/zip/descomprimido/flags-client packages/
   composer config repositories.flags-client path packages/flags-client
   composer require flags-portal/client:@dev
   ```
3. Añadir a su `.env` el contenido de `flags.env`:
   ```
   FLAGS_URL=http://localhost:8000
   FLAGS_TOKEN=el-token-del-portal
   ```
   `flags.env` trae además, comentada, la línea `FLAGS_ENVIRONMENT=...` del ambiente del token, por si el
   `APP_ENV` del servidor no coincide. Normalmente no hace falta.
4. Comprobar:
   ```bash
   php artisan flags:status
   ```
5. Un Admin aprueba la aplicación en el portal. Hasta entonces, cada flag vale su valor por defecto.

Laravel registra el paquete solo (package discovery). Si el sistema lo tiene desactivado, añadir
`FlagsPortal\Client\FlagsServiceProvider::class` a `bootstrap/providers.php`.

Solo se admiten versiones con soporte de seguridad: Composer no deja instalarlo en un Laravel o
PHP más antiguo.

## Un token por ambiente

Cada token del portal es de **un ambiente** (Desarrollo, Pruebas o Producción) y solo lee ese ambiente.
El paquete deduce el ambiente de `APP_ENV` (`production` → `production`, `staging` → `staging`, el resto →
`development`) o lo toma de `FLAGS_ENVIRONMENT`, y el portal comprueba que coincide con el del token:
**dos cerrojos**. Si no coincide (por ejemplo, el `.env` de desarrollo copiado a un servidor con
`APP_ENV=production`), el portal responde 403 y el sistema usa sus valores por defecto (módulos encendidos,
funciones nuevas apagadas) en vez de recibir los flags de desarrollo. Queda en el log (`Log::error`, como
mucho una vez cada 10 minutos).

Para llevar un sistema a producción:

1. Un Admin pulsa **Generar** en la fila Producción de la aplicación (pantalla **Aplicaciones**, columna Tokens).
2. Ese token va en el `.env` del servidor de producción, con `APP_ENV=production`.
3. En el script de despliegue: `php artisan flags:check`. Si falla, no se despliega.

### `php artisan flags:check`

Muestra `APP_ENV`, el ambiente (y si viene de `FLAGS_ENVIRONMENT` o de `APP_ENV`) y el portal. Falla
(código 1) si:

- faltan `FLAGS_URL` o `FLAGS_TOKEN`;
- `APP_ENV=production` y el ambiente no es `production`;
- `APP_ENV=production` y `FLAGS_URL` es local (`localhost`, `127.0.0.1`, `::1`, `0.0.0.0`, `*.test`,
  `*.local`, `*.localhost`);
- el portal rechaza el token (de otro ambiente, inválido o portal caído).

Si la aplicación está pendiente, solo avisa. Si todo va bien: "Correcto: este sistema lee los flags de
«production» con un token de ese ambiente."

`php artisan flags:status` también falla (código 1) si el token es de otro ambiente, con el mensaje del portal.

## Sistemas PHP sin framework

Este paquete es solo para Laravel. Para sistemas PHP sin framework ni Composer está
`standalone/flags.php`: un solo archivo que se copia en la raíz del sistema y se carga con una línea
(`require_once __DIR__ . '/flags.php';`). El portal lo entrega con la URL, el token y su ambiente
(`'environment'`) ya puestos al elegir **PHP sin framework** en el diálogo del token. Sus instrucciones están al principio del archivo.
Allí también se puede usar el modo por controller: `'by' => 'controller'` en su `CONFIG` (ver abajo).

## Módulos (automático)

Al conectarse, el paquete recorre las rutas del sistema y las organiza en módulos y submódulos.

### Primero, el menú del sistema

Si el sistema tiene su menú en las vistas Blade, **los módulos siguen el menú**: cada sección y cada
opción es un módulo, con el nombre que ve el usuario, y las funciones del controller al que lleva la
opción van debajo. Se lee sin ejecutar las vistas.

```blade
<li class="nav-header">VENTAS</li>
<li><a href="{{ route('facturas.index') }}">Facturas</a></li>
```

| En el código | En el portal |
|---|---|
| sección `VENTAS` | Módulo *Ventas* (`modulo-ventas`) |
| opción *Facturas* → `FacturaController` | Submódulo *Ventas › Facturas* (`modulo-ventas-facturas`) |
| `FacturaController@anular` | *Ventas › Facturas › Anular* (`modulo-ventas-facturas-anular`) |

- Entiende listas anidadas (AdminLTE, treeview), desplegables (`dropdown-menu`), bloques plegables
  (`collapse`) y títulos de sección (`nav-header`, `dropdown-header`, `h6`). Los enlaces pueden ser
  `route('…')`, `url('…')`, `action(…)` o una URL. Cuenta lo que está dentro de un `<nav>`, `<aside>` o
  algo con clase de menú (`sidebar`, `navbar`, `menu`…), o en un archivo que se llama `menu`, `sidebar`, `nav`…
- Si otra opción lleva a otra función del mismo controller, esa función toma el nombre de la opción
  (*Reportes › Movimientos por producto*).
- Lo que no está en el menú sigue la regla de `FLAGS_MODULES_BY` (abajo). Los menús que se arman en el
  navegador (Vue, React, Inertia) o con datos de la base de datos no se pueden leer así.
- `php artisan flags:status --modules` dice cuántas opciones del menú encontró. `FLAGS_MODULES_MENU=false`
  para no leer el menú.

### Lo que no está en el menú: por URL

Con `FLAGS_MODULES_BY=url`, el paquete agrupa las URL por su primer tramo:

| Rutas del sistema | Módulo en el portal |
|---|---|
| `/productos`, `/productos/crear`, `/productos/{id}/editar` | `modulo-productos` |
| `/reportes/ventas`, `/reportes/stock` | `modulo-reportes` |
| `/api/clientes`, `/api/clientes/{id}` | `modulo-api-clientes` |
| `/admin/usuarios` | `modulo-admin-usuarios` |

- Se crean **encendidos**: el sistema funciona igual que antes.
- Si en el portal se apaga un módulo, todas sus URL muestran el aviso **"Función no disponible"**
  (código 503, el de "en mantenimiento"; JSON en peticiones AJAX o de API). Lo hace un middleware que
  el paquete añade solo a los grupos `web` y `api`. El texto se cambia en `config/flags.php` →
  `disabled` (o `FLAGS_DISABLED_TITLE` / `FLAGS_DISABLED_MESSAGE`), y el diseño creando la vista
  `resources/views/flags/disabled.blade.php`, que recibe `$title`, `$message` y `$backAt` (cuándo vuelve, o `null`).
- **Cortes programados con aviso** (en el portal, Programar → "Avisar a los usuarios"): antes del corte se
  añade un aviso al pie de las páginas ("«Módulo Pedidos» no estará disponible hoy de 9:00 a 13:00") y, durante,
  "Función no disponible" dice cuándo vuelve. La hora sale con la del navegador. Lo hace el middleware
  `AnnounceUpcoming`, que el paquete añade solo al grupo `web`, en páginas que ya consultaron los flags.
  Se desactiva con `FLAGS_NOTICE_BANNER=false`.
- Si después se agregan rutas nuevas, se detectan solas.
- Nunca son módulos: la portada, las rutas que empiezan con un parámetro (`/{slug}`), el inicio de
  sesión (`login`, `logout`, `password`, `register`…) y herramientas internas (`telescope`, `horizon`…).
- Para no tratar otros tramos como módulo: `'modules' => ['ignore' => ['ayuda']]` en `config/flags.php`.
- Para desactivar la detección: `FLAGS_MODULES=false`.

### Por controller y por carpeta

Con `FLAGS_MODULES_BY=controller` en el `.env` (y `php artisan config:clear`) **solo cuentan los
controllers**: cada controller es un módulo y cada una de sus funciones, un submódulo.

| En el código | En el portal |
|---|---|
| `VentasController` | Módulo *Ventas* (`modulo-ventas`) |
| `VentasController@index` | Submódulo *Listado* (`modulo-ventas-index`) |
| `VentasController@anular` | Submódulo *Anular* (`modulo-ventas-anular`) |
| `Admin\UsuarioController` | Módulo *Admin › Usuario* (`modulo-admin-usuario`) |
| `Modules\Facturas\Http\Controllers\FacturaController` | Módulo *Factura* (`modulo-factura`) |
| `create` + `store`, `edit` + `update` | Un solo submódulo: *Alta* (`-alta`) y *Edición* (`-edicion`) |

- Apagar una función bloquea solo sus rutas; apagar el controller, todas las suyas.
- `FLAGS_MODULES_BY=carpeta`: la carpeta del controller va delante, carpeta › controller › función
  (`Ventas\FacturaController@anular` → `modulo-ventas` › `modulo-ventas-factura` › `modulo-ventas-factura-anular`;
  `Modules\Ventas\Http\Controllers\...` también va a la carpeta *Ventas*). Las carpetas que solo agrupan
  (`Admin`, `Api`, `V1`... las de `group_prefixes`) no cuentan.
- Las rutas sin controller del propio sistema (closures, `Route::view`, paquetes de `vendor/`) **no son
  módulos**: no aparecen en el portal y nunca se bloquean. Tampoco los controllers de `Auth\`.
- Lo que trae el **starter kit** de Laravel (Breeze, Jetstream, los kits de Vue/React/Livewire) nunca es un
  módulo, en ningún modo: inicio de sesión, registro, contraseñas, verificación, dos pasos y los **ajustes de
  la cuenta** (`settings/profile`, `settings/password`, `settings/appearance`, `settings/security`, `/profile`
  de Breeze). Apagarlos dejaría a todos sin poder entrar o cambiar su contraseña. Un `settings/empresa`
  propio del sistema sí es un módulo.
- `php artisan flags:status --modules` muestra lo detectado y avisa si la configuración está en caché
  (entonces el `.env` no se lee hasta `php artisan config:clear`).

**PHP sin framework:** `'by' => 'controller'` en el `CONFIG` de `flags.php`. Son controllers las clases
`XxxController` / `XxxControlador` y las de las carpetas `controllers/` o `controladores/`; sus funciones
públicas son los submódulos (con las mismas parejas *Alta* y *Edición* que en Laravel). El controller y la
función de cada visita se averiguan solos, sin configurar nombres de parámetros:
- un valor de la petición que nombra un controller y otro que nombra una de sus funciones, en cualquier
  parámetro o tramo de la URL (`?controller=ventas&action=anular`, `?m=ventas&op=anular`, `/ventas/anular`);
- el archivo del controller, si se entra directo (`controllers/VentasController.php?a=anular`);
- la clase que el sistema pide a su autoload;
- lo aprendido: al terminar cada visita se mira qué controller se cargó de verdad y qué parámetro lo
  indicaba (`?p=fact` → `FacturaController`). Un parámetro cuenta cuando llevó a dos o más controllers
  distintos y nunca un mismo valor a dos distintos (así `?id=5` no cuenta). Solo la primera visita de una
  forma nueva pasa sin comprobar.

Para no depender de nada de eso: `Flags::controller('Ventas', 'anular');` en el router del sistema.
`php flags.php` muestra el árbol detectado.
Con `'by' => 'carpeta'`, además, la carpeta del controller es el módulo: carpeta › controller › función
(`ventas/FacturaController.php::anular` → `modulo-ventas` › `modulo-ventas-factura` › `modulo-ventas-factura-anular`).

### Revisar un módulo mal colocado

`php artisan flags:status --modules` (o `php flags.php`) dice junto a cada módulo **de dónde sale**:

```
  Módulo Reportes  (modulo-reportes)  ← menú «Reportes»
    └─ Submódulo Reportes › Ventas  (modulo-reportes-ventas)  ← menú «Ventas»
  Módulo venta  (modulo-venta)  ← página ventas/reportes.php
    └─ Submódulo venta › reporte  (modulo-venta-reporte)  ← página ventas/reportes.php
Posible inversión: «Reportes › Ventas» y «venta › reporte» tienen los mismos nombres al revés...
```

Fuentes: `menú «título»`, `URL /tramo`, `página archivo.php`, `carpeta`, `controller` y `función`. Si el
mismo par de nombres aparece en los dos sentidos avisa de una **posible inversión**: casi siempre el menú
agrupa de una forma y la URL, las páginas o las carpetas del código de la otra. La fuente también va en la
descripción de cada módulo en el portal ("Detectado solo: menú «Ventas»…", "Sale del menú: «Ventas»…"),
para verla sin entrar al sistema.

**Nunca quedan submódulos invertidos.** Cada par de nombres tiene un solo orden en todo el sistema. Si
aparece en los dos sentidos (*Reportes › Ventas* y *Ventas › Reportes*), se decide así:

1. **El menú manda**: si una opción del menú ordena el par, ese es el orden, haya las páginas que haya.
2. Si el menú no dice nada, **la mayoría del código**: el nombre de la ruta (`ventas.reportes.index`, solo
   Laravel) pesa 2, y la URL o la ruta de la página y las carpetas del controller pesan 1. Se suman todas las
   rutas o páginas.
3. Si empatan, va arriba **el nombre más general**, el que agrupa más cosas (*Reportes* con ventas, compras
   y stock).
4. Si siguen empatados, el **orden alfabético**, para que el resultado sea siempre el mismo.

Lo que quedó al revés se gira (las funciones de un controller siempre quedan abajo) y, si coincide con una
opción del menú, se junta con ella. La fuente lo dice: `URL /ventas/reportes (se le dio la vuelta: el menú lo
ordena al revés, 3 votos contra 0)`. Un par que solo aparece en un sentido no se toca nunca. Para desactivarlo:
`FLAGS_MODULES_MAJORITY=false` (Laravel) o `'majority' => false` en `CONFIG` (PHP sin framework); entonces
`flags:status --modules` avisa de las inversiones que haya.

Esto controla pantallas y URL completas. Para apagar algo **dentro** de una pantalla (un botón, un
cálculo) hace falta preguntar por el flag en el código, como se explica abajo.

## Uso en el código (opcional)

```php
use Flags;   // o FlagsPortal\Client\Facades\Flags

if (Flags::enabled('nuevo-reporte')) {
    // ...
}

// Con valor por defecto: encendido mientras el portal no diga otra cosa.
if (Flags::enabled('module-stock', true)) { ... }
```

Rutas (con el flag apagado muestran "Función no disponible"):

```php
Route::get('stock', 'StockController@index')->middleware('flag:module-stock');
Route::get('stock', 'StockController@index')->middleware('flag:module-stock,true'); // encendido por defecto
```

Blade:

```blade
@flag('nuevo-reporte')
    <a href="/reportes/nuevo">Nuevo reporte</a>
@else
    <a href="/reportes">Reportes</a>
@endflag
```

No hace falta declarar los flags en ningún sitio: la primera vez que el código pregunta por uno que
el portal no conoce, el paquete se lo informa al terminar la petición y aparece en el portal.

## Roles (opcional)

Si los usuarios tienen un rol, el portal puede encender un flag solo para algunos roles. **Se busca solo**,
sin configurar nada:

- Spatie (`laravel-permission`), Bouncer o Laratrust.
- Una columna o relación del modelo User: `role`, `rol`, `perfil`, `roles`, `tipo_usuario`, `cargo`, `nivel`…
- Una clave foránea (`role_id`, `rol_id`, `id_rol`, `perfil_id`, `id_perfil`, `tipo_usuario_id`…): el número se
  traduce al nombre con su relación (`role()`, `perfil()`) o buscando en su tabla (`roles`, `perfiles`…,
  columna `name`, `nombre`, `descripcion`…). Al portal llega "Cajero" y no "2".

`php artisan flags:status` dice en la línea **Roles** dónde lo encontró y qué roles tiene el sistema.

**Si no lo encuentra** (o encuentra otra cosa), `php artisan flags:roles`:

- Busca en la tabla de usuarios las columnas que pueden ser el rol (pocos valores que se repiten), muestra
  sus valores y deja elegir una. Envía esos roles al portal y ofrece guardar `FLAGS_ROLE_ATTRIBUTE` en el `.env`.
- Si el rol está en una tabla aparte (`usuario_rol`: `usuario_id` + `rol_id`), lo dice y da la línea de
  `Flags::resolveRoleUsing` para leerlo de ahí.
- También se pueden escribir: `php artisan flags:roles Administrador Cajero` (o `1=Administrador 2=Cajero`
  si se guardan como número). Así el portal los conoce, pero para saber el rol de cada usuario hace falta
  `FLAGS_ROLE_ATTRIBUTE` o `resolveRoleUsing`.
- Sin preguntas: `php artisan flags:roles --attribute=categoria --no-interaction`.

El portal guarda los roles que recibe: basta con hacerlo una vez. A mano:

```
FLAGS_ROLE_ATTRIBUTE=role      # atributo del modelo User: role, perfil, tipo...
```

Si el rol se obtiene de otra forma, en `AppServiceProvider::boot()`:

```php
Flags::resolveRoleUsing(function ($user) {
    return $user->perfil->codigo;
});
```

**PHP sin framework:** `php flags.php roles` busca los roles en el código del sistema: comparaciones con el rol
(`$_SESSION['rol'] == 'Admin'`, `$usuario->perfil === 2`, `in_array($rol, [...])`, `switch ($rol) { case ... }`)
y volcados `.sql` con `INSERT INTO roles/perfiles` (para el nombre de los que son un número). Los muestra,
pregunta y los envía al portal; si la clave de `$_SESSION` no es de las que se buscan solas, ofrece ponerla en
`CONFIG['role']`. También `php flags.php roles Administrador 2=Cajero` para escribirlos.

## Usuarios concretos (opcional)

En el portal, un flag se puede encender para usuarios concretos (beta testers), eligiéndolos con un
buscador. El paquete envía en cada consulta el ID, el rol y, si el usuario los tiene, su email (atributo
`email`) y su nombre (atributo `name`); el portal anota a cada usuario que consulta para poder buscarlo.
Si están en otros atributos, o para no enviarlos:

```
FLAGS_EMAIL_ATTRIBUTE=correo   # otro atributo
FLAGS_NAME_ATTRIBUTE=nombre
FLAGS_NAME_ATTRIBUTE=          # no enviar el nombre
```

Sin email ni nombre, en el portal solo se puede buscar por ID.

## Configuración (opcional)

`php artisan vendor:publish --tag=flags-config` crea `config/flags.php`:

| Clave | `.env` | Por defecto | Para qué |
|---|---|---|---|
| `url` | `FLAGS_URL` | — | Dirección del portal. |
| `token` | `FLAGS_TOKEN` | — | Token de la aplicación para este ambiente. |
| `environment` | `FLAGS_ENVIRONMENT` | según `APP_ENV` | `development`, `staging` o `production` (`local` → `development`). Tiene que ser el del token. |
| `cache_ttl` | `FLAGS_CACHE_TTL` | 30 | Segundos que se guarda la respuesta del portal. |
| `timeout` | `FLAGS_TIMEOUT` | 2 | Segundos máximos de espera al portal. |
| `role` | `FLAGS_ROLE_ATTRIBUTE` | `null` | Atributo del usuario con su rol. |
| `email` | `FLAGS_EMAIL_ATTRIBUTE` | `email` | Atributo del usuario con su email, para elegir usuarios concretos en el portal. Vacío = no se envía. |
| `name` | `FLAGS_NAME_ATTRIBUTE` | `name` | Atributo del usuario con su nombre, para el mismo buscador. Vacío = no se envía. |
| `roles` | — | `[]` | Nombres legibles: `['admin' => 'Administrador']`. |
| `flags` | — | `[]` | Nombre, descripción y valor por defecto: `['module-stock' => ['name' => 'Módulo Stock', 'default' => true]]`. |
| `modules.enabled` | `FLAGS_MODULES` | `true` | Detectar módulos por URL y bloquear los apagados. |
| `modules.prefix` | — | `modulo-` | Prefijo de la key de cada módulo. |
| `modules.group_prefixes` | — | `['api', 'admin']` | Tramos que agrupan por el segundo: `/api/clientes` → `modulo-api-clientes`. |
| `modules.ignore` | — | `[]` | Primeros tramos que no son módulo (además de los de inicio de sesión). |

## Qué pasa si…

| Situación | Resultado |
|---|---|
| Falta `FLAGS_URL` o `FLAGS_TOKEN` | El sistema funciona con los valores por defecto. |
| La aplicación está pendiente o desconectada | Valores por defecto; igualmente informa sus flags al portal. |
| El portal no responde | Valores por defecto; no se reintenta informar (no añade esperas). |
| El token es de otro ambiente | El portal responde 403: valores por defecto y un `Log::error` (como mucho cada 10 min). `flags:status` y `flags:check` fallan. |
| Usuario sin sesión | Se consulta como el usuario `guest`. |

## Métodos

| Método | Devuelve |
|---|---|
| `Flags::enabled($key, $default = null)` | `bool` |
| `Flags::disabled($key, $default = null)` | `bool` |
| `Flags::all()` | `['flag' => bool, ...]` del usuario actual |
| `Flags::status()` | Respuesta del portal con `ok`, `error`, `status`, `environment`, `user`, `role`, `flags`, `notices` |
| `Flags::upcoming()` | Cortes programados que hay que anunciar ya: `[['key', 'name', 'off_from', 'back_at'], ...]` (fechas Carbon) |
| `Flags::backAt($key)` | Cuándo vuelve un flag apagado por un corte con aviso (Carbon), o `null` |
| `Flags::refresh()` | Olvida la caché del usuario actual |
| `Flags::sync()` | Envía al portal los flags y roles declarados |
