param([string]$Device)
$ErrorActionPreference='Stop'
. (Join-Path $PSScriptRoot 'native-env.ps1')
$kardexBuild=Join-Path $kardexRoot 'native-build'
if(-not (Test-Path -LiteralPath (Join-Path $kardexBuild 'nativephp.lock'))){throw 'Prepara primero native-build con prepare-native.ps1.'}
$settings=[IO.File]::ReadAllText((Join-Path $kardexBuild '.env'))
foreach ($rule in @('APP_ENV=production','APP_DEBUG=false','KARDEX_MOBILE_LOCAL_HTTP=false','NATIVEPHP_APP_VERSION=\d+\.\d+\.\d+')) {
    if ($settings -notmatch "(?m)^$rule\r?$") {throw "Configuración release inválida. Revisa $rule"}
}
& (Join-Path $PSScriptRoot 'configure-native.ps1') -BuildPath $kardexBuild
Push-Location $kardexBuild
try {
    if($Device){& $kardexPhp artisan native:run android $Device --build=release --no-tty}
    else {& $kardexPhp artisan native:run android --build=release --no-tty}
    if($LASTEXITCODE -ne 0){throw 'La compilación o instalación falló. Revisa native-build/nativephp/android-build.log.'}
} finally {Pop-Location}
