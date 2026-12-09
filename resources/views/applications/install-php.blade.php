# Conectar "{!! $application->name !!}" al portal de feature flags (PHP sin framework)

Este zip trae un solo archivo, `flags.php`, con la dirección del portal ({!! $url !!}) y el token
ya puestos. Funciona con cualquier sistema PHP 8.3 o superior, sin Composer ni framework.

**Este token es de {!! $environment->name !!} ({!! $environment->key !!})**: solo sirve para leer los flags
de ese ambiente. Para instalar el sistema en otro servidor (pruebas, producción) hay que generar en el
portal el token de ese ambiente y descargar su propio `flags.php`.

**Módulos:** viene puesto `'by' => '{!! $by !!}'` en `CONFIG` ({!! ['pages' => 'cada página es un módulo', 'controller' => 'cada controller es un módulo y sus funciones los submódulos', 'carpeta' => 'la carpeta del controller es el módulo, el controller el submódulo y sus funciones los flags de dentro'][$by] !!}). Se puede cambiar ahí cuando se quiera; abajo se explica cada opción.

## 1. Copiar flags.php

Copiar `flags.php` en la raíz del sistema, junto a sus otros archivos `.php`.

## 2. Cargarlo en todas las páginas

Depende de cómo esté hecho el sistema:

### A. Si tiene un archivo que gestiona la conexión (lo normal)

Casi todos los sistemas tienen un archivo que cargan todas las páginas: el de la conexión a la base de
datos (`conexion.php`, `config.php`, `db.php`...). Agregar al principio, justo después de `<?php`:

```php
require_once __DIR__ . '/flags.php';
```

Si ese archivo está en otra carpeta, ajustar la ruta: por ejemplo `__DIR__ . '/../flags.php'`.

### B. Si NO tiene un archivo que gestione las conexiones

Por ejemplo, cuando cada página abre su propia conexión con `new mysqli(...)`. En ese caso no se toca el
código: se le pide a PHP que cargue `flags.php` antes de cada página (`auto_prepend_file`). Seguir los
pasos según cómo se arranque el sistema, siempre con la **ruta completa** de `flags.php`:

- **Servidor de PHP** (`php -S`), desde la raíz del sistema:
  ```
  php -d auto_prepend_file=$PWD/flags.php -S localhost:8080
  ```
  (Hay que arrancarlo siempre así; con un `php -S` normal el sistema funciona, pero sin conexión al portal.)
- **Apache con mod_php** (XAMPP, LAMP...): agregar al `.htaccess` de la raíz:
  ```
  php_value auto_prepend_file "/ruta/completa/del/sistema/flags.php"
  ```
- **PHP-FPM** (Nginx, o Apache con FPM): crear un archivo `.user.ini` en la raíz con:
  ```
  auto_prepend_file = "/ruta/completa/del/sistema/flags.php"
  ```
  PHP-FPM tarda hasta 5 minutos en leer un `.user.ini` nuevo (o reiniciar PHP-FPM).

## 3. Comprobar (recomendado)

Desde la raíz del sistema:

```
php flags.php
```

Debe decir "Conectada, pero pendiente de aprobación" y listar los módulos que encontró.

No es obligatorio: la primera visita a cualquier página hace lo mismo. Pero así se sabe al momento si la
conexión funciona (token y dirección del portal correctos), y el portal conoce todos los módulos antes de
aprobarla, sin esperar a que alguien entre al sistema.

## 4. Aprobar

Avisar a un Admin del portal para que apruebe "{!! $application->name !!}" en **Aplicaciones**.
Hasta entonces el sistema funciona exactamente igual que antes.

## Qué hace flags.php

- **Cada página es un módulo**, encendido. Las páginas de lo mismo se agrupan:
  `productos.php`, `eliminar_producto.php` y `lista_productos.php` → "Módulo producto".
  Al conectarse (`php flags.php` o la primera visita) recorre las páginas y el portal conoce
  **todos** los módulos. Si en el portal se apaga uno, sus páginas muestran el aviso
  "Función no disponible" (el texto se cambia en `CONFIG`: `disabled_title` y `disabled_message`).
- **Si el sistema tiene un menú** (en `menu.php`, `header.php`, `sidebar.php`… o dentro de un `<nav>`),
  **los módulos siguen el menú**: cada sección y cada opción es un módulo, con el nombre que ve el
  usuario, y las páginas o funciones a las que lleva van dentro. Las páginas del mismo módulo van con
  su opción (`anular_factura.php` con `facturas.php`). Lo que no está en el menú se agrupa como se
  explica arriba. Un menú que se arma con datos de la base de datos no se puede leer así.
  `'menu' => false` en `CONFIG` para no leer el menú.
- La portada y el inicio de sesión (`index.php`, `login.php`, `salir.php`, `registro.php`...)
  nunca son módulos: nadie se queda sin poder entrar.
- En el código se pueden usar flags propios, que aparecen solos en el portal:
  ```php
  if (Flags::enabled('nuevo-reporte')) { ... }
  ```
- Si el portal no responde, todo sigue funcionando con los valores por defecto.

## Si el sistema usa controllers

Poner `'by' => 'controller'` en `CONFIG`. Entonces **solo cuentan los controllers**: cada controller
es un módulo y cada una de sus funciones públicas, un submódulo que se puede apagar por separado
(`VentasController::anular` → "Ventas › Anular"). Las páginas sueltas no se leen.

- Son controllers las clases `XxxController` o `XxxControlador` y las que están en una carpeta
  `controllers/` o `controladores/`.
- `create` + `store` son un solo flag (*Alta*) y `edit` + `update` otro (*Edición*).
- El controller y la función de cada visita se averiguan solos, sin configurar nada: por los valores
  de la URL (`?controller=ventas&action=anular`, `?m=ventas&op=anular`, `/ventas/anular`), por el
  archivo del controller, por la clase que pide el autoload del sistema o por lo aprendido en visitas
  anteriores (`?p=fact` → `FacturaController`). Solo la primera visita de una forma nueva pasa sin
  comprobar.
- Para no depender de eso, llamar en el router del sistema antes de ejecutar el controller:
  ```php
  Flags::controller('Ventas', 'anular');
  ```
- `php flags.php` muestra el árbol de controllers y funciones encontrados.

**Agrupado por carpeta:** con `'by' => 'carpeta'` es igual, pero la carpeta del controller es el
módulo, cada controller un submódulo y cada función su propio flag dentro de él:
`ventas/FacturaController.php::anular` → "Ventas › Factura › Anular". Apagar la carpeta apaga todos sus
controllers; apagar un controller, todas sus funciones. Las carpetas que solo agrupan (`controllers/`,
`modulos/`, `app/`...) no cuentan.

## Opcional: configuración

Al principio de `flags.php`, en `CONFIG`:

- `'environment'`: ambiente del portal. Ya viene puesto (`{!! $environment->key !!}`) y tiene que ser el del token.
- `'user'`: clave de `$_SESSION` con el id del usuario. Si no se indica, se busca sola
  (`idUser`, `id_usuario`, `user_id`, `id`, `usuario`...).
- `'role'`: clave de `$_SESSION` con el rol del usuario, para encender flags solo para ciertos roles.
  Si no se indica, se busca sola (`rol`, `perfil`, `tipo_usuario`, `id_rol`, `cargo`, `nivel`...), también
  **dentro** de los datos del usuario: `$_SESSION['usuario']['rol']`, `$_SESSION['user']->perfil`... Lo
  mismo con el id, el email y el nombre. Si en el portal no aparecen los roles, `php flags.php roles`
  los busca en el código (comparaciones con el rol y volcados `.sql` de la tabla de roles), los envía y
  ofrece guardar aquí la clave. También se pueden escribir: `php flags.php roles Administrador 2=Cajero`.
- `'ignore'`: páginas que no son un módulo, por ejemplo `['chart']` para archivos que usan
  varias pantallas.
- `'map'`: páginas que van a un módulo concreto, por ejemplo `['generar' => 'venta']`.

**Guarda este zip en un sitio seguro:** `flags.php` lleva el token y el portal no lo vuelve a
mostrar. Si se pierde, un Admin puede generar otro.
