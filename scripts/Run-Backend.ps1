param(
    [ValidateRange(1024,65535)][int]$Port = 8000,
    [string]$PhpPath
)
$ErrorActionPreference = 'Stop'
$project = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
if (-not $PhpPath) {
    $command = Get-Command php -ErrorAction SilentlyContinue
    if ($command) { $PhpPath = $command.Source }
    else { $PhpPath = Join-Path (Split-Path $project -Parent) '.minskfound-tools\php\php.exe' }
}
if (-not (Test-Path -LiteralPath $PhpPath -PathType Leaf)) { throw 'PHP 8.4 not found. Install PHP or pass -PhpPath.' }
if (-not (Test-Path -LiteralPath (Join-Path $project '.env'))) { throw 'Run Setup.ps1 and configure the database first.' }
$temp = Join-Path $project 'storage\framework\php-temp'
New-Item -ItemType Directory -Path $temp -Force | Out-Null
$env:TEMP = $temp
$env:TMP = $temp
Write-Host "Lost&Found: http://localhost:$Port (Ctrl+C stops only this PHP server)"
# On Windows a local IPv4-only MySQL may take seconds to refuse ::1 on every request.
$oldHost = $env:DB_HOST
$settings = Get-Content -LiteralPath (Join-Path $project '.env')
if (-not $oldHost -and $settings -contains 'APP_ENV=local' -and $settings -contains 'DB_HOST=localhost' -and $settings -contains 'DB_CONNECTION=mysql') {
    $env:DB_HOST = '127.0.0.1'
}
Push-Location $project
try {
    & $PhpPath -d "sys_temp_dir=$temp" -d "upload_tmp_dir=$temp" -d 'upload_max_filesize=5M' -d 'post_max_size=32M' -S "127.0.0.1:$Port" -t public scripts/dev-router.php
    exit $LASTEXITCODE
} finally { Pop-Location; $env:DB_HOST = $oldHost }
