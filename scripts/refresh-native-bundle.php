<?php
// Refresh application-only files after a verified full build; native dependencies remain unchanged.
$root = dirname(__DIR__);
$build = $root.'/native-build';
$version = (int)($argv[1] ?? 0);
if ($version < 3) { throw new RuntimeException('Indica un número de compilación nuevo.'); }
$files = ['bootstrap/app.php', 'config/mobile.php'];
foreach (['app', 'resources/views', 'routes', 'database/migrations', 'public/css', 'public/js'] as $directory) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS)) as $entry) {
        if ($entry->isFile() && in_array($entry->getExtension(), ['php','js','css','json'], true)) {
            $files[] = str_replace('\\', '/', substr($entry->getPathname(), strlen($root) + 1));
        }
    }
}
foreach ($files as $file) { if (! is_readable($root.'/'.$file)) { throw new RuntimeException('Falta el archivo '.$file); } }
$zip = new ZipArchive;
$archive = $build.'/nativephp/android/app/src/main/assets/laravel_bundle.zip';
if ($zip->open($archive) !== true) { throw new RuntimeException('Primero genera la compilación completa.'); }

foreach ($files as $file) {
    $dir = dirname($build.'/'.$file);
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) { throw new RuntimeException('No se pudo crear '.$dir); }
    $source = file_get_contents($root.'/'.$file);
    if ($source === false || file_put_contents($build.'/'.$file, $source) === false || ! $zip->addFromString($file, $source)) { throw new RuntimeException('No se pudo actualizar '.$file); }
}
// Remove retired application files from previous native bundles. Keep the SQLite store and its migrations.
foreach (['app/Livewire/MobileWorkspace.php', 'resources/views/livewire/mobile-workspace.blade.php',
    'resources/views/mobile.blade.php', 'resources/views/mobile-desktop-bootstrap.blade.php',
    'resources/views/partials/mobile-summary-pagination.blade.php', 'resources/views/partials/mobile-editor.blade.php',
    'public/css/mobile-offline.css', 'public/js/desktop-offline.js'] as $retired) {
    if ($zip->locateName($retired) !== false) { $zip->deleteName($retired); }
}
// NativePHP builds Composer with an authoritative class map. An incremental
// bundle needs the existing PSR-4 mapping to discover newly added App classes.
$loaderPath = 'vendor/composer/autoload_real.php';
$loader = $zip->getFromName($loaderPath);
if ($loader === false || ! str_contains((string) $zip->getFromName('vendor/composer/autoload_psr4.php'), "'App\\\\'")) {
    throw new RuntimeException('Falta la configuración PSR-4. Genera una compilación completa.');
}
if (! $zip->addFromString($loaderPath, str_replace('->setClassMapAuthoritative(true)', '->setClassMapAuthoritative(false)', $loader))) {
    throw new RuntimeException('No se pudo actualizar el cargador de clases.');
}
$setVersion = static function (string $environment) use ($version): string {
    if (!preg_match('~^KARDEX_SERVER_URL=https://[a-z0-9.-]+(?::\d+)?/?\r?$~mi', $environment)) {
        throw new RuntimeException('Release requiere un servidor HTTPS.');
    }
    foreach (['APP_ENV'=>'production','APP_DEBUG'=>'false','KARDEX_MOBILE_LOCAL_HTTP'=>'false','NATIVEPHP_APP_VERSION'=>'1.0.'.$version] as $key=>$value) {
        $environment = preg_replace('/^'.$key.'=.*$/m', $key.'='.$value, $environment, -1, $count);
        if ($count !== 1) { throw new RuntimeException('Revisa '.$key); }
    }
    $environment = preg_replace('/^NATIVEPHP_APP_VERSION=1\.0\.\d+\r?$/m', 'NATIVEPHP_APP_VERSION=1.0.'.$version, $environment);

    return preg_match('/^NATIVEPHP_APP_VERSION_CODE=/m', $environment)
        ? preg_replace('/^NATIVEPHP_APP_VERSION_CODE=.*$/m', 'NATIVEPHP_APP_VERSION_CODE='.$version, $environment)
        : rtrim($environment)."\nNATIVEPHP_APP_VERSION_CODE=$version\n";
};
$environment = file_get_contents($build.'/.env');
$bundledEnvironment = $zip->getFromName('.env');
if ($environment === false || $bundledEnvironment === false) { throw new RuntimeException('Falta la configuración del paquete Android.'); }
if (file_put_contents($build.'/.env', $setVersion($environment)) === false || ! $zip->addFromString('.env', $setVersion($bundledEnvironment))) { throw new RuntimeException('No se pudo actualizar la versión en la configuración.'); }
if (! $zip->close()) { throw new RuntimeException('No se pudo guardar el paquete.'); }
$metaPath = $build.'/nativephp/android/app/src/main/assets/bundle_meta.json';
$meta = json_decode(file_get_contents($metaPath), true, flags: JSON_THROW_ON_ERROR);
$meta['version_code'] = $version;
if (preg_match('/^1\.0\.\d+$/', $meta['version'] ?? '')) {
    $meta['version'] = '1.0.'.$version;
}
file_put_contents($metaPath, json_encode($meta, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
$gradlePath = $build.'/nativephp/android/app/build.gradle.kts';
$gradle = preg_replace('/versionCode = [0-9]+/', 'versionCode = '.$version, file_get_contents($gradlePath));
$gradle = preg_replace('/versionName = "1\.0\.\d+"/', 'versionName = "1.0.'.$version.'"', $gradle);
file_put_contents($gradlePath, $gradle);
echo "Paquete de aplicación actualizado; compilación $version.\n";
