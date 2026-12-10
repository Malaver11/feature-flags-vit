# Después de actualizar (git pull)

Ejecuta siempre:

```bash
composer install
npm install
php artisan migrate
```

**No te saltes `php artisan migrate`.** La última versión añade el editor del mapa de módulos y columnas nuevas
en la base de datos. Sin la migración, la página de flags da error 500
(`column "name_edited_by" does not exist`) y los sistemas conectados no pueden sincronizar sus módulos.
