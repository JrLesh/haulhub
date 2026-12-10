# Read-only HTTP checks except an anonymous session created by the CSRF endpoint.
# Fixed loopback staging endpoint; do not point at a live production host.
$ErrorActionPreference = 'Stop'
$base = 'http://127.0.0.1:8088'
function Get-StageResponse([string]$Path, [int]$Expected) {
    try {
        $response = Invoke-WebRequest -Uri ($base + $Path) -UseBasicParsing -MaximumRedirection 0 -TimeoutSec 15 -Headers @{ Accept = 'application/json, text/html' }
        $actual = [int]$response.StatusCode
    } catch {
        if ($null -eq $_.Exception.Response) { throw }
        $actual = [int]$_.Exception.Response.StatusCode
        if ($actual -ne $Expected) { throw "Unexpected HTTP status for ${Path}: $actual" }
        Write-Host "PASS $Path HTTP $actual"
        return
    }
    if ($actual -ne $Expected) { throw "Unexpected HTTP status for ${Path}: $actual" }
    Write-Host "PASS $Path HTTP $actual"
    return $response
}
$homePage = Get-StageResponse '/' 200
if ($homePage.Content -notmatch 'id="root"') { throw 'Frontend build HTML missing.' }
$assetMatch = [regex]::Match($homePage.Content, 'src="(/assets/[^"?]+\.js)"')
if (!$assetMatch.Success) { throw 'Frontend JavaScript reference missing.' }
$asset = $assetMatch.Groups[1].Value
$null = Get-StageResponse $asset 200
$health = Get-StageResponse '/api/v1/health' 200
if (($health.Content | ConvertFrom-Json).data.status -ne 'ok') { throw 'Invalid health envelope.' }
$ready = Get-StageResponse '/api/v1/ready' 200
if (($ready.Content | ConvertFrom-Json).data.status -ne 'ready') { throw 'Database readiness failed.' }
$csrf = Get-StageResponse '/api/v1/auth/csrf' 200
if ([string]::IsNullOrWhiteSpace(($csrf.Content | ConvertFrom-Json).data.csrf_token)) { throw 'CSRF token missing.' }
if ($csrf.Headers['Cache-Control'] -notmatch 'no-store') { throw 'Missing private API cache policy.' }
$null = Get-StageResponse '/api/v1/auth/me' 401
$null = Get-StageResponse '/api/v1/staging-nonexistent' 404
$null = Get-StageResponse '/.env' 404
$null = Get-StageResponse '/index.php' 404
Write-Host 'Staging smoke checks passed. Public production deployment remains blocked.'
