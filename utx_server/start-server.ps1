param([string]$Php = 'C:\xampp\php\php.exe')
$ErrorActionPreference = 'Stop'
& $Php (Join-Path $PSScriptRoot 'sw\udp_server.php')
exit $LASTEXITCODE
