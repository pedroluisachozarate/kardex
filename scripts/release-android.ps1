param(
    [Parameter(Mandatory = $true)]
    [ValidateRange(3, 2100000000)]
    [int]$Version,
    [switch]$SoloFirmar
)

$ErrorActionPreference = 'Stop'
$project = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
. (Join-Path $project 'scripts/native-env.ps1')
$env:ANDROID_HOME = Join-Path $kardexTools 'android-sdk'
$env:ANDROID_SDK_ROOT = $env:ANDROID_HOME
$env:ANDROID_USER_HOME = Join-Path $kardexTools 'android-user'
$env:GRADLE_USER_HOME = Join-Path $kardexTools 'gradle-cache'
$android = Join-Path $project 'native-build/nativephp/android'
$buildTools = Join-Path $env:ANDROID_HOME 'build-tools/36.0.0'
$signing = Join-Path $env:LOCALAPPDATA 'Kardex/Firma'
$release = Join-Path $android 'app/build/outputs/apk/release/app-release-unsigned.apk'
$apk = Join-Path $project "output/android/Kardex-Produccion-v$Version.apk"

if (Test-Path -LiteralPath $apk) { throw "Ya existe la APK v$Version. Usa un número de compilación nuevo." }
if (-not $SoloFirmar) {
    & $kardexPhp (Join-Path $project 'scripts/refresh-native-bundle.php') $Version
    if ($LASTEXITCODE -ne 0) { throw 'No se pudo actualizar el paquete Laravel.' }
    & (Join-Path $project 'scripts/configure-native.ps1')
    Push-Location $android
    try {
        & .\gradlew.bat '-Pkotlin.compiler.execution.strategy=in-process' :app:assembleRelease --console=plain
        if ($LASTEXITCODE -ne 0) { throw 'Falló la compilación de Android.' }
    } finally {
        Pop-Location
    }
}

$metadata = & (Join-Path $buildTools 'aapt.exe') dump badging $release
if ($LASTEXITCODE -ne 0 -or -not ($metadata -match "^package: name='bo\.kardex\.mobile' versionCode='$Version'")) {
    throw 'El identificador o número de compilación de la APK no coincide.'
}

$password = Get-Content -LiteralPath (Join-Path $signing 'password.dpapi') | ConvertTo-SecureString
$credential = [pscredential]::new('kardex', $password)
$env:KARDEX_BUILD_KEY_PASSWORD = $credential.GetNetworkCredential().Password
$candidate = Join-Path $project "output/android/Kardex-Produccion-v$Version.verificar.apk"
try {
    & (Join-Path $buildTools 'apksigner.bat') sign --ks (Join-Path $signing 'kardex.p12') --ks-key-alias kardex --ks-pass env:KARDEX_BUILD_KEY_PASSWORD --out $candidate $release
    if ($LASTEXITCODE -ne 0) { throw 'No se pudo firmar la APK.' }
} finally {
    Remove-Item Env:KARDEX_BUILD_KEY_PASSWORD
}
$verification = & (Join-Path $buildTools 'apksigner.bat') verify --print-certs $candidate
if ($LASTEXITCODE -ne 0) { throw 'La firma de la APK no pasó la verificación.' }
if (-not ($verification -match 'certificate SHA-256 digest: b971097f94ecbcc0bb7e14b4d08dbb80562cf64fb0d174ce8ce96017a6de7c3e$')) {throw 'Firma distinta de la v12.'}
Move-Item -LiteralPath $candidate -Destination $apk
Get-FileHash -LiteralPath $apk -Algorithm SHA256
