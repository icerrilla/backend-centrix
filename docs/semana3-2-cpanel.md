# Centrix — endpoints de semana 3.2

Se agrega DELETE /api/patrocinios/{id} con {"confirmar":true}, permiso de rol PATROCINIOS.ELIMINAR y bitácora. Solo admite borradores y archivados. Publicados: 409 “Archívalo antes de eliminarlo.”

Borra dependientes de negocio y asociaciones dentro de una transacción; elimina imagen del patrocinio, imágenes de eventos, evidencias y documentos privados después del commit. Conserva catálogos, usuarios e historial. Una relación ajena que impida el borrado revierte la operación y conserva archivos. Ver [contrato de API](contrato-api.md).

No se ejecutó ninguna eliminación ni se registró el permiso en la base local real o producción. Las pruebas usan SQLite de memoria y archivos simulados. En particular, no se tocaron los patrocinios 2 y 3 de la solicitud.

## Archivos del ajuste

- app/Http/Controllers/PatrocinioController.php: nuevo destroy.
- routes/api.php: ruta protegida.
- app/Support/CatalogoPermisos.php: permiso nuevo, reutilizado por AccessCatalogSeeder.
- colleccion postman.json: 100 peticiones, sin respuestas de ejemplo; permiso eliminar:false en ejemplo de asignación de rol.
- docs/contrato-api.md: 96 operaciones, códigos y mensajes.
- Pruebas PatrocinioDeletionTest, EndpointAuditTest, AccessSchemaTest y RolePermissionTest.

PATROCINIOS.ELIMINAR no se agrega a la lista de extras; la API de usuarios lo rechaza con 422. Solo ADMIN obtiene el permiso al ejecutar el seeder; a otros roles se les asigna explícitamente. El token también debe permitirlo. Se conserva la visibilidad existente; para administrar borradores/archivados globalmente, el rol también necesita CONSULTAR.

## Actualizar cPanel

Si ya está aplicada semana 3.1, no hay migraciones nuevas ni dependencias nuevas. No ejecutar borrados, comandos de reinicio de bitácora, migrate:fresh ni db:wipe por esta entrega.

El paquete entregas/centrix-semana3.2-cpanel.zip es acumulado. Respaldar archivos y base; activar mantenimiento antes de subirlo:

```bash
cd ~/backend-centrix.podium-sm.com
/opt/cpanel/ea-php82/root/usr/bin/php artisan down --retry=60
```

Extraer el ZIP en la PC y subir el contenido sobre la raíz donde está artisan. Conservar .env, vendor y storage. Después, ejecutar uno por uno y detenerse ante errores:

```bash
/opt/cpanel/ea-php82/root/usr/bin/php artisan config:clear
/opt/cpanel/ea-php82/root/usr/bin/php artisan route:clear
/opt/cpanel/ea-php82/root/usr/bin/php artisan db:seed --class=AccessCatalogSeeder --force
/opt/cpanel/ea-php82/root/usr/bin/php artisan optimize
/opt/cpanel/ea-php82/root/usr/bin/php artisan up
```

Si aún hay migraciones de semanas anteriores pendientes, aplicar sus guías antes de habilitar el sitio. El seeder registra el permiso, conserva datos de negocio y no concede permisos nuevos a los roles distintos de ADMIN. No elimina los patrocinios de prueba.

## Verificación

87 pruebas aprobadas, 2,690 comprobaciones. Pint aprobado. La auditoría cubre las 96 rutas, incluido el endpoint nuevo y los rechazos sin sesión/permiso. Se verificaron borradores y archivados con árbol completo, archivos, conservación de catálogos y otros patrocinios, confirmación, bloqueo de publicados, rol delegado, token restringido, exclusión de extras y reversión ante relaciones ajenas. Todas las pruebas usan SQLite de memoria y Storage::fake; no se probaron borrados sobre MySQL ni producción. Colección de 100 peticiones validada sin enviar solicitudes.

## Asignar permisos al Operador por terminal

Subir app/Console/Commands/ConfigurarOperador.php conservando esa ruta. Requiere CatalogoPermisos.php de semana 3.2 y sus 65 permisos activos en base. No modifica ADMIN, otros roles, permisos extra de personas ni el estado del rol. Comprueba que el ID corresponda a Operador. La asignación es reemplazo de sus permisos de rol; queda en bitácora como administración por terminal.

```bash
cd ~/backend-centrix.podium-sm.com
/opt/cpanel/ea-php82/root/usr/bin/php artisan centrix:configurar-operador 5 --ver
/opt/cpanel/ea-php82/root/usr/bin/php artisan centrix:configurar-operador 5
```

Si falta un permiso, el comando termina sin guardar y pide ejecutar AccessCatalogSeeder. No se ejecutó este comando en la base real ni en producción; se verificó con dos pruebas y 19 comprobaciones en SQLite de memoria. La colección tiene ahora 101 peticiones por la variante específica del rol 5, sin nuevas rutas de API.
