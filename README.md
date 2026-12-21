# Kardex

Sistema de gestión de mantenimiento de equipos por proyecto, con Kardex, actividades, evidencias fotográficas y exportación PDF.

## Requisitos

- PHP 8.2 o superior con GD, SQLite y las extensiones requeridas por Laravel.
- Composer y Node.js para instalar dependencias y generar los recursos.

## Instalación local

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
php artisan migrate
npm ci
node scripts/build-css.mjs
powershell -ExecutionPolicy Bypass -File serve.ps1
```

Configura la conexión a la base de datos en `.env` antes de ejecutar las migraciones. El servidor local inicia en http://127.0.0.1:8000.

## Pruebas

```powershell
php artisan test
```

Las credenciales, bases de datos locales, fotos, copias de seguridad y dependencias instaladas no se incluyen en el repositorio.

## Una misma interfaz en Android y PC

La primera vez se necesita conexión para iniciar sesión. El dispositivo recupera los proyectos asignados y sus fichas, intervenciones, actividades e historial. La aplicación guarda los cambios en una base SQLite privada por usuario. Al abrirla, volver al primer plano, guardar o recuperar la red, intenta sincronizar y reintenta los envíos que siguen pendientes. No se necesita una descarga manual. Mientras la app está cerrada, la cola se conserva hasta volver a abrirla.

- El técnico puede crear equipos e intervenciones, editar borradores provisionales creados en ese dispositivo o intervenciones reservadas allí por el mismo técnico, agregar fotos, mediciones y repuestos, generar PDF y dejar envíos a revisión en cola. Guarda el formulario antes de cerrarlo. Los códigos provisionales se reemplazan por los asignados por el servidor.
- Antes de salir a campo, abre con conexión los borradores existentes que vas a editar. Con conexión, al abrir el Kardex con la misma cuenta se recupera la edición, incluso si la reserva viene de una instalación anterior. Sin conexión, solo el dispositivo con la reserva confirmada puede editar. Si otro dispositivo de la cuenta recupera la edición, el servidor conserva los envíos de la versión anterior para revisión. Al cerrar el editor sin cambios con conexión o salir de la cuenta, se liberan las reservas correspondientes. Para trabajar sin red, abre el Kardex con conexión y mantenlo abierto al desconectarte. Los cambios pendientes impiden cerrar sesión desde el menú.
- Si coincide la serie o el código interno dentro del mismo proyecto y tipo de equipo, el registro provisional espera la decisión del supervisor. En el proyecto, con conexión, el supervisor puede vincularlo al equipo existente o autorizar otro. El dispositivo del técnico debe sincronizar de nuevo para completar el registro. Sin serie ni código no se pueden detectar coincidencias.
- Al abrir un borrador en línea el servidor reserva la edición para ese técnico. La sincronización o el envío a revisión libera la reserva. Un supervisor puede liberarla y comparar las versiones marcadas como **Conflicto – revisar**. La copia del dispositivo se conserva en el servidor junto a la versión vigente.
- Solo se descargan las imágenes optimizadas y sus miniaturas al abrir la intervención, la galería o el PDF con conexión. Para imprimir con todas las fotos sin red, abre antes la intervención y deja que termine la descarga.
- Sin conexión, supervisor y consulta tienen acceso de lectura. Administración requiere conexión. Tras cinco días sin verificar la cuenta aparece un aviso. A los siete días solo se puede consultar hasta volver a verificarla.
- Al desactivar una cuenta o retirar un proyecto, el servidor registra los cambios pendientes de descarte. El dispositivo elimina los datos afectados cuando recibe la confirmación. La primera sincronización de una actualización también procesa los borradores del formato anterior. Si no hay red, se conservan.

## Despliegue del servidor

Actualiza primero el servidor central. Mantén `KARDEX_MOBILE_ENABLED=false`, usa HTTPS y respalda la base de datos y las evidencias antes de migrar. Si la PC utiliza otro origen local, ajusta `KARDEX_DESKTOP_ORIGIN` en el servidor. El predeterminado es `http://127.0.0.1:8003`.

Una vez publicada esta revisión en la rama de despliegue, para la instalación de Hostinger con carpeta pública independiente se usan estos comandos.

```bash
cd ~/domains/sistemakardex.com/kardex &&
git pull --ff-only origin main &&
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-scripts &&
rm -f bootstrap/cache/packages.php bootstrap/cache/services.php &&
php artisan package:discover &&
php artisan migrate --force &&
cp public/css/kardex-editor.css public/css/native-shell.css ../public_html/css/ &&
cp public/js/kardex.js public/js/workspace-experience.js public/js/device-sync.js ../public_html/js/ &&
php artisan route:clear &&
php artisan view:clear
```

No copies la base de desarrollo ni el archivo `.env` al directorio público.

## Android

Instala la actualización sobre la aplicación existente con el mismo identificador, la misma firma y un código de versión superior. Desinstalar o borrar el almacenamiento elimina los borradores pendientes. Conserva la configuración y el almacenamiento del dispositivo. Si cambias de firma, sincroniza los borradores con la instalación anterior antes de reemplazarla.

El entorno aislado `native-build` requiere PHP 8.4, Composer, Java 17, Android SDK/NDK y 7-Zip. Para una instalación nueva utiliza `scripts/prepare-native.ps1` con las rutas de PHP, Composer y la URL HTTPS del servidor. Usa `-LocalNetwork` únicamente en una red privada de pruebas. `scripts/configure-native.ps1` integra la cámara, archivos y PDF en Android. Tras una compilación completa, `scripts/refresh-native-bundle.php` actualiza los archivos de la aplicación y las migraciones dentro del paquete. Vuelve a generar el paquete completo si cambian las dependencias.

### Compilación de producción y firma en Windows

Prepara previamente el entorno de Android indicado arriba y configura `KARDEX_SERVER_URL=https://sistemakardex.com`. Usa un código de versión superior al distribuido. Desde PowerShell en la raíz del proyecto ejecuta el siguiente ejemplo para v13.

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\scripts\release-android.ps1 -Version 13
```

El script actualiza el paquete de Laravel, aplica la configuración Android, genera `assembleRelease`, firma con `apksigner` y comprueba la huella SHA-256 de la v12. El resultado queda en `output/android`. El script `run-native.ps1` sirve para el equipo de desarrollo. No se necesita en el teléfono de un técnico. El modo `-LocalNetwork` se reserva para un entorno separado de pruebas.

La firma de esta instalación usa `%LOCALAPPDATA%\Kardex\Firma\kardex.p12`, alias `kardex`, y `password.dpapi` protegido por la cuenta de Windows. La copia de `RespaldoFirma` está en el mismo equipo. Guarda además el keystore en una bóveda empresarial externa y la contraseña en un gestor autorizado independiente. Comprueba la restauración antes de cambiar de equipo. El archivo DPAPI por sí solo no permite recuperar la contraseña desde otra PC. No incluyas estos archivos en Git ni en la APK.

### Controles antes de distribuir

1. Verifica el certificado de firma contra la versión instalada y confirma la titularidad de la clave. Revisa con `aapt dump permissions` y `aapt dump xmltree archivo.apk AndroidManifest.xml` los permisos, los componentes exportados, el bloqueo de copias y del tráfico HTTP. La cámara se abre mediante la aplicación de cámara del sistema y un URI temporal de FileProvider.
2. Android conserva los archivos internos en almacenamiento privado protegido por las credenciales del dispositivo. La sesión y el token se cifran con Laravel y la clave de NativePHP está protegida por Android Keystore. SQLite y las fotos no tienen una segunda capa de cifrado propia. No se ha integrado SQLCipher.
3. Actualiza primero el servidor. En un teléfono de pruebas con bloqueo de pantalla y las aplicaciones bancarias utilizadas por los técnicos, instala sobre la versión anterior desde Google Play interno o mediante un enlace HTTPS controlado. Mantén desactivadas las opciones de desarrollador y la depuración USB.
4. Comprueba inicio, cámara, PDF, funcionamiento sin señal y sincronización. Abre las aplicaciones bancarias antes y después de instalar, también tras reiniciar. Anota modelo, Android, versiones, firma y resultado sin registrar datos bancarios. Si aparece una alerta, suspende la distribución y consulta al banco o al proveedor de seguridad. No desactives las protecciones del teléfono.

## PC

Con las herramientas portables en `tmp/native-tools` y las dependencias de `native-build`, inicia el módulo de PC desde la raíz del proyecto.

```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\serve-desktop.ps1
```

Abre [Kardex para PC](http://127.0.0.1:8003/mobile) y mantén el proceso activo. La URL central se toma de `KARDEX_SERVER_URL` en el entorno de la aplicación. Para probar con el servidor local del puerto 8000, agrega `-LocalServer` al comando anterior. La PC usa `tmp/desktop-mobile` para el entorno normal y `tmp/desktop-local-8000` para las pruebas locales. Conserva ambas carpetas, incluso al limpiar otras herramientas temporales.

## Verificación sin conexión

`php vendor/bin/phpunit --filter OfflineFirstTest` comprueba reservas, conflictos, permisos, reintentos, migración, fotos y revocaciones. `node tests/offline-smoke.cjs` requiere Playwright, Edge y PHP con GD. Arranca dos servidores de prueba en puertos locales, corta la conexión durante la edición y verifica el envío después de recuperarla.
