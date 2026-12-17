# Conectar "{!! $application->name !!}" al portal de feature flags

Este zip trae todo lo necesario. Funciona con Laravel 9, 10, 11, 12 o 13 (PHP 8.0.2+) y no hay que cambiar el
código del sistema.

## Forma rápida: doble clic

@if ($path !== '')
1. Descomprime este zip en cualquier sitio: al descargarlo se indicó la carpeta del sistema
   (`{!! $path !!}`) y el instalador va directo a ella.
@else
1. Descomprime este zip **dentro de la carpeta del sistema** (la que tiene `artisan` y `composer.json`),
   por ejemplo en `mi-sistema/conexion/`.
@endif
2. Dale doble clic a **`instalar.bat`** (Windows) o **`instalar.sh`** (Linux; si el explorador pregunta,
   elige "Ejecutar en una terminal").

Se abre una ventana que busca el sistema: primero en la carpeta indicada en el portal, si existe; si no,
subiendo de carpeta en carpeta desde el zip; y si tampoco, pide que arrastres ahí la carpeta del sistema.
Antes de cambiar nada enseña la carpeta, su nombre (`APP_NAME`) y con qué aplicación del portal se va a
conectar, y pregunta si es correcto (Enter = sí). Hace falta PHP en el equipo; en Windows también se busca
el de XAMPP, Laragon o WampServer.

## Desde una terminal (por ejemplo, en un servidor por SSH)

Entra en la carpeta del sistema y ejecuta:

```
php /ruta/donde/descomprimiste/el/zip/instalar.php
```

En Windows igual, con la ruta de Windows: `php C:\Users\yo\Descargas\conexion\instalar.php`.

## Qué hace el instalador

El instalador comprueba que el sistema es compatible, copia el paquete, añade la configuración al `.env`
sin borrar nada (deja una copia en `.env.antes-de-flags`), lo instala con Composer, muestra la conexión y
los módulos detectados y, al final, busca los roles de los usuarios y los envía al portal solo (únicamente si no los
reconoce pregunta dónde están; si el sistema no tiene roles, elige "Salir sin cambiar nada"). Si algo falla, se para y dice qué hacer. Se puede volver a ejecutar sin problema
(por ejemplo, con un zip nuevo).

Si prefieres hacerlo a mano, son los pasos 1 a 3.

## 1. Copiar el paquete

Copia la carpeta `flags-client` de este zip dentro del proyecto. Lo normal es `packages/flags-client`;
puede ir en otra carpeta, pero entonces cambia la ruta en el paso 2. Desde la raíz del proyecto:

```
mkdir -p packages
cp -r /ruta/donde/descomprimiste/el/zip/flags-client packages/
```

Debe quedar así:

```
mi-proyecto/
├── app/
├── composer.json
└── packages/
    └── flags-client/
        ├── composer.json
        └── src/
```

## 2. Instalarlo

Desde la raíz del proyecto:

```
composer config repositories.flags-client path packages/flags-client
composer require flags-portal/client:@dev
```

Si dice *"The `url` supplied for the path (packages/flags-client) repository does not exist"*, la
carpeta no está en `packages/flags-client`: revisar el paso 1.

## 3. Configurar

Añadir al final del `.env` del proyecto (sin borrar lo que ya tiene) el contenido de `flags.env`:

```
{!! $env !!}```

Y luego:

```
php artisan config:clear
php artisan flags:status
```

Debe decir "Conectada, pero pendiente de aprobación".

**Este token es de {!! $environment->name !!} ({!! $environment->key !!})**: solo sirve para leer los flags de
ese ambiente. Para instalar el sistema en otro servidor (pruebas, producción) hay que generar en el portal
el token de ese ambiente y ponerlo en el `.env` de ese servidor. Antes de desplegar en producción:
`php artisan flags:check`.

## 4. Aprobar

Avisar a un Admin del portal para que apruebe "{!! $application->name !!}" en **Aplicaciones**.
Hasta entonces el sistema funciona exactamente igual que antes.

## Qué hace el paquete

**Módulos:** `flags.env` trae `FLAGS_MODULES_BY={!! $by !!}` ({!! ['url' => 'por la dirección: /productos/* es un módulo', 'controller' => 'cada controller es un módulo y sus funciones los submódulos', 'carpeta' => 'la carpeta del controller es el módulo, el controller el submódulo y sus funciones los flags de dentro'][$by] !!}). Se puede cambiar en el `.env` (después, `php artisan config:clear`).

- Detecta los módulos del sistema a partir de sus URL (`/productos/*` → "Módulo productos") y los
  muestra en el portal, **encendidos**. Si en el portal se apaga uno, sus páginas muestran el aviso
  "Función no disponible".
- **Solo por controller:** con `FLAGS_MODULES_BY=controller` en el `.env` y `php artisan config:clear`,
  solo cuentan los controllers: cada controller es un módulo y cada una de sus funciones un submódulo
  (`VentasController@anular` → "Ventas › Anular"), y se puede apagar una sola función. Si se apaga el
  controller, se apagan todas. Las rutas sin controller no se tocan. Para ver lo detectado:
  `php artisan flags:status --modules`.
- **Roles:** se buscan solos (Spatie, columna `role`/`perfil`/`rol_id`...). `php artisan flags:status`
  dice dónde los lee; si no los encuentra, `php artisan flags:roles` busca la columna en la base de
  datos, deja elegirla y envía los roles al portal (o se escriben: `php artisan flags:roles Admin Cajero`).
- En el código se pueden usar flags propios: `Flags::enabled('nuevo-reporte')`, el middleware
  `flag:nuevo-reporte` o `@flag('nuevo-reporte') ... @endflag` en Blade. Aparecen solos en el portal.
- Si el portal no responde, todo sigue funcionando con los valores por defecto.

**Guarda el token en un sitio seguro:** el portal no lo vuelve a mostrar. Si se pierde, un Admin
puede generar otro.

Más detalles en `flags-client/README.md`.
