param([string]$PhpPath, [string]$ComposerPath)
$ErrorActionPreference = 'Stop'
$project = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$tools = Join-Path (Split-Path $project -Parent) '.minskfound-tools'
if (-not $PhpPath) { $found = Get-Command php -ErrorAction SilentlyContinue; $PhpPath = if ($found) { $found.Source } else { Join-Path $tools 'php\php.exe' } }
if (-not (Test-Path -LiteralPath $PhpPath -PathType Leaf)) { throw 'Install PHP 8.4 or supply -PhpPath.' }
$env:PATH = (Split-Path $PhpPath -Parent)+';'+$env:PATH
$temp = Join-Path $project 'storage\framework\php-temp'
New-Item -ItemType Directory -Path $temp -Force | Out-Null
$env:TEMP=$temp; $env:TMP=$temp
if (-not $ComposerPath) { $found = Get-Command composer -ErrorAction SilentlyContinue; $ComposerPath = if ($found) { $found.Source } else { Join-Path $tools 'composer.phar' } }
if (-not (Test-Path -LiteralPath $ComposerPath -PathType Leaf)) { throw 'Install Composer 2 or supply -ComposerPath.' }
Push-Location $project
try {
    if ($ComposerPath.EndsWith('.phar')) { & $PhpPath -d "sys_temp_dir=$temp" $ComposerPath --no-cache install --no-interaction }
    else { & $ComposerPath --no-cache install --no-interaction }
    if ($LASTEXITCODE -ne 0) { throw 'Composer installation failed.' }
    if (-not (Test-Path -LiteralPath '.env')) { Copy-Item -LiteralPath '.env.example' -Destination '.env' }
    $keyLine = Get-Content -LiteralPath '.env' | Where-Object { $_ -match '^APP_KEY=' } | Select-Object -First 1
    if (-not $keyLine -or $keyLine -match '^APP_KEY=\s*$') {
        & $PhpPath -d "sys_temp_dir=$temp" artisan key:generate --no-interaction
        if ($LASTEXITCODE -ne 0) { throw 'Application key generation failed.' }
    } else { Write-Host 'Existing APP_KEY preserved.' }
    Write-Host 'Dependencies and local configuration ready. Configure DB_* and DEMO_PASSWORD in .env.'
    Write-Host 'Then run: php artisan migrate; php artisan db:seed; php artisan test'
    Write-Host 'Existing database data is NOT deleted, and migrations/seed were NOT run automatically.'
} finally { Pop-Location }
