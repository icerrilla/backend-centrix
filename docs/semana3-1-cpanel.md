# Centrix — actualización de semana 3.1

24/11/2026. Actualización acumulada de código. Contrato completo: [Referencia de API](contrato-api.md). Se mantienen 95 operaciones, 64 permisos en el catálogo y 99 peticiones Postman sin respuestas de ejemplo.

## Cambios

- Ficha: fee independiente (decimal, no negativo, dos decimales), passion_points sin repetidos y marcas acompañantes separadas de principales. Los tres campos nuevos se conservan en PUT si se omiten. Limpiar con fee:null y listas []. Los campos anteriores mantienen sus reglas.
- Orden por inversión = inversión + fee, con ambos nulos al final en ambos sentidos; filtro marca_id en las dos listas. No se almacena la suma.
- Permisos extra: 19 códigos permitidos del catálogo existente; no admite CONSULTAR. Los permisos de rol permanecen granulares y sin esta restricción. No se agregan códigos nuevos.
- Alcance TODOS/PILARES/PATROCINIOS, siempre dentro de los ámbitos del usuario. Obligatorio para extras operativos; no para descargar documentos o crear marcas. Omitido en PUT conserva; al retirar todos los extras operativos se limpia a null.
- Si el permiso lo concede el rol, el alcance no lo restringe. Si solo viene del extra, se comprueba origen y destino en cada escritura, incluidos archivos, aplicaciones y estados. Dentro del alcance se ve todo lo relacionado con el patrocinio, incluidos eventos de otro ámbito, retirados e inactivos. Fuera, sigue la visibilidad de semana 3. Las habilidades del token también se respetan.
- DOCUMENTOS.DESCARGAR conserva su comportamiento fuera del alcance sobre documentos normalmente visibles; por sí solo no abre borradores.
- Extras y alcance se administran con USUARIOS.CREAR/EDITAR, como se acordó. Cambios efectivos en la siguiente petición, con anterior/nuevo y descripción en bitácora. No se reinicia el historial.
- Marcas acompañantes en uso y pilares asignados a alcances no se pueden eliminar. Los pilares se liberan primero cambiando esos alcances.

## Archivos

Nuevos:

- database/migrations/2026_11_24_000001_extend_technical_sheet_and_operation_scope.php
- app/Services/AlcanceOperacion.php
- app/Http/Middleware/ValidarAlcanceOperacion.php
- tests/Feature/WeekThreeOneTest.php

Modificados:

- app/Models/User.php y Patrocinio.php
- app/Http/Controllers/UsuarioController.php, PatrocinioController.php, CatalogoNegocioController.php, EventoController.php, HitoController.php, BeneficioController.php y DocumentoController.php
- app/Http/Middleware/SesionCentrix.php
- app/Services/AccesoNegocio.php
- colleccion postman.json y docs/contrato-api.md

La nueva migración agrega fee y passion_points a patrocinios, alcance_operacion a users y una tabla de marcas acompañantes. No altera marcas principales ni vacía usuarios, patrocinios, permisos o bitácora. Existentes: fee=null, passion_points se responde como [], acompañantes=[], alcance=null. No hay dependencias nuevas de Composer.

## Actualizar por FTP en cPanel

Respaldar base y archivos actuales. Mantener PHP web y CLI >=8.2 y los ajustes de cargas de semana 3. Antes de subir archivos, activar mantenimiento desde la raíz real:

```bash
cd ~/backend-centrix.podium-sm.com
/opt/cpanel/ea-php82/root/usr/bin/php artisan down --retry=60
```

Extraer `entregas/centrix-semana3.1-cpanel.zip` en la PC. Subir su contenido sobre la raíz que contiene artisan. Conservar `.env`, vendor y storage; el paquete no los sustituye. Ejecutar uno por uno, detenerse si aparece un error:

```bash
/opt/cpanel/ea-php82/root/usr/bin/php artisan config:clear
/opt/cpanel/ea-php82/root/usr/bin/php artisan route:clear
/opt/cpanel/ea-php82/root/usr/bin/php artisan migrate:status
/opt/cpanel/ea-php82/root/usr/bin/php artisan migrate --force
/opt/cpanel/ea-php82/root/usr/bin/php artisan optimize
/opt/cpanel/ea-php82/root/usr/bin/php artisan up
```

Si semana 3 ya estaba aplicada, no hace falta ejecutar seeders: no hay códigos nuevos. Si aún faltan permisos de semana 3, ejecutar AccessCatalogSeeder antes de optimize; si faltan los catálogos iniciales de semana 2, usar DatabaseSeeder:

```bash
/opt/cpanel/ea-php82/root/usr/bin/php artisan db:seed --class=AccessCatalogSeeder --force
```

No usar migrate:fresh, migrate:refresh, db:wipe ni reiniciar bitácora por esta actualización. La única forma de verificar que producción quedó actualizada es revisar su migrate:status y probar los servicios; generar el ZIP no despliega nada.

## Aplicación local y verificación

Primero encender MySQL desde Wamp. Desde la raíz:

```powershell
& 'C:\wamp64\bin\php\php8.2.29\php.exe' artisan migrate:status
& 'C:\wamp64\bin\php\php8.2.29\php.exe' artisan migrate
& 'C:\wamp64\bin\php\php8.2.29\php.exe' artisan optimize:clear
```

83 pruebas aprobadas: suite anterior de 72 y 11 nuevas de semana 3.1; 2,556 comprobaciones entre las pruebas finales, con SQLite de memoria. Pint aprobado. Se comprueban persistencia/limpieza, orden, marcas inactivas, permisos extra inválidos, ámbitos, origen/destino, visibilidad ampliada, archivos de otro ámbito, permisos por rol, token restringido y revocación inmediata. La auditoría existente prueba las 95 rutas.

MySQL local en 127.0.0.1:3306 rechazó la conexión: no se aplicaron migraciones ni seeders a la base local real. Producción tampoco se modificó. La migración se verificó en SQLite de memoria, no contra un servidor MySQL activo.
