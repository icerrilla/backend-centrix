# Centrix — semana 3.3

01/12/2026. Código acumulado sobre semana 3.2. No hay rutas ni dependencias nuevas. Contrato: [Referencia de API](contrato-api.md). La colección sigue con 101 peticiones, sin ejemplos de respuesta.

## Resultado

- fee es una lista de productos/servicios, predeterminada []; textos de hasta 120 caracteres, sin vacíos ni duplicados ignorando mayúsculas y espacios exteriores. Omitido en PUT conserva; [] limpia; números y null se rechazan.
- Inversión sigue siendo monetaria. Ordenar por inversión nunca suma fee. Sin permiso, ambos órdenes por inversión se ignoran y se usa el orden predeterminado.
- Nuevo permiso PATROCINIOS.VER_INVERSION: granular por rol o extra individual, sin alcance. No amplía visibilidad ni abre borradores. Catálogo: 66 permisos; perfil completo de Operador: 50.
- ADMIN mantiene acceso completo. La primera introducción del permiso lo concede también a los roles con código o nombre Operador, incluido el rol 5 existente si corresponde. No concede nada a Cliente. Las ejecuciones posteriores del seeder respetan una revocación del permiso para Operador. No se reconfiguran sus otros permisos. La concesión inicial de roles existentes se registra en bitácora.
- No se ejecuta configurar-operador automáticamente; ese comando, si se usa, sigue reemplazando intencionalmente su perfil completo y ahora incluye VER_INVERSION.
- Lista, detalle y respuestas de alta, edición, estado e imagen devuelven inversion:null sin permiso. Al editar sin permiso, inversion se conserva aunque el front envíe null, cero, otro monto o un valor inválido. Crear sin permiso guarda inversion:null; se requiere completar el importe con una cuenta autorizada antes de publicar.
- Bitácora conserva los datos reales. Su API oculta importes anteriores/nuevos, snapshots anidados, fees monetarios históricos y descripciones que puedan mostrar cifras cuando el lector no tiene VER_INVERSION. Nunca se sobrescribe el registro original para ocultarlo.

## Migración y respaldo

Nueva migración: database/migrations/2026_12_01_000001_convert_fee_to_text_list.php. No se editan las migraciones aplicadas previamente.

1. Copia todos los patrocinios con su ID, nombre y fee monetario original, incluidos los null, a `patrocinio_fee_respaldos`. Esa tabla no tiene FK, por lo que conserva el respaldo incluso si el patrocinio se elimina después. El patrocinio 5 de producción se respaldará como los demás cuando se ejecute allí.
2. Renombra la columna decimal a `fee_monto_respaldo`, conservando también una copia junto al registro.
3. Crea `fee` JSON y deja los registros existentes en []. No modifica inversion ni otros campos de negocio.
4. Registra la conversión en bitácora sin publicar los importes respaldados. Las tablas/columnas de respaldo no se exponen por el API.

Se ejecuta en mantenimiento: MySQL hace commits implícitos al cambiar el esquema. Los pasos comprueban si el respaldo y las columnas ya existen para permitir reanudar una ejecución parcial sin sobrescribir el respaldo original. No abrir el sitio hasta terminar migración y seeder. Rollback restaura la columna decimal y conserva la tabla de respaldo; no convierte textos nuevos a dinero.

## Archivos

Nuevos:

- database/migrations/2026_12_01_000001_convert_fee_to_text_list.php
- app/Services/InversionPatrocinio.php
- tests/Feature/FeeMigrationTest.php
- tests/Feature/InvestmentPrivacyTest.php

Modificados: Patrocinio (modelo y controlador), CatalogoAccesoController, CatalogoPermisos, AlcanceOperacion, AccessCatalogSeeder, pruebas previas, colección Postman y contrato de API. User, login y /me reutilizan el catálogo y la unión de permisos existentes; no hay endpoints nuevos.

## cPanel por FTP

Primero realizar un respaldo general de la base y archivos desde cPanel. El respaldo específico de fees se crea automáticamente al ejecutar la migración.

En terminal, antes de subir el código:

```bash
cd ~/backend-centrix.podium-sm.com
/opt/cpanel/ea-php82/root/usr/bin/php artisan down --retry=60
```

Extraer `entregas/centrix-semana3.3-cpanel.zip` en la PC y subir su contenido sobre la raíz donde está artisan. Conservar .env, vendor y storage. No subir cachés de bootstrap/cache desde la PC. Mantener PHP web y CLI >=8.2. Ejecutar uno por uno, detenerse ante un error:

```bash
/opt/cpanel/ea-php82/root/usr/bin/php artisan config:clear
/opt/cpanel/ea-php82/root/usr/bin/php artisan route:clear
/opt/cpanel/ea-php82/root/usr/bin/php artisan migrate:status
/opt/cpanel/ea-php82/root/usr/bin/php artisan migrate --force
/opt/cpanel/ea-php82/root/usr/bin/php artisan db:seed --class=AccessCatalogSeeder --force
/opt/cpanel/ea-php82/root/usr/bin/php artisan optimize
/opt/cpanel/ea-php82/root/usr/bin/php artisan up
```

Si aún faltaban catálogos iniciales de semana 2, usar DatabaseSeeder en lugar de solo AccessCatalogSeeder. No usar migrate:fresh, db:wipe, migrate:refresh ni reiniciar la bitácora. El paquete no contiene un SQL con importes, datos de producción ni el respaldo real del servidor.

Si Artisan falla antes de empezar por Laravel Pail no encontrado, limpiar únicamente los archivos generados `bootstrap/cache/packages.php`, `bootstrap/cache/services.php` y `bootstrap/cache/config.php`, como se explicó en la corrección anterior. No borrar carpetas ni datos de negocio.

## Validación y estado real

96 pruebas aprobadas, 2,810 comprobaciones, Pint aprobado. Se probó respaldo de fee=250000 antes de conversión, preservación de inversión, respaldo tras borrado y rollback, validación de listas, privacidad en todas las respuestas, token restringido, extra sin alcance, login/me, revocación, bitácora anidada e histórica y actualización inicial del Operador 5 sin reemplazar sus permisos.

La base local centrix_db en 127.0.0.1 ya se actualizó: se aplicaron las migraciones pendientes de semanas 3, 3.1 y 3.3 y AccessCatalogSeeder. Se conservaron 1 usuario, 3 roles y 0 patrocinios. No había fees monetarios locales que respaldar; la tabla de respaldo local tiene 0 filas. La bitácora pasó de 1 a 2 registros por la concesión inicial al Operador y conserva el anterior. El catálogo local tiene 66 permisos activos. Se ejecutó la migración contra MySQL local y las pruebas con datos poblados en SQLite de memoria.

Producción no fue modificada ni consultada: su respaldo y conversión quedan pendientes de ejecutar los pasos anteriores. Al terminar, comprobar /me con Operador (ver_inversion:true) y Cliente (false), lista/detalle con Cliente (inversion:null, fee:[]), edición sin permiso que conserve el importe, y bitácora sin cifras cuando no se tenga el permiso.
