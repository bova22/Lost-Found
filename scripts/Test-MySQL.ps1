param([string]$PhpPath)
$ErrorActionPreference = 'Stop'
$project = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
if (-not $PhpPath) { $found = Get-Command php -ErrorAction SilentlyContinue; $PhpPath = if ($found) { $found.Source } else { Join-Path (Split-Path $project -Parent) '.minskfound-tools\php\php.exe' } }
if (-not (Test-Path -LiteralPath $PhpPath -PathType Leaf)) { throw 'PHP 8.4 not found.' }
$config = Join-Path $project '.env.testing.mysql'
if (-not (Test-Path -LiteralPath $config)) { throw 'Copy .env.testing.mysql.example to .env.testing.mysql and set TEST_DB_* credentials first. No database was touched.' }
# This file is configuration, not executable code. Never print its secrets.
$settings=@{}
foreach ($line in Get-Content -LiteralPath $config) { if ($line -match '^([A-Z_]+)=(.*)$') { $settings[$matches[1]]=$matches[2].Trim().Trim('"').Trim("'") } }
$env:DB_HOST=$settings['TEST_DB_HOST']; $env:DB_PORT=$settings['TEST_DB_PORT']; $env:DB_USERNAME=$settings['TEST_DB_USERNAME']; $env:DB_PASSWORD=$settings['TEST_DB_PASSWORD']
$env:APP_ENV='testing'; $env:DB_CONNECTION='mysql'; $env:DB_DATABASE='minskfound_test'; $env:DB_URL=''; $env:MINSKFOUND_TEST_MYSQL='1'
if ($env:DB_HOST -notin @('127.0.0.1','localhost')) { throw 'MySQL tests are restricted to a local server.' }
$temp=Join-Path $project 'storage\framework\php-temp'; New-Item -ItemType Directory -Path $temp -Force | Out-Null
Push-Location $project
try { & $PhpPath -d "sys_temp_dir=$temp" vendor/bin/phpunit --configuration=phpunit.mysql.xml; exit $LASTEXITCODE }
finally { Pop-Location }
