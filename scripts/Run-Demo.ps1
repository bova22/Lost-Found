# Local presentation. Each launch gets a new directory, without resetting any existing database.
param([ValidateRange(1024,65535)][int]$Port = 8001)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$php = (Get-Command php -ErrorAction Stop).Source
if (Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue) { throw "Port $Port is busy." }

$phpArgs = @()
if (-not ((& $php -m) -contains 'pdo_sqlite')) { $phpArgs = @('-d','extension=pdo_sqlite') }
$dir = Join-Path $root ('storage\demo\' + [guid]::NewGuid().ToString('N'))
$origin = "http://127.0.0.1:$Port"
foreach ($folder in 'framework\views','framework\sessions','framework\cache\data','app\private','logs','tmp') {
    New-Item -ItemType Directory -Force -Path (Join-Path $dir $folder) | Out-Null
}
$db = (New-Item -ItemType File -Path (Join-Path $dir 'demo.sqlite')).FullName
$settings = @{
    APP_ENV = 'local'; APP_DEBUG = 'false'; APP_URL = $origin; FRONTEND_URL = $origin
    APP_CONFIG_CACHE = (Join-Path $dir 'config.php'); APP_ROUTES_CACHE = (Join-Path $dir 'routes.php')
    LARAVEL_STORAGE_PATH = $dir; DB_CONNECTION = 'sqlite'; DB_DATABASE = $db; DB_URL = '(null)'
    SESSION_COOKIE = "lf-demo-$Port"; SESSION_DRIVER = 'database'; SESSION_DOMAIN = '(null)'
    SESSION_SECURE_COOKIE = 'false'; SANCTUM_STATEFUL_DOMAINS = "127.0.0.1:$Port"
    CACHE_STORE = 'file'; MAIL_MAILER = 'array'; QUEUE_CONNECTION = 'sync'
    TEMP = (Join-Path $dir 'tmp'); TMP = (Join-Path $dir 'tmp')
}
$previous = @{}
Push-Location $root
try {
    foreach ($key in $settings.Keys) {
        $previous[$key] = [Environment]::GetEnvironmentVariable($key, 'Process')
        [Environment]::SetEnvironmentVariable($key, $settings[$key], 'Process')
    }
    & $php @phpArgs scripts/check-demo.php $db $dir
    if ($LASTEXITCODE) { throw 'Demo isolation check failed. Set APP_KEY and DEMO_PASSWORD in .env.' }
    & $php @phpArgs artisan migrate --database=sqlite --seed --no-interaction
    if ($LASTEXITCODE) { throw 'Demo preparation failed.' }
    Write-Host "Lost&Found DEMO: $origin (Ctrl+C to stop)"
    Write-Host "Local data: $dir"
    & $php @phpArgs -d 'upload_max_filesize=5M' -d 'post_max_size=32M' -S "127.0.0.1:$Port" -t public scripts/dev-router.php
} finally {
    foreach ($key in $previous.Keys) {
        [Environment]::SetEnvironmentVariable($key, $previous[$key], 'Process')
    }
    Pop-Location
}
