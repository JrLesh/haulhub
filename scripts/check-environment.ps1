$ErrorActionPreference = 'Stop'
$missing = @()
foreach ($command in @('git','node','npm.cmd','php','composer','docker')) {
    if (-not (Get-Command $command -ErrorAction SilentlyContinue)) {
        Write-Host "MISSING: $command" -ForegroundColor Yellow
        $missing += $command
    } else { Write-Host "FOUND: $command" -ForegroundColor Green }
}
if ($missing.Count -gt 0) { Write-Host 'Install missing tools, reopen the terminal and retry.'; exit 1 }
& git --version
& node --version
& npm.cmd --version
& php --version
& composer --version
& docker --version
& docker compose version
if ((& php -m) -contains "pdo_pgsql") { Write-Host "pdo_pgsql enabled" } else { Write-Host "pdo_pgsql missing" -ForegroundColor Yellow }
Write-Host 'Compare versions with docs/SETUP_WINDOWS.md. Check Docker Desktop is running with docker info.'
